#!/usr/bin/env python3
"""Rename the WebMail Lite MariaDB account on Medina."""
import fcntl
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile
import time

sys.dont_write_bytecode = True
from migrate_panel_schema import sql, update
from migrate_mail_schema import services
from migrate_webmail_schema import INSTALLER, SETTINGS

OLD = 'asdig_webmail'
NEW = 'asdesk_webmail'
HOST = '127.0.0.1'
OLD_LOGIN = f"'{OLD}'@'{HOST}'"
NEW_LOGIN = f"'{NEW}'@'{HOST}'"


def verify_connection(login):
    probe = """
try {
    $settings = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $pdo = new PDO('mysql:host='.$settings['DBHost'][0].';dbname='.$settings['DBName'][0],
        $settings['DBLogin'][0], $settings['DBPassword'][0]);
    $session = $pdo->query('SELECT DATABASE(), CURRENT_USER()')->fetch(PDO::FETCH_NUM);
    exit($session === ['asdesk_webmail', $argv[2]] ? 0 : 1);
} catch (Throwable $error) {
    exit(1);
}
"""
    if subprocess.run(['/usr/sbin/runuser', '-u', 'asdeskwebmail', '--',
                       '/opt/remi/php84/root/usr/bin/php', '-r', probe,
                       str(SETTINGS), f'{login}@{HOST}']).returncode:
        raise SystemExit('WebMail Lite could not authenticate with the configured database login.')


def rename():
    services()
    accounts = sql(f"SELECT User,Host FROM mysql.user WHERE User IN ('{OLD}','{NEW}')")
    if accounts != f'{OLD}\t{HOST}':
        raise SystemExit('Expected one old WebMail Lite login and no destination login.')
    for catalogue in ('VIEWS', 'ROUTINES', 'TRIGGERS', 'EVENTS'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalogue} WHERE DEFINER='{OLD}@{HOST}'") != '0':
            raise SystemExit('Review objects owned by the WebMail Lite login: '+catalogue)
    original_account = sql(f'SHOW CREATE USER {OLD_LOGIN}')
    original_grants = sql(f'SHOW GRANTS FOR {OLD_LOGIN}')
    if 'ACCOUNT LOCK' in original_account.upper():
        raise SystemExit('The WebMail Lite account is already locked.')
    if sql(f"SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA='{NEW}' AND GRANTEE=CONCAT(QUOTE('{OLD}'),'@',QUOTE('{HOST}'))") == '0':
        raise SystemExit('The current login has no grant on asdesk_webmail.')

    for path in (SETTINGS, INSTALLER):
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review WebMail Lite configuration path: '+str(path))
    settings = json.loads(SETTINGS.read_bytes())
    if [settings[name][0] for name in ('DBName', 'DBLogin', 'DBHost')] != [NEW, OLD, HOST]:
        raise SystemExit('WebMail Lite settings do not match the reviewed configuration.')
    verify_connection(OLD)
    settings['DBLogin'][0] = NEW
    installer = INSTALLER.read_text()
    pattern = r"(?<![A-Za-z0-9_])asdig_webmail(?![A-Za-z0-9_])"
    installer, count = re.subn(pattern, NEW, installer)
    if count != 6:
        raise SystemExit('WebMail Lite installer references differ from the reviewed file.')
    compile(installer, str(INSTALLER), 'exec')
    edits = {SETTINGS: (json.dumps(settings, indent=2)+'\n').encode(), INSTALLER: installer.encode()}
    work = Path(tempfile.mkdtemp(prefix='asdesk-webmail-login-', dir='/root'))
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Configuration rollback files: {work}', flush=True)

    account = OLD_LOGIN
    changed = []
    locked = False
    try:
        sql(f'ALTER USER {account} ACCOUNT LOCK')
        locked = True
        for attempt in range(30):
            if sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{OLD}'") == '0':
                break
            time.sleep(1)
        else:
            raise SystemExit('An existing WebMail Lite connection did not drain.')
        sql(f'RENAME USER {OLD_LOGIN} TO {NEW_LOGIN}')
        account = NEW_LOGIN
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        sql(f'ALTER USER {account} ACCOUNT UNLOCK')
        locked = False
        if (sql(f'SHOW CREATE USER {account}') != original_account.replace(OLD, NEW)
                or sorted(sql(f'SHOW GRANTS FOR {account}').splitlines())
                != sorted(original_grants.replace(OLD, NEW).splitlines())):
            raise SystemExit('Password or account properties or grants differ after the rename.')
        verify_connection(NEW)
        services()
    except BaseException:
        if account == NEW_LOGIN:
            sql(f'RENAME USER {NEW_LOGIN} TO {OLD_LOGIN}')
            account = OLD_LOGIN
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        raise
    finally:
        if locked:
            sql(f'ALTER USER {account} ACCOUNT UNLOCK')
    print('Verified the original authentication settings and grants, and tested the asdesk_webmail login.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        rename()
