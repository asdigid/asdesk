#!/usr/bin/env python3
"""Verify Medina's retired SOGo schema and backup before removal."""
import argparse
import fcntl
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import time

sys.dont_write_bytecode = True
from migrate_mail_schema import services
from migrate_panel_schema import AGENT, APP, sql
from migrate_sogo_schema import CORE_TABLES, FOLDER_COLUMNS, NEW, OLD, grants, validate_folder_urls
from retire_legacy_schemas import tables, verify_backup
from switch_sogo_auth_schema import CONFIG, verify_http


def verify_dependencies():
    services()
    verify_http()
    if grants() != {'grant usage on *.*', f'grant all privileges on {NEW}.*'}:
        raise SystemExit('SOGo storage grants differ from the verified migration.')
    config = CONFIG.read_bytes()
    if (config.count(b'/asdesk_mail/asdesk_sogo_users') != 1
            or any(b'/asdesk_sogo/'+name.encode() not in config for name in CORE_TABLES)):
        raise SystemExit('SOGo storage or authentication URLs differ from the verified migration.')
    roots = (APP/'.env', APP/'config', APP/'app', APP/'bootstrap/cache',
             '/etc/sogo', '/etc/nginx', '/etc/systemd/system', '/etc/cron.d',
             '/etc/asdesk-agent', AGENT, '/usr/local/sbin')
    result = subprocess.run(['/usr/bin/grep', '-rIlwF', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__', '--', OLD, *map(str, roots)],
                            stdout=subprocess.PIPE, text=True)
    if result.returncode not in (0, 1):
        raise SystemExit('Could not complete the installed configuration audit.')
    if result.stdout:
        raise SystemExit('Legacy SOGo schema references require review:\n'+result.stdout.strip())
    for catalog, schema, definition in (
        ('VIEWS', 'TABLE_SCHEMA', 'VIEW_DEFINITION'), ('ROUTINES', 'ROUTINE_SCHEMA', 'ROUTINE_DEFINITION'),
        ('TRIGGERS', 'TRIGGER_SCHEMA', 'ACTION_STATEMENT'), ('EVENTS', 'EVENT_SCHEMA', 'EVENT_DEFINITION'),
    ):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE {schema}<>'{OLD}' "
               f"AND REPLACE({definition}, CHAR(96), '') REGEXP '(^|[^[:alnum:]_]){OLD}[[:space:]]*[.]'") != '0':
            raise SystemExit('A database object still references the old SOGo schema: '+catalog)
    if sql(f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA<>'{OLD}' "
           f"AND REFERENCED_TABLE_SCHEMA='{OLD}'") != '0':
        raise SystemExit('An external foreign key still references the old SOGo schema.')
    if sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB='{OLD}'") != '0':
        raise SystemExit('A connection still uses the old SOGo schema.')
    validate_folder_urls(NEW, set(tables(NEW)))
    predicate = ' OR '.join(f"LOCATE('/{OLD}/', `{column}`) OR LOCATE('mysql://asdig_sogo_store:', `{column}`)"
                            for column in FOLDER_COLUMNS)
    if sql(f"SELECT COUNT(*) FROM `{NEW}`.sogo_folder_info WHERE {predicate}") != '0':
        raise SystemExit('A stored SOGo folder URL still uses the old schema or login.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--backup', type=Path, help='Root-only sogo.sql from the SOGo schema migration')
    parser.add_argument('--apply', action='store_true', help='Remove asdig_sogo only after verification')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    backup = args.backup
    if backup is None:
        candidates = sorted(Path('/root').glob('asdesk-sogo-schema-*/sogo.sql'))
        if len(candidates) != 1:
            parser.error('Could not identify a unique SOGo migration dump. Pass its sogo.sql path with --backup.')
        backup = candidates[0]
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        deadline = time.monotonic() + 60
        while True:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                break
            except BlockingIOError:
                if time.monotonic() >= deadline:
                    raise SystemExit('The ASDesk agent is still busy after 60 seconds. No changes ran.')
                time.sleep(1)
        verify_dependencies()
        defaults = sql("SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA "
                       f"WHERE SCHEMA_NAME='{NEW}'").split('\t')
        if len(defaults) != 2 or not all(re.fullmatch(r'[A-Za-z0-9_]+', value) for value in defaults):
            raise SystemExit('Unexpected SOGo schema character set or collation.')
        exists = verify_backup(OLD, NEW, None, backup, *defaults)
        verify_dependencies()
        if args.apply and exists:
            sql(f'DROP DATABASE `{OLD}`')
            print('Removed asdig_sogo. Backup retained at '+str(backup))
        elif exists:
            print('Verification passed. asdig_sogo remains in place.')
        services()


if __name__ == '__main__':
    main()
