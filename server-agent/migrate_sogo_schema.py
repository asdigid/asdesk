#!/usr/bin/env python3
"""Migrate Medina's SOGo storage schema and embedded folder URLs."""
import fcntl
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
from migrate_mail_schema import services
from migrate_panel_schema import AGENT, APP, MYSQL, sql, update
from switch_sogo_auth_schema import CONFIG, verify_http

OLD = 'asdig_sogo'
NEW = 'asdesk_sogo'
LOGIN = "'asdesk_sogo_store'@'127.0.0.1'"
UNIT = 'sogod.service'
SYSTEMCTL = '/usr/bin/systemctl'
FOLDER_COLUMNS = ('c_location', 'c_quick_location', 'c_acl_location')
CORE_TABLES = {'sogo_user_profile', 'sogo_folder_info', 'sogo_sessions_folder'}


def grants():
    return {line.partition(' to ')[0] for line in
            sql(f'SHOW GRANTS FOR {LOGIN}').lower().replace('`', '').splitlines()}


def validate_folder_urls(schema, tables):
    columns = ','.join(f'`{column}`' for column in FOLDER_COLUMNS)
    rows = sql(f"SELECT {columns} FROM `{schema}`.sogo_folder_info")
    url = re.compile(r'mysql://(asdig_sogo_store|asdesk_sogo_store):[a-f0-9]{64}@127\.0\.0\.1(?::3306)?/'
                     r'(asdig_sogo|asdesk_sogo)/([A-Za-z0-9_]+)')
    for row in rows.splitlines():
        for value in row.split('\t'):
            if value in ('NULL', ''):
                continue
            match = url.fullmatch(value)
            if not match or match[3] not in tables:
                raise SystemExit('A stored SOGo folder URL needs review before switching schemas.')


def update_folders():
    assignments = ','.join(
        f"`{column}`=REPLACE(REPLACE(`{column}`, '/{OLD}/', '/{NEW}/'), "
        "'mysql://asdig_sogo_store:', 'mysql://asdesk_sogo_store:')" for column in FOLDER_COLUMNS
    )
    predicate = ' OR '.join(f"LOCATE('/{OLD}/', `{column}`) OR LOCATE('mysql://asdig_sogo_store:', `{column}`)"
                            for column in FOLDER_COLUMNS)
    changed = sql(f"UPDATE `{NEW}`.sogo_folder_info SET {assignments} WHERE {predicate}; SELECT ROW_COUNT();")
    if sql(f"SELECT COUNT(*) FROM `{NEW}`.sogo_folder_info WHERE {predicate}") != '0':
        raise SystemExit('Some stored SOGo folder URLs still refer to the old schema or login.')
    print(f'Updated stored URLs in {changed} SOGo folder rows.', flush=True)


def migrate():
    services()
    verify_http()
    if grants() != {'grant usage on *.*', f'grant all privileges on {OLD}.*'}:
        raise SystemExit('Unexpected SOGo storage account privileges.')
    state = sql(f"SELECT SCHEMA_NAME,DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM "
                f"information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('{OLD}','{NEW}')").split('\t')
    if len(state) != 3 or state[0] != OLD or not all(re.fullmatch(r'[A-Za-z0-9_]+', value) for value in state):
        raise SystemExit('Expected the original SOGo schema and an unused destination.')
    checks = (
        f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{OLD}' AND (TABLE_TYPE<>'BASE TABLE' OR ENGINE<>'InnoDB')",
        f"SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA<>'{OLD}' AND REPLACE(VIEW_DEFINITION,CHAR(96),'') REGEXP '(^|[^[:alnum:]_]){OLD}[.]'",
        f"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA<>REFERENCED_TABLE_SCHEMA AND '{OLD}' IN (TABLE_SCHEMA,REFERENCED_TABLE_SCHEMA)",
    )
    if sql(';\n'.join(checks)+';').splitlines() != ['0']*len(checks):
        raise SystemExit('SOGo schema objects or external dependencies require review.')
    if sql(f"SELECT DISTINCT GRANTEE FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA='{OLD}'") != LOGIN:
        raise SystemExit('Unexpected grants on the SOGo storage schema.')
    for catalog in ('TABLE_PRIVILEGES', 'COLUMN_PRIVILEGES'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE TABLE_SCHEMA='{OLD}'") != '0':
            raise SystemExit('SOGo schema has additional grants requiring review.')

    paths = {CONFIG, AGENT/'configure_sogo.py', APP/'server-agent/configure_sogo.py'}
    result = subprocess.run(['/usr/bin/grep', '-rIlwF', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__',
                             '--', OLD, '/etc/sogo', '/etc/systemd/system', str(AGENT), '/usr/local/sbin'],
                            check=True, stdout=subprocess.PIPE, text=True)
    extra = {Path(line) for line in result.stdout.splitlines()} - paths
    if extra:
        raise SystemExit('Additional SOGo storage references require review: '+', '.join(map(str, sorted(extra))))
    for path in paths:
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review SOGo configuration path: '+str(path))
    sogo = CONFIG.read_bytes()
    urls = re.findall(rb'mysql://asdesk_sogo_store:([a-f0-9]{64})@127\.0\.0\.1:3306/asdig_sogo/([A-Za-z0-9_]+)', sogo)
    if {name.decode() for _, name in urls} != CORE_TABLES or len({secret for secret, _ in urls}) != 1:
        raise SystemExit('SOGo storage URLs differ from the reviewed configuration.')
    auth_url = b'/asdesk_mail/asdesk_sogo_users'
    if sogo.count(auth_url) != 1:
        raise SystemExit('The current SOGo authentication URL requires review.')
    edits = {CONFIG: sogo.replace(b'/asdig_sogo/', b'/asdesk_sogo/')}
    for path in paths - {CONFIG}:
        original = path.read_bytes()
        revised = re.sub(rb'\basdig_sogo\b', NEW.encode(), original)
        if revised == original:
            raise SystemExit('Expected a SOGo storage schema reference in '+str(path))
        compile(revised, str(path), 'exec')
        edits[path] = revised
    work = Path(tempfile.mkdtemp(prefix='asdesk-sogo-schema-', dir='/root'))
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Backup and rollback files: {work}', flush=True)

    changed = []
    stopped = granted = revoked = False
    try:
        subprocess.run([SYSTEMCTL, 'stop', UNIT], check=True)
        stopped = True
        if sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB='{OLD}' OR USER='asdesk_sogo_store'") != '0':
            raise SystemExit('A SOGo storage connection is still active.')
        inventory = f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{{}}' ORDER BY TABLE_NAME"
        tables = sql(inventory.format(OLD)).splitlines()
        if not CORE_TABLES <= set(tables) or not all(re.fullmatch(r'[A-Za-z0-9_]+', name) for name in tables):
            raise SystemExit('SOGo storage table names require review.')
        validate_folder_urls(OLD, set(tables))
        dump = work/'sogo.sql'
        with dump.open('wb') as backup:
            subprocess.run(['/usr/bin/mariadb-dump', '--no-defaults', '--protocol=socket', '--single-transaction',
                            '--quick', '--skip-lock-tables', OLD], stdout=backup, check=True)
        sql(f'CREATE DATABASE `{NEW}` CHARACTER SET {state[1]} COLLATE {state[2]}')
        with dump.open('rb') as backup:
            subprocess.run([*MYSQL, NEW], stdin=backup, check=True)
        if sql(inventory.format(NEW)).splitlines() != tables:
            raise SystemExit('Restored SOGo table inventory differs.')
        for name in tables:
            result = sql(f'CHECKSUM TABLE `{OLD}`.`{name}`, `{NEW}`.`{name}` EXTENDED').splitlines()
            sums = [row.rsplit('\t', 1)[-1] for row in result]
            if len(sums) != 2 or not sums[0].isdigit() or sums[0] != sums[1]:
                raise SystemExit('SOGo table checksum differs: '+name)
        print(f'Verified {len(tables)} SOGo table checksums before updating folder URLs.', flush=True)
        update_folders()
        sql(f'GRANT ALL PRIVILEGES ON `{NEW}`.* TO {LOGIN}')
        granted = True
        options = work/'probe-client.cnf'
        options.write_bytes(b'[client]\nuser=asdesk_sogo_store\npassword='+urls[0][0]+b'\n')
        try:
            query = '; '.join(f'SELECT 1 FROM `{name}` LIMIT 1' for name in sorted(CORE_TABLES))
            subprocess.run(['/usr/bin/mariadb', f'--defaults-file={options}', '--protocol=tcp',
                            '--host=127.0.0.1', NEW, '-e', query], stdout=subprocess.DEVNULL,
                           stderr=subprocess.DEVNULL, check=True)
        finally:
            options.unlink(missing_ok=True)
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        sql(f'REVOKE ALL PRIVILEGES ON `{OLD}`.* FROM {LOGIN}')
        revoked = True
        if grants() != {'grant usage on *.*', f'grant all privileges on {NEW}.*'}:
            raise SystemExit('Unexpected SOGo storage privileges after the switch.')
        subprocess.run([SYSTEMCTL, 'start', UNIT], check=True)
        verify_http()
        services()
    except BaseException:
        if stopped:
            subprocess.run([SYSTEMCTL, 'stop', UNIT], check=True)
        if revoked:
            sql(f'GRANT ALL PRIVILEGES ON `{OLD}`.* TO {LOGIN}')
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if granted:
            sql(f'REVOKE ALL PRIVILEGES ON `{NEW}`.* FROM {LOGIN}')
        if stopped:
            subprocess.run([SYSTEMCTL, 'start', UNIT], check=True)
            verify_http()
        raise
    print(f'SOGo storage now uses {NEW}; the original schema and backup remain available.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('The ASDesk agent is busy. No changes ran.')
        migrate()
