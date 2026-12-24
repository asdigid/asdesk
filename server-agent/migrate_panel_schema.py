#!/usr/bin/env python3
"""Copy and verify the Medina panel schema, then switch its consumers."""
import fcntl
import os
from pathlib import Path
import re
import socket
import subprocess
import tempfile
import time

APP = Path('/opt/asdig/desk')
AGENT = Path('/usr/local/libexec/asdesk-agent')
OLD = 'asdig_panel'
NEW = 'asdesk_panel'
LOGIN = "'asdig_panel'@'localhost'"
MYSQL = ['/usr/bin/mariadb', '--no-defaults', '--protocol=socket', '--batch', '--raw', '--skip-column-names']
ARTISAN = ['/usr/sbin/runuser', '-u', 'asdesk', '--', '/opt/remi/php84/root/usr/bin/php', 'artisan']


def sql(query):
    return subprocess.check_output(MYSQL, input=query, text=True).strip()


def update(path, content, work):
    fd, name = tempfile.mkstemp(prefix='.asdesk-schema-', dir=path.parent)
    os.close(fd)
    candidate = Path(name)
    try:
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(work/path.relative_to('/')), name], check=True)
        candidate.write_bytes(content)
        candidate.replace(path)
    finally:
        candidate.unlink(missing_ok=True)


def main():
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.chdir(APP)
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        migrate()


def migrate():
    if (APP/'storage/framework/down').exists() or (APP/'bootstrap/cache/config.php').exists():
        raise SystemExit('Review existing maintenance mode or cached Laravel configuration before proceeding.')
    if sql(f"SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('{OLD}','{NEW}')") != OLD:
        raise SystemExit('Expected the old schema and an unused destination.')
    tables = sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{OLD}' ORDER BY TABLE_NAME").splitlines()
    if not tables or any(not re.fullmatch(r'[A-Za-z0-9_]+', name) for name in tables):
        raise SystemExit('Unexpected panel table names.')
    checks = [
        f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{OLD}' AND (TABLE_TYPE<>'BASE TABLE' OR ENGINE<>'InnoDB')",
        f"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA<>REFERENCED_TABLE_SCHEMA AND '{OLD}' IN (TABLE_SCHEMA,REFERENCED_TABLE_SCHEMA)",
    ]
    if sql(';\n'.join(checks)+';').splitlines() != ['0'] * len(checks):
        raise SystemExit('Panel schema objects differ from the reviewed inventory.')
    collation = sql(f"SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{OLD}'")
    if collation != 'utf8mb4\tutf8mb4_unicode_ci':
        raise SystemExit('Unexpected source schema collation.')
    if sql(f"SELECT DISTINCT GRANTEE FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA='{OLD}'") != LOGIN:
        raise SystemExit('Unexpected panel schema grantees.')
    for catalog in ('TABLE_PRIVILEGES', 'COLUMN_PRIVILEGES'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE TABLE_SCHEMA='{OLD}'") != '0':
            raise SystemExit('Panel schema has additional table or column grants to review.')
    grants = sql(f'SHOW GRANTS FOR {LOGIN}').splitlines()
    scope = f' ON `{OLD}`.* TO '
    mapped = [grant.replace(scope, f' ON `{NEW}`.* TO ', 1) for grant in grants if scope in grant]
    if not mapped or any(' IDENTIFIED ' in grant.upper() for grant in mapped):
        raise SystemExit('Could not safely reproduce schema-level grants.')
    if 'ACCOUNT LOCK' in sql(f'SHOW CREATE USER {LOGIN}').upper():
        raise SystemExit('The panel database login is already locked.')

    env = APP/'.env'
    if not re.search(rb'(?m)^DB_USERNAME\s*=\s*(["\']?)asdig_panel\1[ \t]*$', env.read_bytes()):
        raise SystemExit('Laravel uses a different database login from the reviewed panel login.')
    updates = {}
    paths = (AGENT/'agent.py', AGENT/'asdesk-service-health.py', Path('/usr/local/sbin/asdesk-server-migration'),
             APP/'server-agent/agent.py', APP/'server-agent/install_fresh_panel.sh',
             APP/'server-agent/install_sql_collation.sh', AGENT/'extensions/stage_asdesk_units.py')
    pattern = rb'(?<![A-Za-z0-9_])asdig_panel(?![A-Za-z0-9_])'
    for path in paths:
        original = path.read_bytes()
        updated = re.sub(pattern, NEW.encode(), original)
        if original == updated:
            raise SystemExit('Expected panel schema reference in '+str(path))
        if path.suffix == '.py' or b'python' in updated.splitlines()[0]:
            compile(updated, str(path), 'exec')
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n'], input=updated, check=True)
        updates[path] = updated
    for path, assignment in ((env, b'DB_DATABASE'), (Path('/root/asdesk/database.cnf'), b'database')):
        original = path.read_bytes()
        updated, count = re.subn(rb'(?m)^(\s*'+assignment+rb'\s*=\s*)(["\']?)asdig_panel\2(?=\s*$)',
                                 lambda match: match[1]+match[2]+NEW.encode()+match[2], original)
        if path == env and count != 1:
            raise SystemExit('Expected a single DB_DATABASE setting for the source schema.')
        if updated != original:
            updates[path] = updated
    rules = AGENT/'sql_rules.py'
    original = rules.read_bytes()
    updated = re.sub(rb'(["\'])asdig_panel\1', lambda match: match[0]+b', '+match[1]+NEW.encode()+match[1], original)
    if updated != original:
        compile(updated, str(rules), 'exec')
        updates[rules] = updated
    work = Path(tempfile.mkdtemp(prefix='asdesk-panel-schema-', dir='/root'))
    for path in updates:
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Configuration path requires review: '+str(path))
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Backup and rollback files: {work}', flush=True)

    changed = []
    maintenance = locked = False
    try:
        subprocess.run([*ARTISAN, 'down', '--no-interaction'], check=True)
        maintenance = True
        sql(f'ALTER USER {LOGIN} ACCOUNT LOCK')
        locked = True
        for attempt in range(30):
            if sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND (DB='{OLD}' OR USER='asdig_panel')") == '0':
                break
            time.sleep(1)
        else:
            raise SystemExit('A source-schema connection did not drain.')
        dump = work/'panel.sql'
        with dump.open('wb') as backup:
            subprocess.run(['/usr/bin/mariadb-dump', '--no-defaults', '--protocol=socket',
                            '--single-transaction', '--quick', '--skip-lock-tables', OLD], stdout=backup, check=True)
        sql(f'CREATE DATABASE `{NEW}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        with dump.open('rb') as backup:
            subprocess.run([*MYSQL, NEW], stdin=backup, check=True)
        for table in tables:
            rows = sql(f'CHECKSUM TABLE `{OLD}`.`{table}`, `{NEW}`.`{table}` EXTENDED').splitlines()
            checksums = [row.rsplit('\t', 1)[-1] for row in rows]
            if len(checksums) != 2 or not checksums[0].isdigit() or checksums[0] != checksums[1]:
                raise SystemExit('Table checksum mismatch: '+table)
        if sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{NEW}' ORDER BY TABLE_NAME").splitlines() != tables:
            raise SystemExit('Destination table inventory differs.')
        sql(';\n'.join(mapped)+';')
        for path, content in updates.items():
            update(path, content, work)
            changed.append(path)
        sql(f'ALTER USER {LOGIN} ACCOUNT UNLOCK')
        locked = False
        subprocess.run(['/usr/bin/mariadb', '--defaults-extra-file=/root/asdesk/database.cnf',
                        '--batch', NEW, '-e', 'SELECT DATABASE()'], check=True)
        subprocess.run([*ARTISAN, 'db:show', '--no-interaction'], stdout=subprocess.DEVNULL, check=True)
        print(f'Verified {len(tables)} table checksums and checked both panel database connections.')
    except BaseException:
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        raise
    finally:
        if locked:
            sql(f'ALTER USER {LOGIN} ACCOUNT UNLOCK')
        if maintenance:
            subprocess.run([*ARTISAN, 'up', '--no-interaction'], check=True)


if __name__ == '__main__':
    main()
