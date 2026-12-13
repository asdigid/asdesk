#!/usr/bin/env python3
"""Switch Medina WebMail Lite to the ASDesk schema name."""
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
from migrate_panel_schema import AGENT, MYSQL, sql, update
from migrate_mail_schema import services

OLD = 'asdig_webmail'
NEW = 'asdesk_webmail'
LOGIN = "'asdig_webmail'@'127.0.0.1'"
SETTINGS = Path('/var/lib/asdesk-webmail/data/settings/config.json')
INSTALLER = AGENT/'install_webmail_lite.py'


def migrate():
    services()
    if sql(f"SELECT SCHEMA_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('{OLD}','{NEW}')") != OLD+'\tutf8mb4_unicode_ci':
        raise SystemExit('Expected the reviewed source schema and an unused destination.')
    tables = sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{OLD}' AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB' ORDER BY TABLE_NAME").splitlines()
    if len(tables) != 41 or not all(re.fullmatch(r'[A-Za-z0-9_]+', table) for table in tables):
        raise SystemExit('WebMail Lite table list differs from the reviewed inventory.')
    checks = [
        f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{OLD}' AND (TABLE_TYPE<>'BASE TABLE' OR ENGINE<>'InnoDB')",
        f"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA<>REFERENCED_TABLE_SCHEMA AND '{OLD}' IN (TABLE_SCHEMA,REFERENCED_TABLE_SCHEMA)",
        f"SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE TABLE_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.COLUMN_PRIVILEGES WHERE TABLE_SCHEMA='{OLD}'",
    ]
    if sql(';\n'.join(checks)+';').splitlines() != ['0'] * len(checks):
        raise SystemExit('WebMail Lite objects or grants differ from the reviewed inventory.')
    if sql(f"SELECT DISTINCT GRANTEE FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA='{OLD}'") != LOGIN:
        raise SystemExit('Unexpected WebMail Lite schema grantee.')
    grants = sql(f'SHOW GRANTS FOR {LOGIN}').splitlines()
    scope = f'GRANT ALL PRIVILEGES ON `{OLD}`.* TO '
    if len(grants) != 2 or not any(line.startswith(scope) for line in grants) or any('WITH GRANT OPTION' in line.upper() for line in grants):
        raise SystemExit('Unexpected WebMail Lite login privileges.')
    if 'ACCOUNT LOCK' in sql(f'SHOW CREATE USER {LOGIN}').upper():
        raise SystemExit('The WebMail Lite login is already locked.')

    for path in (SETTINGS, INSTALLER):
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review WebMail Lite configuration path: '+str(path))
    settings = json.loads(SETTINGS.read_bytes())
    if [settings[name][0] for name in ('DBName', 'DBLogin', 'DBHost')] != [OLD, OLD, '127.0.0.1']:
        raise SystemExit('WebMail Lite database settings differ from the reviewed connection.')
    settings['DBName'][0] = NEW
    installer = INSTALLER.read_text()
    replacements = {
        f"DB = '{OLD}'": f"DB = '{NEW}'\nDB_LOGIN = '{OLD}'",
        "'DBLogin': DB,": "'DBLogin': DB_LOGIN,",
        f"SCHEMA_NAME='{OLD}'": f"SCHEMA_NAME='{NEW}'",
        f'privileges on {OLD}.*': f'privileges on {NEW}.*',
        f'CREATE DATABASE {OLD} ': f'CREATE DATABASE {NEW} ',
        f'PRIVILEGES ON {OLD}.* TO': f'PRIVILEGES ON {NEW}.* TO',
    }
    for previous, revised in replacements.items():
        if installer.count(previous) != 1:
            raise SystemExit('WebMail Lite installer differs from the reviewed version.')
        installer = installer.replace(previous, revised, 1)
    compile(installer, str(INSTALLER), 'exec')
    edits = {SETTINGS: (json.dumps(settings, indent=2)+'\n').encode(), INSTALLER: installer.encode()}
    work = Path(tempfile.mkdtemp(prefix='asdesk-webmail-schema-', dir='/root'))
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Backup and rollback files: {work}', flush=True)

    changed = []
    revoked = False
    sql(f'ALTER USER {LOGIN} ACCOUNT LOCK')
    try:
        for attempt in range(30):
            if sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND (DB='{OLD}' OR USER='{OLD}')") == '0':
                break
            time.sleep(1)
        else:
            raise SystemExit('A WebMail Lite database connection did not drain.')
        dump = work/'webmail.sql'
        with dump.open('wb') as backup:
            subprocess.run(['/usr/bin/mariadb-dump', '--no-defaults', '--protocol=socket', '--single-transaction',
                            '--quick', '--skip-lock-tables', OLD], stdout=backup, check=True)
        sql(f'CREATE DATABASE `{NEW}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        with dump.open('rb') as backup:
            subprocess.run([*MYSQL, NEW], stdin=backup, check=True)
        for table in tables:
            rows = sql(f'CHECKSUM TABLE `{OLD}`.`{table}`, `{NEW}`.`{table}` EXTENDED').splitlines()
            sums = [row.rsplit('\t', 1)[-1] for row in rows]
            if len(sums) != 2 or not sums[0].isdigit() or sums[0] != sums[1]:
                raise SystemExit('WebMail Lite table checksum mismatch: '+table)
        if sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{NEW}' ORDER BY TABLE_NAME").splitlines() != tables:
            raise SystemExit('Destination table inventory differs.')
        sql(f'GRANT ALL PRIVILEGES ON `{NEW}`.* TO {LOGIN}')
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        sql(f'REVOKE ALL PRIVILEGES ON `{OLD}`.* FROM {LOGIN}')
        revoked = True
        services()
    except BaseException:
        if revoked:
            sql(f'GRANT ALL PRIVILEGES ON `{OLD}`.* TO {LOGIN}')
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        raise
    finally:
        sql(f'ALTER USER {LOGIN} ACCOUNT UNLOCK')

    probe = """
try {
    $settings = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $pdo = new PDO('mysql:host='.$settings['DBHost'][0].';dbname='.$settings['DBName'][0],
        $settings['DBLogin'][0], $settings['DBPassword'][0]);
    exit($pdo->query('SELECT DATABASE()')->fetchColumn() === $argv[2] ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, "WebMail Lite database probe failed.\n");
    exit(1);
}
"""
    subprocess.run(['/usr/sbin/runuser', '-u', 'asdeskwebmail', '--',
                    '/opt/remi/php84/root/usr/bin/php', '-r', probe, str(SETTINGS), NEW], check=True)
    services()
    print('Verified 41 table checksums and the WebMail Lite connection to asdesk_webmail.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        migrate()
