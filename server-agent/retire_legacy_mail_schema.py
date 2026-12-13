#!/usr/bin/env python3
"""Verify the Medina mail backup and retire the old authentication schema."""
import argparse
import fcntl
import os
from pathlib import Path
import re
import secrets
import socket
import subprocess
import sys
import time

sys.dont_write_bytecode = True
from migrate_mail_schema import BASE, CONFIG, FOUNDATION, NEW, OLD, VIEWS, read_view, services
from migrate_panel_schema import AGENT, APP, MYSQL, sql
from switch_sogo_auth_schema import CONFIG as SOGO_CONFIG, NEW_VIEW, privileges, verify_http

BACKUP = Path('/root/asdesk-mail-schema-c7mgvpwl')
METADATA = (
    ('VIEWS', 'TABLE_SCHEMA', 'VIEW_DEFINITION'),
    ('ROUTINES', 'ROUTINE_SCHEMA', 'ROUTINE_DEFINITION'),
    ('TRIGGERS', 'TRIGGER_SCHEMA', 'ACTION_STATEMENT'),
    ('EVENTS', 'EVENT_SCHEMA', 'EVENT_DEFINITION'),
)


def verify_dependencies():
    services()
    verify_http()
    if privileges() != {'grant usage on *.*', f'grant select on {NEW_VIEW}'}:
        raise SystemExit('SOGo database grants differ from the verified cutover.')
    sogo = SOGO_CONFIG.read_bytes()
    if (sogo.count(b'/asdesk_mail/asdig_sogo_users') != 1
            or any(b'/asdig_sogo/'+name not in sogo for name in
                   (b'sogo_user_profile', b'sogo_folder_info', b'sogo_sessions_folder'))):
        raise SystemExit('SOGo authentication or storage settings differ from the verified cutover.')
    if sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='asdig_sogo'") != '1':
        raise SystemExit('SOGo storage schema is missing.')
    roots = (APP/'.env', APP/'config', APP/'app', APP/'bootstrap/cache', CONFIG,
             Path('/etc/dovecot'), Path('/etc/postfix'), Path('/etc/sogo'), Path('/etc/nginx'),
             Path('/etc/systemd/system'), Path('/etc/cron.d'), Path('/etc/asdesk-agent'),
             AGENT, FOUNDATION, Path('/usr/local/sbin'))
    result = subprocess.run(['/usr/bin/grep', '-rIlwF', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__', '--', OLD,
                             *map(str, roots)], stdout=subprocess.PIPE, text=True)
    if result.returncode not in (0, 1):
        raise SystemExit('Could not complete the installed configuration audit.')
    if result.stdout:
        raise SystemExit('Legacy mail schema references require review:\n'+result.stdout.strip())
    for table, schema, definition in METADATA:
        if sql(f"SELECT COUNT(*) FROM information_schema.{table} WHERE {schema}<>'{OLD}' "
               f"AND REPLACE({definition}, CHAR(96), '') REGEXP '(^|[^[:alnum:]_])asdig_mail[[:space:]]*[.]'") != '0':
            raise SystemExit('An external database object references asdig_mail: '+table)
    checks = (
        f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA<>'{OLD}' AND REFERENCED_TABLE_SCHEMA='{OLD}'",
        f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB='{OLD}'",
    )
    if sql(';\n'.join(checks)+';').splitlines() != ['0', '0']:
        raise SystemExit('An external foreign key or active connection still uses asdig_mail.')


def verify_backup():
    table_dump, view_dump = BACKUP/'mail-tables.sql', BACKUP/'views.sql'
    for path in (table_dump, view_dump):
        if (path.resolve() != path or not path.is_file() or path.stat().st_uid != 0
                or path.stat().st_mode & 0o077 or not path.stat().st_size):
            raise SystemExit('Backup must be a nonempty root-only file: '+str(path))
    old_exists = sql(f"SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{OLD}'") == '1'
    expected = {f'{name}\tBASE TABLE\tInnoDB' for name in BASE} | {f'{name}\tVIEW\t' for name in VIEWS}
    schema_inventory = "SELECT TABLE_NAME,TABLE_TYPE,COALESCE(ENGINE,'') FROM information_schema.TABLES WHERE TABLE_SCHEMA="
    normalize = lambda rows: {line.rstrip('\t') for line in rows}
    if old_exists:
        if normalize(sql(schema_inventory+f"'{OLD}'").splitlines()) != normalize(expected):
            raise SystemExit('Legacy mail objects differ from the original backup inventory.')
        for table, schema, _ in METADATA[1:]:
            if sql(f"SELECT COUNT(*) FROM information_schema.{table} WHERE {schema}='{OLD}'") != '0':
                raise SystemExit('Legacy schema has additional objects to back up: '+table)
    if normalize(sql(schema_inventory+f"'{NEW}'").splitlines()) != normalize(expected):
        raise SystemExit('Live mail schema objects differ from the verified migration.')

    statements = view_dump.read_text().splitlines()
    if statements[:1] != [f'USE `{OLD}`;'] or len(statements) != len(VIEWS)+1:
        raise SystemExit('Unexpected mail view backup format.')
    for name, statement in zip(VIEWS, statements[1:]):
        if not re.match(r'^CREATE .*?\bVIEW (?:`asdig_mail`\.)?`'+name+r'` AS ', statement):
            raise SystemExit('Unexpected view backup statement for '+name)
        if old_exists and name != 'dovecot_auth' and read_view(name) != statement.removesuffix(';'):
            raise SystemExit('View definition changed after backup: '+name)
    if old_exists:
        bridge = read_view('dovecot_auth')
        if not re.search(r'\bfrom `asdesk_mail`\.`dovecot_auth`\s*$', bridge, re.I):
            raise SystemExit('The old Dovecot authentication view is not the expected compatibility view.')

    with table_dump.open('rb') as dump:
        for line in dump:
            if re.match(rb'\s*(?:USE\s|(?:CREATE|ALTER|DROP)\s+(?:DATABASE|SCHEMA)\s)', line, re.I):
                raise SystemExit('Table backup contains schema-level SQL and needs review.')
        scratch = 'asdesk_mail_restorecheck_'+secrets.token_hex(8)
        sql(f'CREATE DATABASE `{scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        try:
            dump.seek(0)
            subprocess.run([*MYSQL, scratch], stdin=dump, check=True)
            for statement in statements[1:]:
                sql(f'USE `{scratch}`;\n'+statement.replace(f'`{OLD}`.', f'`{scratch}`.'))
            if normalize(sql(schema_inventory+f"'{scratch}'").splitlines()) != normalize(expected):
                raise SystemExit('Restored mail objects differ from the backup inventory.')
            for name in VIEWS:
                sql(f'SELECT COUNT(*) FROM `{scratch}`.`{name}`')
            if old_exists:
                for name in BASE:
                    result = sql(f'CHECKSUM TABLE `{OLD}`.`{name}`, `{scratch}`.`{name}` EXTENDED')
                    sums = [line.rsplit('\t', 1)[-1] for line in result.splitlines()]
                    if len(sums) != 2 or not sums[0].isdigit() or sums[0] != sums[1]:
                        raise SystemExit('Restored table checksum differs: '+name)
                    if sql(f'SHOW CREATE TABLE `{OLD}`.`{name}`') != sql(f'SHOW CREATE TABLE `{scratch}`.`{name}`'):
                        raise SystemExit('Restored table definition differs: '+name)
        finally:
            sql(f'DROP DATABASE `{scratch}`')
    if old_exists:
        print('Test-restored three mail tables and six views. All three legacy table definitions and checksums match.')
    else:
        print('asdig_mail is already absent. Its backup restored all three tables and six queryable views.')
    return old_exists


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='Remove asdig_mail only after verification')
    args = parser.parse_args()
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        parser.error('Run as root on Medina.')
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
        exists = verify_backup()
        verify_dependencies()
        if args.apply and exists:
            sql(f'DROP DATABASE `{OLD}`')
            print('Removed asdig_mail. Backup retained at '+str(BACKUP))
        services()


if __name__ == '__main__':
    main()
