#!/usr/bin/env python3
"""Move Medina mail metadata while retaining SOGo's existing SQL endpoint."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
from migrate_panel_schema import AGENT, APP, MYSQL, sql, update

OLD = 'asdig_mail'
NEW = 'asdesk_mail'
BASE = ('mail_domains', 'mailboxes', 'mail_aliases')
VIEWS = ('alias_lookup', 'domains_lookup', 'dovecot_auth', 'mailbox_lookup', 'sender_lookup', 'asdig_sogo_users')
FOUNDATION = Path('/usr/local/libexec/asdesk-mail')
CONFIG = Path('/etc/asdesk-mail')
AUTH = "'asdig_mail_auth'@'localhost'"
MAP = "'asdig_mail_map'@'localhost'"
SOGO = "'asdig_sogo_auth'@'127.0.0.1'"
GRANTS = {'dovecot_auth': AUTH, 'alias_lookup': MAP, 'domains_lookup': MAP,
          'mailbox_lookup': MAP, 'sender_lookup': MAP, 'asdig_sogo_users': SOGO}


def services():
    for unit, expected in (('postfix', 'inactive'), ('dovecot', 'active'), ('sogod', 'active')):
        actual = subprocess.check_output(['/usr/bin/systemctl', 'show', '-p', 'ActiveState',
                                          '--value', unit+'.service'], text=True).strip()
        if actual != expected:
            raise SystemExit(f'{unit} must be {expected}. Current state is {actual}.')


def read_view(name):
    fields = sql(f'SHOW CREATE VIEW `{OLD}`.`{name}`').split('\t')
    if len(fields) != 4 or fields[0] != name or not fields[1].startswith('CREATE '):
        raise SystemExit('Unexpected definition for '+name)
    return fields[1]


def checksums():
    for name in BASE:
        rows = sql(f'CHECKSUM TABLE `{OLD}`.`{name}`, `{NEW}`.`{name}` EXTENDED').splitlines()
        values = [row.rsplit('\t', 1)[-1] for row in rows]
        if len(values) != 2 or not values[0].isdigit() or values[0] != values[1]:
            raise SystemExit('Mailbox metadata checksum mismatch: '+name)


def staged_references():
    roots = [CONFIG, Path('/etc/dovecot'), Path('/etc/postfix'), AGENT, FOUNDATION,
             Path('/usr/local/sbin'), APP/'server-agent']
    result = subprocess.run(['/usr/bin/grep', '-rIlF', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__',
                             '--exclude=migrate_mail_schema.py', '--', OLD, *map(str, roots)],
                            check=True, stdout=subprocess.PIPE, text=True)
    edits = {}
    for path in sorted({Path(line) for line in result.stdout.splitlines()}):
        if path.name == 'configure_sogo.py':
            continue
        original = path.read_bytes()
        revised = re.sub(rb'(?<![A-Za-z0-9_])asdig_mail(?![A-Za-z0-9_])', NEW.encode(), original)
        if revised != original:
            if path.resolve() != path or not path.is_file():
                raise SystemExit('Review mail reference path: '+str(path))
            if path.suffix == '.py':
                compile(revised, str(path), 'exec')
            elif path.suffix == '.sh':
                subprocess.run(['/usr/bin/bash', '-n'], input=revised, check=True)
            elif path.suffix == '.json':
                json.loads(revised)
            edits[path] = revised
    if not {CONFIG/'dovecot-sql.conf.ext', CONFIG/'foundation.json', AGENT/'mail_manager.py'} <= edits.keys():
        raise SystemExit('Expected mail authentication and foundation references are missing.')
    update_foundation_hashes(edits)
    return edits


def update_foundation_hashes(edits):
    registry = Path('/var/lib/asdesk-agent/mail-manager/registry.json')
    for manifest, prefix in ((AGENT/'mail-foundation-hashes.json', FOUNDATION), (registry, None)):
        if manifest == registry and not manifest.exists():
            continue
        document = json.loads(manifest.read_bytes())
        hashes = document if prefix else document['config_hashes']
        for name, digest in hashes.items():
            path = prefix/name if prefix else Path(name)
            if path in edits:
                if hashlib.sha256(path.read_bytes()).hexdigest() != digest:
                    raise SystemExit('Existing mail configuration checksum differs: '+str(path))
                hashes[name] = hashlib.sha256(edits[path]).hexdigest()
        edits[manifest] = (json.dumps(document, indent=2)+'\n').encode()


def migrate():
    services()
    if sql(f"SELECT SCHEMA_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('{OLD}','{NEW}')") != OLD+'\tutf8mb4_unicode_ci':
        raise SystemExit('Expected the reviewed source schema and an unused destination.')
    inventory = sql(f"SELECT TABLE_NAME,TABLE_TYPE,COALESCE(ENGINE,'') FROM information_schema.TABLES WHERE TABLE_SCHEMA='{OLD}'")
    expected = {f'{name}\tBASE TABLE\tInnoDB' for name in BASE} | {f'{name}\tVIEW\t' for name in VIEWS}
    if {line.rstrip('\t') for line in inventory.splitlines()} != {line.rstrip('\t') for line in expected}:
        raise SystemExit('Mail schema objects differ from the reviewed inventory.')
    for catalogue in ('TRIGGERS', 'ROUTINES', 'EVENTS'):
        schema_column = catalogue.removesuffix('S')+'_SCHEMA'
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalogue} WHERE {schema_column}='{OLD}'") != '0':
            raise SystemExit('Unexpected mail schema objects: '+catalogue)
    if sql(f"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA<>REFERENCED_TABLE_SCHEMA AND '{OLD}' IN (TABLE_SCHEMA, REFERENCED_TABLE_SCHEMA)") != '0':
        raise SystemExit('Unexpected cross-schema mail foreign keys.')
    actual_grants = sql(f"SELECT TABLE_NAME,GRANTEE,PRIVILEGE_TYPE FROM information_schema.TABLE_PRIVILEGES WHERE TABLE_SCHEMA='{OLD}'")
    if set(actual_grants.splitlines()) != {f'{name}\t{grantee}\tSELECT' for name, grantee in GRANTS.items()}:
        raise SystemExit('Mail view grants differ from the reviewed inventory.')
    for catalogue in ('SCHEMA_PRIVILEGES', 'COLUMN_PRIVILEGES'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalogue} WHERE TABLE_SCHEMA='{OLD}'") != '0':
            raise SystemExit('Unexpected mail schema grants: '+catalogue)
    views = {name: read_view(name) for name in VIEWS}
    if 'DEFINER=`root`@`localhost` SQL SECURITY DEFINER' not in views['dovecot_auth']:
        raise SystemExit('Existing Dovecot authentication view has an unexpected security context.')
    edits = staged_references()
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-schema-', dir='/root'))
    for path in edits:
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review mail reference path: '+str(path))
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    (work/'views.sql').write_text(f'USE `{OLD}`;\n'+';\n'.join(views.values())+';\n')
    print(f'Backup and rollback files: {work}', flush=True)
    dump = work/'mail-tables.sql'
    with dump.open('wb') as backup:
        subprocess.run(['/usr/bin/mariadb-dump', '--no-defaults', '--protocol=socket', '--single-transaction',
                        '--quick', '--skip-lock-tables', OLD, *BASE], stdout=backup, check=True)
    sql(f'CREATE DATABASE `{NEW}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
    with dump.open('rb') as backup:
        subprocess.run([*MYSQL, NEW], stdin=backup, check=True)
    for ddl in views.values():
        sql(f'USE `{NEW}`;\n'+ddl.replace(f'`{OLD}`.', f'`{NEW}`.'))
    for name, grantee in GRANTS.items():
        if grantee != SOGO:
            sql(f'GRANT SELECT ON `{NEW}`.`{name}` TO {grantee}')
    checksums()

    mailbox = sql(f'SELECT email FROM `{NEW}`.dovecot_auth LIMIT 1')
    if not mailbox or '\n' in mailbox:
        raise SystemExit('Expected a mailbox to verify Dovecot lookup.')
    reload_dovecot = ['/usr/bin/systemctl', 'reload', 'dovecot.service']
    changed = []
    bridged = False
    try:
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        subprocess.run(['/usr/bin/doveconf', '-n'], stdout=subprocess.DEVNULL, check=True)
        checksums()
        # SOGo still reads its original authentication view, which depends on this one.
        sql(f'CREATE OR REPLACE DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `{OLD}`.dovecot_auth '
            f'AS SELECT * FROM `{NEW}`.dovecot_auth')
        bridged = True
        subprocess.run(reload_dovecot, check=True)
        subprocess.run(['/usr/bin/doveadm', 'user', mailbox], stdout=subprocess.DEVNULL, check=True)
        old_count = sql(f'SELECT COUNT(*) FROM `{OLD}`.asdig_sogo_users')
        if old_count != sql(f'SELECT COUNT(*) FROM `{NEW}`.asdig_sogo_users'):
            raise SystemExit('SOGo authentication row count differs.')
        services()
    except BaseException:
        if bridged:
            sql(f'USE `{OLD}`;\n'+views['dovecot_auth'].replace('CREATE ', 'CREATE OR REPLACE ', 1))
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if changed:
            subprocess.run(reload_dovecot, check=True)
        raise
    print('Verified three table checksums, Dovecot mailbox lookup, and the existing SOGo authentication view.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        migrate()
