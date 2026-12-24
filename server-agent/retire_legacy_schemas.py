#!/usr/bin/env python3
"""Verify Medina's retired schemas and their backups before removal."""
import argparse
import fcntl
import hashlib
import os
from pathlib import Path
import re
import secrets
import socket
import subprocess
import sys
import time

sys.dont_write_bytecode = True
from migrate_mail_schema import services
from migrate_panel_schema import AGENT, APP, ARTISAN, MYSQL, sql
from rename_panel_login import CONFIG, verify_agent
from rename_webmail_login import SETTINGS, verify_connection

BACKUPS = {
    'asdig_panel': ('asdesk_panel', 55, Path('/root/asdesk-panel-schema-_cu0ajjc/panel.sql')),
    'asdig_webmail': ('asdesk_webmail', 41, Path('/root/asdesk-webmail-schema-x9eezct4/webmail.sql')),
}
OLD_SCHEMAS = "'asdig_panel','asdig_webmail'"


def verify_references():
    roots = (APP/'.env', APP/'bootstrap/cache', APP/'config', APP/'app', APP/'routes', CONFIG,
             SETTINGS.parent, Path('/opt/asdesk/webmail-lite'), Path('/etc/nginx'), Path('/etc/sogo'),
             Path('/etc/asdesk-agent'), Path('/etc/asdesk-mail'), Path('/etc/dovecot'),
             Path('/etc/postfix'), Path('/etc/opt/remi'), Path('/etc/systemd/system'),
             Path('/etc/cron.d'), AGENT, Path('/usr/local/libexec/asdesk-mail'), Path('/usr/local/sbin'))
    found = subprocess.run(['/usr/bin/grep', '-rIlwE', '--exclude=*.bak*', '--exclude=*.orig*',
                            '--exclude=*.before-*', '--exclude-dir=__pycache__',
                            '--', 'asdig_(panel|webmail)', *map(str, roots)], stdout=subprocess.PIPE, text=True)
    if found.returncode not in (0, 1):
        raise SystemExit('Could not complete the installed configuration audit.')
    refs = set(found.stdout.splitlines())
    rules = str(AGENT/'sql_rules.py')
    if rules in refs:
        import ast
        tree = ast.parse(Path(rules).read_bytes())
        references = [node for node in ast.walk(tree) if isinstance(node, ast.Constant)
                      and isinstance(node.value, str) and re.search(r'\basdig_(panel|webmail)\b', node.value)]
        protected = {id(element) for node in ast.walk(tree) if isinstance(node, (ast.Set, ast.Tuple, ast.List))
                     and any(isinstance(item, ast.Constant) and item.value == 'asdesk_panel' for item in node.elts)
                     for element in node.elts}
        if references and all(node.value == 'asdig_panel' and id(node) in protected for node in references):
            refs.remove(rules)
    if refs:
        raise SystemExit('Legacy schema references require review:\n'+'\n'.join(sorted(refs)))
    metadata = (
        ('VIEWS', 'TABLE_SCHEMA', 'VIEW_DEFINITION'), ('ROUTINES', 'ROUTINE_SCHEMA', 'ROUTINE_DEFINITION'),
        ('TRIGGERS', 'TRIGGER_SCHEMA', 'ACTION_STATEMENT'), ('EVENTS', 'EVENT_SCHEMA', 'EVENT_DEFINITION'),
    )
    for catalog, schema, definition in metadata:
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE {schema} NOT IN ({OLD_SCHEMAS}) "
               f"AND REPLACE({definition}, CHAR(96), '') REGEXP '(^|[^[:alnum:]_])asdig_(panel|webmail)[[:space:]]*[.]'") != '0':
            raise SystemExit('Legacy schema dependency in '+catalog)
    if sql(f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA NOT IN ({OLD_SCHEMAS}) "
           f"AND REFERENCED_TABLE_SCHEMA IN ({OLD_SCHEMAS})") != '0':
        raise SystemExit('An external foreign key still references a legacy schema.')
    if sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB IN ({OLD_SCHEMAS})") != '0':
        raise SystemExit('A session is still connected to a legacy schema.')


def tables(schema):
    return sql(f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{schema}' ORDER BY TABLE_NAME").splitlines()


def verify_backup(old, new, original_count, backup, charset='utf8mb4', collation='utf8mb4_unicode_ci'):
    if (backup.resolve() != backup or not backup.is_file() or backup.stat().st_uid != 0
            or backup.stat().st_mode & 0o077 or not backup.stat().st_size):
        raise SystemExit('Backup must be a nonempty root-only file: '+str(backup))
    exists = sql(f"SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{old}'") == '1'
    names = tables(old) if exists else []
    if exists and not names:
        raise SystemExit(f'{old} exists but has no visible tables. Review the original backup before removal.')
    unexpected = [name for name in names if not re.fullmatch(r'[A-Za-z0-9_]+', name)]
    if unexpected:
        raise SystemExit(f'{old} contains table names requiring review: {unexpected!r}')
    if not set(names) <= set(tables(new)):
        raise SystemExit('The live schema is missing tables from '+old)
    if sql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{old}' AND (TABLE_TYPE<>'BASE TABLE' OR ENGINE<>'InnoDB')") != '0':
        raise SystemExit('Unexpected data objects in '+old)
    for catalog, key in (('TRIGGERS', 'TRIGGER_SCHEMA'), ('ROUTINES', 'ROUTINE_SCHEMA'), ('EVENTS', 'EVENT_SCHEMA')):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE {key}='{old}'") != '0':
            raise SystemExit('Unexpected objects to back up in '+old)
    digest = hashlib.sha256()
    with backup.open('rb') as dump:
        for line in dump:
            digest.update(line)
            if re.match(rb'\s*(?:USE\s|(?:CREATE|ALTER|DROP)\s+(?:DATABASE|SCHEMA)\s)', line, re.I):
                raise SystemExit('Backup contains schema-level SQL and needs review: '+str(backup))
        scratch = 'asdesk_restorecheck_'+secrets.token_hex(8)
        sql(f'CREATE DATABASE `{scratch}` CHARACTER SET {charset} COLLATE {collation}')
        try:
            dump.seek(0)
            subprocess.run([*MYSQL, scratch], stdin=dump, check=True)
            restored = set(tables(scratch))
            legacy = set(names)
            if exists and restored != legacy:
                raise SystemExit(f'{old}: tables missing from backup: {sorted(legacy - restored)!r}; '
                                 f'tables present only in backup: {sorted(restored - legacy)!r}')
            if not exists and (not restored or (original_count is not None and len(restored) != original_count)
                               or not restored <= set(tables(new))):
                raise SystemExit(f'{old} is absent and its restored backup does not match the recorded table inventory.')
            for name in names:
                results = sql(f'CHECKSUM TABLE `{old}`.`{name}`, `{scratch}`.`{name}` EXTENDED').splitlines()
                checksums = [row.rsplit('\t', 1)[-1] for row in results]
                if len(checksums) != 2 or not checksums[0].isdigit() or checksums[0] != checksums[1]:
                    raise SystemExit(f'Test restore checksum differs for {old}.{name}')
                if sql(f'SHOW CREATE TABLE `{old}`.`{name}`') != sql(f'SHOW CREATE TABLE `{scratch}`.`{name}`'):
                    raise SystemExit(f'Test restore table definition differs for {old}.{name}')
        finally:
            sql(f'DROP DATABASE `{scratch}`')
    if exists:
        print(f'{old}: restored and matched {len(names)} tables from {backup}', flush=True)
    else:
        print(f'{old} is already absent. Restored {len(restored)} tables from its backup; '
              f'each table also exists in {new}.', flush=True)
    print(f'Backup SHA-256: {digest.hexdigest()}', flush=True)
    return exists


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Drop both old schemas after every check passes')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
    os.chdir(APP)
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        deadline = time.monotonic() + 60
        while True:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                break
            except BlockingIOError:
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    raise SystemExit('The ASDesk agent is still busy after 60 seconds. No schema checks or removals ran.')
                time.sleep(min(1, remaining))
        services()
        verify_references()
        verify_agent('asdesk_panel')
        subprocess.run([*ARTISAN, 'db:show', '--no-interaction'], stdout=subprocess.DEVNULL, check=True)
        verify_connection('asdesk_webmail')
        present = [old for old, backup in BACKUPS.items() if verify_backup(old, *backup)]
        verify_references()
        if args.apply:
            for old in present:
                sql(f'DROP DATABASE `{old}`')
                print(f'Removed retired schema {old}.', flush=True)
        else:
            print('Verification passed. No legacy schemas were removed.')
        services()


if __name__ == '__main__':
    main()
