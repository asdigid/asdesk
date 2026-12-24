#!/usr/bin/env python3
"""Switch Medina SOGo to the renamed authentication view."""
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
from migrate_panel_schema import AGENT, APP, sql, update
from switch_sogo_auth_schema import CONFIG, RESTART, verify_http

OLD = 'asdig_sogo_users'
NEW = 'asdesk_sogo_users'
SCHEMA = 'asdesk_mail'
LOGIN = "'asdesk_sogo_auth'@'127.0.0.1'"


def rename():
    services()
    verify_http()
    inventory = sql(f"SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA='{SCHEMA}' "
                    f"AND TABLE_NAME IN ('{OLD}','{NEW}')")
    if inventory != f'{OLD}\tVIEW':
        raise SystemExit('Expected the original authentication view and an unused destination.')
    if sql(f"SELECT GRANTEE,PRIVILEGE_TYPE FROM information_schema.TABLE_PRIVILEGES WHERE TABLE_SCHEMA='{SCHEMA}' "
           f"AND TABLE_NAME='{OLD}'") != LOGIN+'\tSELECT':
        raise SystemExit('Unexpected grants on the original authentication view.')
    for catalog, definition in (('VIEWS', 'VIEW_DEFINITION'), ('ROUTINES', 'ROUTINE_DEFINITION'),
                                ('TRIGGERS', 'ACTION_STATEMENT'), ('EVENTS', 'EVENT_DEFINITION')):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE {definition} "
               f"REGEXP '(^|[^[:alnum:]_]){OLD}([^[:alnum:]_]|$)'") != '0':
            raise SystemExit('An existing database object refers to the old view: '+catalog)
    fields = sql(f'SHOW CREATE VIEW `{SCHEMA}`.`{OLD}`').split('\t')
    if len(fields) != 4 or fields[0] != OLD or f'`{OLD}` AS ' not in fields[1]:
        raise SystemExit('Unexpected definition of the original authentication view.')
    ddl = fields[1]
    revised_ddl = ddl.replace(f'`{OLD}` AS ', f'`{NEW}` AS ', 1)

    paths = {CONFIG, AGENT/'configure_sogo.py', APP/'server-agent/configure_sogo.py'}
    matches = subprocess.run(['/usr/bin/grep', '-rIlwF', '--exclude=*.bak*', '--exclude=*.orig*',
                              '--exclude=*.before-*', '--exclude-dir=__pycache__',
                              '--', OLD, '/etc/sogo', '/etc/systemd/system', str(AGENT), '/usr/local/sbin'],
                             check=True, stdout=subprocess.PIPE, text=True)
    extra = {Path(line) for line in matches.stdout.splitlines()} - paths
    if extra:
        raise SystemExit('Additional authentication view references need review: '+', '.join(map(str, sorted(extra))))
    for path in paths:
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review SOGo configuration path: '+str(path))
    original = CONFIG.read_bytes()
    credentials = re.findall(rb'viewURL\s*=\s*"mysql://asdesk_sogo_auth:([a-f0-9]{64})@127\.0\.0\.1:3306/asdesk_mail/asdig_sogo_users";', original)
    if len(credentials) != 1 or original.count(OLD.encode()) != 1:
        raise SystemExit('Expected exactly one SOGo authentication URL using the original view.')
    edits = {}
    for path in paths:
        before = path.read_bytes()
        after = re.sub(rb'\basdig_sogo_users\b', NEW.encode(), before)
        if after == before:
            raise SystemExit('Expected the original SOGo authentication view in '+str(path))
        if path.suffix == '.py':
            compile(after, str(path), 'exec')
        edits[path] = after
    work = Path(tempfile.mkdtemp(prefix='asdesk-sogo-auth-view-', dir='/root'))
    (work/'original-view.sql').write_text(f'USE `{SCHEMA}`;\n{ddl};\nGRANT SELECT ON {SCHEMA}.{OLD} TO {LOGIN};\n')
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'View and configuration rollback files: {work}', flush=True)

    changed = []
    created = granted = revoked = restarted = False
    try:
        sql(f'USE `{SCHEMA}`;\n'+revised_ddl)
        created = True
        if sql(f'SELECT COUNT(*) FROM {SCHEMA}.{NEW}') != sql(f'SELECT COUNT(*) FROM {SCHEMA}.{OLD}'):
            raise SystemExit('The renamed view returned a different number of rows.')
        sql(f'GRANT SELECT ON {SCHEMA}.{NEW} TO {LOGIN}')
        granted = True
        options = work/'probe-client.cnf'
        options.write_bytes(b'[client]\nuser=asdesk_sogo_auth\npassword='+credentials[0]+b'\n')
        try:
            subprocess.run(['/usr/bin/mariadb', f'--defaults-file={options}', '--protocol=tcp',
                            '--host=127.0.0.1', '-e', f'SELECT COUNT(*) FROM {SCHEMA}.{NEW}'],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=True)
        finally:
            options.unlink(missing_ok=True)
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        restarted = True
        subprocess.run(RESTART, check=True)
        verify_http()
        services()
        sql(f'REVOKE SELECT ON {SCHEMA}.{OLD} FROM {LOGIN}')
        revoked = True
        sql(f'DROP VIEW {SCHEMA}.{OLD}')
    except BaseException:
        if revoked:
            sql(f'GRANT SELECT ON {SCHEMA}.{OLD} TO {LOGIN}')
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if restarted:
            subprocess.run(RESTART, check=True)
            verify_http()
        if granted:
            sql(f'REVOKE SELECT ON {SCHEMA}.{NEW} FROM {LOGIN}')
        if created:
            sql(f'DROP VIEW {SCHEMA}.{NEW}')
        raise
    print(f'SOGo authentication now uses {SCHEMA}.{NEW}. The old view was removed.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('The ASDesk agent is busy. No changes ran.')
        rename()
