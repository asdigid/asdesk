#!/usr/bin/env python3
"""Rename Medina's Dovecot and Postfix SQL accounts."""
import fcntl
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
from migrate_mail_schema import CONFIG, FOUNDATION, services, update_foundation_hashes
from migrate_panel_schema import AGENT, APP, sql, update

ROLES = {'auth': ('dovecot_auth',), 'map': ('alias_lookup', 'domains_lookup', 'mailbox_lookup', 'sender_lookup')}
NAME = re.compile(rb'(?<![A-Za-z0-9_])asdig_mail_(?:auth|map)(?![A-Za-z0-9_])')
DOVECOT_RELOAD = ['/usr/bin/systemctl', 'reload', 'dovecot.service']


def account(prefix, role):
    return f"'{prefix}_mail_{role}'@'localhost'"


def references():
    roots = (CONFIG, Path('/etc/dovecot'), Path('/etc/postfix'), Path('/etc/sogo'),
             AGENT, FOUNDATION, Path('/usr/local/sbin'), APP/'server-agent')
    search = subprocess.run(['/usr/bin/grep', '-rIlwE', '--exclude=*.bak*', '--exclude=*.orig*',
                             '--exclude=*.before-*', '--exclude-dir=__pycache__',
                             '--exclude=rename_mail_logins.py', '--exclude=migrate_mail_schema.py',
                             '--', 'asdig_mail_(auth|map)', *map(str, roots)], check=True,
                            stdout=subprocess.PIPE, text=True)
    edits = {}
    for path in sorted({Path(line) for line in search.stdout.splitlines()}):
        if path.resolve() != path or not path.is_file() or Path('/etc/sogo') in path.parents:
            raise SystemExit('Review mail login reference: '+str(path))
        revised = NAME.sub(lambda match: match[0].replace(b'asdig_', b'asdesk_', 1), path.read_bytes())
        if path.suffix == '.py':
            compile(revised, str(path), 'exec')
        elif path.suffix == '.json':
            json.loads(revised)
        elif path.suffix == '.sh':
            subprocess.run(['/usr/bin/bash', '-n'], input=revised, check=True)
        edits[path] = revised
    expected = {CONFIG/'dovecot-sql.conf.ext', FOUNDATION/'mail_config.py'}
    expected.update(CONFIG/f'postfix-{name}.cf' for name in ('aliases', 'domains', 'mailboxes', 'senders'))
    if not expected <= edits.keys():
        raise SystemExit('Expected Dovecot, Postfix, or mail helper references are missing.')
    update_foundation_hashes(edits)
    return edits


def probe(work, prefix):
    credentials = json.loads((CONFIG/'credentials.json').read_bytes())
    for role, views in ROLES.items():
        password = credentials[f'{role}_password']
        if not isinstance(password, str) or not re.fullmatch(r'[A-Za-z0-9._~+/=-]+', password):
            raise SystemExit('Unexpected mail credential format.')
        options = work/'probe-client.cnf'
        options.write_text(f'[client]\nuser={prefix}_mail_{role}\npassword="{password}"\n')
        try:
            query = '; '.join(f'SELECT COUNT(*) FROM `{view}`' for view in views)
            result = subprocess.run(['/usr/bin/mariadb', f'--defaults-file={options}', '--protocol=socket',
                                     '--batch', 'asdesk_mail', '-e', query],
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            if result.returncode:
                raise SystemExit('Could not verify the '+role+' SQL login and its mail views.')
        finally:
            options.unlink(missing_ok=True)


def reports(prefix, role):
    login = account(prefix, role)
    return (sql(f'SHOW CREATE USER {login}'), sql(f'SHOW GRANTS FOR {login}'))


def rename():
    services()
    actual = sql("SELECT User,Host FROM mysql.user WHERE User IN "
                 "('asdig_mail_auth','asdig_mail_map','asdesk_mail_auth','asdesk_mail_map')")
    if set(actual.splitlines()) != {f'asdig_mail_{role}\tlocalhost' for role in ROLES}:
        raise SystemExit('Expected two original mail logins and no destination logins.')
    original = {role: reports('asdig', role) for role in ROLES}
    for catalogue in ('VIEWS', 'ROUTINES', 'TRIGGERS', 'EVENTS'):
        if sql(f"SELECT COUNT(*) FROM information_schema.{catalogue} WHERE DEFINER IN ('asdig_mail_auth@localhost','asdig_mail_map@localhost')") != '0':
            raise SystemExit('Mail login owns database objects that need review: '+catalogue)
    if any('ACCOUNT LOCK' in report[0].upper() for report in original.values()):
        raise SystemExit('A mail database login is already locked.')
    mailbox = sql('SELECT email FROM asdesk_mail.dovecot_auth LIMIT 1')
    if not mailbox or '\n' in mailbox:
        raise SystemExit('Expected a mailbox for the Dovecot lookup check.')
    edits = references()
    work = Path(tempfile.mkdtemp(prefix='asdesk-mail-logins-', dir='/root'))
    for path in edits:
        if path.resolve() != path or not path.is_file():
            raise SystemExit('Review mail configuration path: '+str(path))
        backup = work/path.relative_to('/')
        backup.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['/usr/bin/cp', '-aT', '--', str(path), str(backup)], check=True)
    print(f'Configuration rollback files: {work}', flush=True)
    probe(work, 'asdig')

    renamed = []
    changed = []
    try:
        for role in ROLES:
            sql(f'RENAME USER {account("asdig", role)} TO {account("asdesk", role)}')
            renamed.append(role)
            old_account, old_grants = original[role]
            new_account, new_grants = reports('asdesk', role)
            if (new_account != old_account.replace('asdig_mail_'+role, 'asdesk_mail_'+role)
                    or sorted(new_grants.splitlines())
                    != sorted(old_grants.replace('asdig_mail_'+role, 'asdesk_mail_'+role).splitlines())):
                raise SystemExit('Password, account properties, or grants differ for '+role)
        for path, content in edits.items():
            update(path, content, work)
            changed.append(path)
        probe(work, 'asdesk')
        subprocess.run(['/usr/bin/doveconf', '-n'], stdout=subprocess.DEVNULL, check=True)
        subprocess.run(DOVECOT_RELOAD, check=True)
        subprocess.run(['/usr/bin/doveadm', 'user', mailbox], stdout=subprocess.DEVNULL, check=True)
        services()
    except BaseException:
        for role in reversed(renamed):
            sql(f'RENAME USER {account("asdesk", role)} TO {account("asdig", role)}')
        for path in reversed(changed):
            update(path, (work/path.relative_to('/')).read_bytes(), work)
        if changed:
            subprocess.run(DOVECOT_RELOAD, check=True)
        raise
    print('Verified both original passwords and grant sets, both new SQL logins, and Dovecot mailbox lookup.')


if __name__ == '__main__':
    if os.geteuid() != 0 or socket.getfqdn() != 'medina.xkar.web.id':
        raise SystemExit('Run as root on Medina.')
    os.umask(0o077)
    with Path('/var/lib/asdesk-agent/agent.lock').open('r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        rename()
