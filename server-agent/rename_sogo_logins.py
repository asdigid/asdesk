#!/usr/bin/env python3
"""Rename Medina's SOGo SQL accounts while retaining both database paths."""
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
from switch_sogo_auth_schema import CONFIG, verify_http

ROLES = {
    'auth': (b'asdesk_mail/asdig_sogo_users',),
    'store': (b'asdig_sogo/sogo_user_profile', b'asdig_sogo/sogo_folder_info', b'asdig_sogo/sogo_sessions_folder'),
}
NAMES = re.compile(rb'(?<![A-Za-z0-9_])asdig_sogo_(?:auth|store)(?![A-Za-z0-9_])')
SYSTEMCTL = '/usr/bin/systemctl'
UNIT = 'sogod.service'


def login(prefix, role):
    return f"'{prefix}_sogo_{role}'@'127.0.0.1'"


def report(prefix, role):
    account = login(prefix, role)
    return sql(f'SHOW CREATE USER {account}'), sql(f'SHOW GRANTS FOR {account}')


def probe(work, prefix, credentials):
    options = work/'probe-client.cnf'
    for role, resources in ROLES.items():
        options.write_bytes(f'[client]\nuser={prefix}_sogo_{role}\npassword='.encode()+credentials[role]+b'\n')
        try:
            query = '; '.join('SELECT 1 FROM '+name.decode().replace('/', '.')+' LIMIT 1' for name in resources)
            subprocess.run(['/usr/bin/mariadb', f'--defaults-file={options}', '--protocol=tcp',
                            '--host=127.0.0.1', '--batch', '-e', query], stdout=subprocess.DEVNULL,
                           stderr=subprocess.DEVNULL, check=True)
        finally:
            options.unlink(missing_ok=True)


def rename():
    services()
    verify_http()
    accounts = sql("SELECT User,Host FROM mysql.user WHERE User IN "
                   "('asdig_sogo_auth','asdig_sogo_store','asdesk_sogo_auth','asdesk_sogo_store')")
    if set(accounts.splitlines()) != {f'asdig_sogo_{role}\t127.0.0.1' for role in ROLES}:
        raise SystemExit('Expected two original SOGo accounts and no destination accounts.')
    for catalog in ('VIEWS', 'ROUTINES', 'TRIGGERS', 'EVENTS'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalog} WHERE DEFINER IN ('asdig_sogo_auth@127.0.0.1','asdig_sogo_store@127.0.0.1')") != '0':
            raise SystemExit('SOGo accounts own database objects requiring review: '+catalog)
    original_reports = {role: report('asdig', role) for role in ROLES}
    expected_grants = {'auth': 'grant select on asdesk_mail.asdig_sogo_users',
                       'store': 'grant all privileges on asdig_sogo.*'}
    for role, (account, grants) in original_reports.items():
        scopes = {line.partition(' to ')[0] for line in grants.lower().replace('`', '').splitlines()}
        if ('ACCOUNT LOCK' in account.upper() or 'WITH GRANT OPTION' in grants.upper()
                or scopes != {'grant usage on *.*', expected_grants[role]}):
            raise SystemExit('Unexpected SOGo account state or grants for '+role)

    source = APP/'server-agent/configure_sogo.py'
    installed = AGENT/'configure_sogo.py'
    paths = {CONFIG, source, installed}
    for path in paths:
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review SOGo configuration path: '+str(path))
    result = subprocess.run(['/usr/bin/grep', '-rIlwE', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__', '--',
                             'asdig_sogo_(auth|store)', '/etc/sogo', '/etc/systemd/system',
                             '/etc/asdesk-agent', str(AGENT), '/usr/local/sbin'],
                            check=True, stdout=subprocess.PIPE, text=True)
    extra = {Path(line) for line in result.stdout.splitlines()} - paths
    if extra:
        raise SystemExit('Additional SOGo login references require review: '+', '.join(map(str, sorted(extra))))
    original = CONFIG.read_bytes()
    credentials = {}
    for role, resources in ROLES.items():
        urls = re.findall(rb'mysql://asdig_sogo_'+role.encode()+rb':([a-f0-9]{64})@127\.0\.0\.1:3306/([^"\s]+)', original)
        if {resource for _, resource in urls} != set(resources) or len({secret for secret, _ in urls}) != 1:
            raise SystemExit('Unexpected SOGo database URLs for '+role)
        credentials[role] = urls[0][0]
    edits = {}
    for path in paths:
        edits[path], count = NAMES.subn(lambda match: match[0].replace(b'asdig_', b'asdesk_', 1), path.read_bytes())
        if count < 2:
            raise SystemExit('Expected both SOGo database names in '+str(path))
        if path.suffix == '.py':
            compile(edits[path], str(path), 'exec')
    work = Path(tempfile.mkdtemp(prefix='asdesk-sogo-logins-', dir='/root'))
    for path in edits:
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Configuration rollback files: {work}', flush=True)
    probe(work, 'asdig', credentials)

    renamed, changed = [], []
    stopped = False
    try:
        stopped = True
        subprocess.run([SYSTEMCTL, 'stop', UNIT], check=True)
        for role in ROLES:
            sql(f'RENAME USER {login("asdig", role)} TO {login("asdesk", role)}')
            renamed.append(role)
            old_account, old_grants = original_reports[role]
            new_account, new_grants = report('asdesk', role)
            previous, current = f'asdig_sogo_{role}', f'asdesk_sogo_{role}'
            if (new_account != old_account.replace(previous, current)
                    or sorted(new_grants.splitlines()) != sorted(old_grants.replace(previous, current).splitlines())):
                raise SystemExit('SOGo password settings or grants differ for '+role)
        probe(work, 'asdesk', credentials)
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        subprocess.run([SYSTEMCTL, 'start', UNIT], check=True)
        verify_http()
        services()
    except BaseException:
        if stopped:
            subprocess.run([SYSTEMCTL, 'stop', UNIT], check=True)
        for role in reversed(renamed):
            sql(f'RENAME USER {login("asdesk", role)} TO {login("asdig", role)}')
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if stopped:
            subprocess.run([SYSTEMCTL, 'start', UNIT], check=True)
            verify_http()
        raise
    print('Verified both original authentication settings and grant sets, both new SOGo SQL logins, and SOGo HTTP.')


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
