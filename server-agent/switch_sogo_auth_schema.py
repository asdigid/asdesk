#!/usr/bin/env python3
"""Point SOGo authentication at the current mail schema on Medina."""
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
from migrate_panel_schema import AGENT, APP, sql, update

CONFIG = Path('/etc/sogo/sogo.conf')
LOGIN = "'asdig_sogo_auth'@'127.0.0.1'"
OLD_VIEW = 'asdig_mail.asdig_sogo_users'
NEW_VIEW = 'asdesk_mail.asdig_sogo_users'
RESTART = ['/usr/bin/systemctl', 'restart', 'sogod.service']


def verify_http():
    for _ in range(25):
        response = subprocess.run(['/usr/bin/curl', '--noproxy', '*', '--silent', '--max-time', '2',
                                   '--output', '/dev/null', '--write-out', '%{http_code}',
                                   'http://127.0.0.1:20000/SOGo/'], capture_output=True, text=True)
        if response.returncode == 0 and response.stdout.startswith(('2', '3')):
            return
        time.sleep(1)
    raise SystemExit('SOGo did not answer its local web check.')


def privileges():
    return {line.partition(' to ')[0] for line in
            sql(f'SHOW GRANTS FOR {LOGIN}').lower().replace('`', '').splitlines()}


def switch():
    services()
    verify_http()
    if privileges() != {'grant usage on *.*', f'grant select on {OLD_VIEW}'}:
        raise SystemExit('SOGo authentication grants differ from the reviewed configuration.')
    if sql(f'SELECT COUNT(*) FROM {OLD_VIEW}') != sql(f'SELECT COUNT(*) FROM {NEW_VIEW}'):
        raise SystemExit('The old and new SOGo authentication views have different row counts.')
    for path in (CONFIG, AGENT/'configure_sogo.py', APP/'server-agent/configure_sogo.py'):
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review SOGo configuration path: '+str(path))
    original = CONFIG.read_bytes()
    matches = re.findall(rb'viewURL\s*=\s*"mysql://asdig_sogo_auth:([a-f0-9]{64})@127\.0\.0\.1:3306/asdig_mail/asdig_sogo_users";', original)
    if len(matches) != 1:
        raise SystemExit('Expected one existing SOGo authentication URL.')
    old_path = b'/asdig_mail/asdig_sogo_users'
    if original.count(old_path) != 1:
        raise SystemExit('Unexpected duplicate SOGo authentication URL.')
    edits = {CONFIG: original.replace(old_path, b'/asdesk_mail/asdig_sogo_users')}
    for path in (AGENT/'configure_sogo.py', APP/'server-agent/configure_sogo.py'):
        before = path.read_bytes()
        revised = re.sub(rb'\basdig_mail\b', b'asdesk_mail', before)
        if revised == before:
            raise SystemExit('Expected a SOGo authentication schema reference in '+str(path))
        compile(revised, str(path), 'exec')
        edits[path] = revised
    work = Path(tempfile.mkdtemp(prefix='asdesk-sogo-auth-', dir='/root'))
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Configuration rollback files: {work}', flush=True)

    changed = []
    granted = revoked = restart_attempted = False
    try:
        sql(f'GRANT SELECT ON {NEW_VIEW} TO {LOGIN}')
        granted = True
        options = work/'probe-client.cnf'
        options.write_bytes(b'[client]\nuser=asdig_sogo_auth\npassword='+matches[0]+b'\n')
        try:
            subprocess.run(['/usr/bin/mariadb', f'--defaults-file={options}', '--protocol=tcp',
                            '--host=127.0.0.1', '--batch', '--skip-column-names',
                            '-e', f'SELECT COUNT(*) FROM {NEW_VIEW}'], stdout=subprocess.DEVNULL,
                           stderr=subprocess.DEVNULL, check=True)
        finally:
            options.unlink(missing_ok=True)
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        restart_attempted = True
        subprocess.run(RESTART, check=True)
        verify_http()
        sql(f'REVOKE SELECT ON {OLD_VIEW} FROM {LOGIN}')
        revoked = True
        if privileges() != {'grant usage on *.*', f'grant select on {NEW_VIEW}'}:
            raise SystemExit('Unexpected SOGo authentication grants after switching schemas.')
        services()
    except BaseException:
        if revoked:
            sql(f'GRANT SELECT ON {OLD_VIEW} TO {LOGIN}')
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if restart_attempted:
            subprocess.run(RESTART, check=True)
            verify_http()
        if granted:
            sql(f'REVOKE SELECT ON {NEW_VIEW} FROM {LOGIN}')
        raise
    print('Verified the new SOGo authentication view and local web response. Postfix remains stopped.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        switch()
