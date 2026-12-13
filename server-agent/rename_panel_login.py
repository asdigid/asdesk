#!/usr/bin/env python3
"""Rename Medina's MariaDB panel account without changing its grants."""
import fcntl
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile
import time

sys.dont_write_bytecode = True
from migrate_mail_schema import services
from migrate_panel_schema import APP, ARTISAN, sql, update

OLD = "'asdig_panel'@'localhost'"
NEW = "'asdesk_panel'@'localhost'"
CONFIG = Path('/root/asdesk/database.cnf')
ENV = APP/'.env'


def expected_after_rename(statement):
    # Keep grants on the retained asdig_panel schema exactly as they were.
    return re.sub(r"(['`])asdig_panel\1(?=@)", lambda match: match[1]+'asdesk_panel'+match[1], statement)


def verify_agent(login):
    result = subprocess.check_output(['/usr/bin/mariadb', f'--defaults-extra-file={CONFIG}',
                                      '--batch', '--skip-column-names', 'asdesk_panel',
                                      '-e', 'SELECT DATABASE(), CURRENT_USER()'], text=True).strip()
    if result != f'asdesk_panel\t{login}@localhost':
        raise SystemExit('The agent did not authenticate to asdesk_panel with the expected account.')


def rename():
    services()
    if (APP/'storage/framework/down').exists() or (APP/'bootstrap/cache/config.php').exists():
        raise SystemExit('Review panel maintenance mode or cached configuration before proceeding.')
    if sql("SELECT User,Host FROM mysql.user WHERE User IN ('asdig_panel','asdesk_panel')") != 'asdig_panel\tlocalhost':
        raise SystemExit('Expected exactly one original panel login and no destination login.')
    for catalogue in ('VIEWS', 'ROUTINES', 'TRIGGERS', 'EVENTS'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalogue} WHERE DEFINER='asdig_panel@localhost'") != '0':
            raise SystemExit('Panel account owns objects that need review: '+catalogue)
    original_account = sql(f'SHOW CREATE USER {OLD}')
    original_grants = sql(f'SHOW GRANTS FOR {OLD}')
    if 'ACCOUNT LOCK' in original_account.upper():
        raise SystemExit('The panel account is already locked.')
    if sql("SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA='asdesk_panel' AND GRANTEE=CONCAT(QUOTE('asdig_panel'),'@',QUOTE('localhost'))") == '0':
        raise SystemExit('The original account has no grant on asdesk_panel.')
    verify_agent('asdig_panel')

    edits = {}
    for path, key in ((ENV, b'DB_USERNAME'), (CONFIG, b'user')):
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review configuration path: '+str(path))
        assignment = rb'(?m)^([ \t]*'+key+rb'[ \t]*=[ \t]*)(["\']?)asdig_panel\2(?=[ \t\r]*$)'
        revised, count = re.subn(assignment, lambda match: match[1]+match[2]+b'asdesk_panel'+match[2],
                                 path.read_bytes())
        if count != 1:
            raise SystemExit('Expected one panel login setting in '+str(path))
        edits[path] = revised
    work = Path(tempfile.mkdtemp(prefix='asdesk-panel-login-', dir='/root'))
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Configuration rollback files: {work}', flush=True)

    account = OLD
    changed = []
    maintenance = locked = False
    try:
        subprocess.run([*ARTISAN, 'down', '--no-interaction'], check=True)
        maintenance = True
        sql(f'ALTER USER {account} ACCOUNT LOCK')
        locked = True
        for attempt in range(30):
            if sql("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='asdig_panel'") == '0':
                break
            time.sleep(1)
        else:
            raise SystemExit('An existing panel database connection did not drain.')
        sql(f'RENAME USER {OLD} TO {NEW}')
        account = NEW
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        sql(f'ALTER USER {account} ACCOUNT UNLOCK')
        locked = False
        if (sql(f'SHOW CREATE USER {account}') != expected_after_rename(original_account)
                or sorted(sql(f'SHOW GRANTS FOR {account}').splitlines())
                != sorted(expected_after_rename(original_grants).splitlines())):
            raise SystemExit('Panel account authentication properties or grants differ after the rename.')
        verify_agent('asdesk_panel')
        subprocess.run([*ARTISAN, 'db:show', '--no-interaction'], stdout=subprocess.DEVNULL, check=True)
        services()
    except BaseException:
        if account == NEW:
            sql(f'RENAME USER {NEW} TO {OLD}')
            account = OLD
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        raise
    finally:
        if locked:
            sql(f'ALTER USER {account} ACCOUNT UNLOCK')
        if maintenance:
            subprocess.run([*ARTISAN, 'up', '--no-interaction'], check=True)
    print('Verified the original authentication settings and grants, and checked Laravel and agent connections.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.chdir(APP)
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        rename()
