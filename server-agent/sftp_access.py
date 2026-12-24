#!/usr/bin/python3
"""Manage key-only SFTP access through the panel broker and a separate sshd."""
import base64
import binascii
import fcntl
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tempfile

import agent

STATE = Path('/var/lib/asdesk-sftp')
RECORDS = STATE / 'records'
JAILS = STATE / 'jails'
DIR = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
ACTIVE = {'active', 'ssl_pending'}
USERNAME = re.compile(r'[a-z][a-z0-9_]{2,15}')
SEGMENT = re.compile(r'[A-Za-z0-9_. -]{1,255}')


def identifier(value):
    if type(value) is not int or not 1 <= value < 10**18:
        raise ValueError('Invalid account identifier.')
    return value


def key_data(value):
    if not isinstance(value, str) or len(value) > 1024 or not re.fullmatch(
        r'ssh-ed25519 [A-Za-z0-9+/=]+(?: [^\x00-\x1f]*)?', value
    ):
        raise ValueError('Enter a single Ed25519 public key.')
    try:
        blob = base64.b64decode(value.split(' ')[1], validate=True)
    except binascii.Error:
        raise ValueError('The Ed25519 public key is invalid.') from None
    if len(blob) != 51 or not blob.startswith(b'\0\0\0\x0bssh-ed25519\0\0\0\x20'):
        raise ValueError('The Ed25519 public key is invalid.')
    key = 'ssh-ed25519 ' + base64.b64encode(blob).decode()
    fingerprint = 'SHA256:' + base64.b64encode(hashlib.sha256(blob).digest()).decode().rstrip('=')
    return key, fingerprint


def directory_parts(value):
    if value is None or value == '':
        return []
    if not isinstance(value, str) or len(value) > 512:
        raise ValueError('Choose a directory relative to the account home.')
    parts = value.split('/')
    if any(not SEGMENT.fullmatch(part) or part in {'.', '..'} for part in parts):
        raise ValueError('Choose a directory relative to the account home.')
    return parts


def valid_username(name):
    return isinstance(name, str) and bool(USERNAME.fullmatch(name)) and name not in agent.RESERVED


def root_directory(path, mode):
    path.mkdir(mode=mode, exist_ok=True)
    agent.trusted_chain(path)
    if not stat.S_ISDIR(path.lstat().st_mode):
        raise ValueError('Invalid SFTP storage directory.')
    if stat.S_IMODE(path.lstat().st_mode) != mode:
        path.chmod(mode)


def check_db():
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)


def account(where):
    result = agent.sql(
        "SELECT JSON_OBJECT('id',id,'username',username,'status',status,'shell',ssh_enabled)"
        ' FROM hosting_accounts WHERE ' + where
    )
    return json.loads(result) if result else None


def account_by_username(name):
    if not valid_username(name):
        return None
    return account('CAST(username AS BINARY)=0x' + name.encode('ascii').hex())


def eligible(row):
    return row and row['status'] in ACTIVE and int(row['shell']) == 0 and valid_username(row['username'])


def source(row, directory):
    name = row['username']
    if not eligible(row):
        raise ValueError('Choose an active hosting account with SSH shell access disabled.')
    user = pwd.getpwnam(name)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != '/home/' + name or user.pw_shell != '/sbin/nologin':
        raise ValueError('The hosting account Linux identity could not be verified.')
    agent.trusted_chain(Path('/home'))
    fd = os.open('/home', DIR)
    try:
        for segment in [name, *directory_parts(directory)]:
            child = os.open(segment, DIR, dir_fd=fd)
            os.close(fd)
            fd = child
            if os.fstat(fd).st_uid != user.pw_uid:
                raise ValueError('Each directory must belong to the selected hosting account.')
        return fd, user.pw_uid
    except BaseException:
        os.close(fd)
        raise


def record_path(account_id):
    return RECORDS / (str(identifier(account_id)) + '.json')


def read_record(path):
    try:
        agent.root_owned(path, True)
        return json.loads(path.read_text())
    except FileNotFoundError:
        return None


def write_record(path, record):
    fd, temporary = tempfile.mkstemp(dir=RECORDS, prefix='.record-')
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(record, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        Path(temporary).unlink(missing_ok=True)


def command(*args, pass_fds=()):
    subprocess.run(args, check=True, capture_output=True, timeout=8, pass_fds=pass_fds, env=agent.ENV)


def mount_flags(target):
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        fields = line.split()
        if fields[4] == str(target):
            return set(fields[5].split(','))
    return set()


def attached(target, fd):
    return {'nosuid', 'nodev', 'noexec'} <= mount_flags(target) and os.path.samestat(target.stat(), os.fstat(fd))


def jail_target(name):
    return JAILS / name / 'files'


def mount_source(name, fd):
    target = jail_target(name)
    root_directory(target.parent, 0o755)
    if attached(target, fd):
        return
    if mount_flags(target):
        command('/usr/bin/umount', '--lazy', str(target))
    root_directory(target, 0o555)
    command('/usr/bin/mount', '-i', '--no-canonicalize', '--bind', '/proc/self/fd/' + str(fd), str(target), pass_fds=(fd,))
    try:
        command('/usr/bin/mount', '-i', '-o', 'remount,bind,nosuid,nodev,noexec', str(target))
        if not attached(target, fd):
            raise ValueError('The SFTP jail mount could not be verified.')
    except BaseException:
        command('/usr/bin/umount', '--lazy', str(target))
        raise


def get_state():
    root_directory(STATE, 0o755)
    root_directory(JAILS, 0o755)
    root_directory(RECORDS, 0o700)
    fd = os.open(STATE / '.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    lock = os.fdopen(fd, 'r+')
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        lock.close()
        raise ValueError('SFTP settings are busy. Try again in a moment.') from None
    return lock


def entries():
    for path in sorted(RECORDS.glob('[0-9]*.json')):
        record = read_record(path)
        if record:
            yield record


def live_record(record, row):
    if not eligible(row) or row['username'] != record['username']:
        return False
    fd, uid = source(row, record['directory'])
    try:
        return uid == record['uid'] and attached(jail_target(row['username']), fd)
    finally:
        os.close(fd)


def list_entries():
    result = []
    for record in entries():
        status = 'Disabled'
        if record['enabled']:
            try:
                row = account('id=' + str(record['account']))
                status = 'Enabled' if live_record(record, row) else 'Unavailable'
            except (OSError, ValueError, KeyError, agent.Refused):
                status = 'Unavailable'
        result.append({
            'account': record['account'], 'username': record['username'],
            'path': '/home/' + record['username'] + ('/' + record['directory'] if record['directory'] else ''),
            'fingerprint': record['fingerprint'], 'status': status,
        })
    return {'entries': result}


def reconcile_mount(account_id):
    check_db()
    record = read_record(record_path(account_id))
    if not record or record['account'] != account_id or not valid_username(record['username']):
        raise ValueError('Invalid SFTP mount record.')
    name = record['username']
    row = account_by_username(name)
    if not record['enabled']:
        target = jail_target(name)
        if (row is None or row['id'] == account_id) and mount_flags(target):
            agent.trusted_chain(target.parent)
            command('/usr/bin/umount', '--lazy', str(target))
        return
    if not eligible(row) or row['id'] != account_id:
        raise ValueError('SFTP account is no longer eligible.')
    fd, uid = source(row, record['directory'])
    try:
        if uid != record['uid']:
            raise ValueError('The Linux identity changed.')
        mount_source(name, fd)
    finally:
        os.close(fd)


def request_mount(account_id):
    # The file workspace runs with PrivateTmp. Let systemd start the narrowly
    # scoped mount worker so the dedicated sshd can see the jail.
    subprocess.run(['/usr/bin/systemctl', 'start', f'asdesk-sftp-mount@{account_id}.service'],
                   check=True, capture_output=True, timeout=20, env=agent.ENV)


def update(request, operation):
    account_id = identifier(request.get('account'))
    path = record_path(account_id)
    previous = read_record(path)
    if operation in {'disable', 'revoke'}:
        if previous is None:
            return {}
        write_record(path, {**previous, 'enabled': False})
        request_mount(account_id)
        if operation == 'revoke':
            path.unlink()
        return {}

    if operation == 'enable':
        if previous is None:
            raise ValueError('Save a public key before enabling access.')
        directory = previous['directory']
        key, fingerprint = key_data(previous['key'])
    else:
        directory = '/'.join(directory_parts(request.get('directory')))
        key, fingerprint = key_data(request.get('public_key'))
    row = account('id=' + str(account_id))
    fd, uid = source(row, directory)
    try:
        if operation == 'enable' and (previous['uid'] != uid or previous['username'] != row['username']):
            raise ValueError('The Linux identity changed. Save a new public key to enable access.')
    finally:
        os.close(fd)
    record = {'account': account_id, 'username': row['username'], 'uid': uid,
              'directory': directory, 'key': key, 'fingerprint': fingerprint, 'enabled': True}
    write_record(path, record)
    try:
        request_mount(account_id)
    except (OSError, subprocess.SubprocessError):
        write_record(path, previous if previous else {**record, 'enabled': False})
        request_mount(account_id)
        if previous is None:
            path.unlink()
        raise
    return {}


def dispatch(request):
    actor = identifier(request.get('actor'))
    if agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(actor) + ' AND is_admin=1 AND is_active=1') != '1':
        raise ValueError('SFTP management requires an active administrator.')
    operation = request.get('operation')
    try:
        with get_state():
            if operation == 'list':
                return list_entries()
            if operation in {'save', 'enable', 'disable', 'revoke'}:
                return update(request, operation)
    except (OSError, subprocess.SubprocessError, agent.Refused, KeyError):
        raise ValueError('The SFTP operation could not be confirmed. Check the account directory and service.') from None
    raise ValueError('Unknown SFTP operation.')


def authorized_keys(name):
    if not valid_username(name):
        return
    check_db()
    row = account_by_username(name)
    if not eligible(row):
        return
    record = read_record(record_path(row['id']))
    if record and record['enabled'] and live_record(record, row):
        key, _ = key_data(record['key'])
        print('restrict ' + key)


def restore():
    check_db()
    with get_state():
        for record in entries():
            if not record['enabled']:
                continue
            try:
                row = account('id=' + str(record['account']))
                if not eligible(row) or row['username'] != record['username']:
                    continue
                fd, uid = source(row, record['directory'])
                try:
                    if uid == record['uid']:
                        mount_source(row['username'], fd)
                finally:
                    os.close(fd)
            except (OSError, ValueError, KeyError, subprocess.SubprocessError, agent.Refused):
                print('Could not restore SFTP jail for account ' + str(record['account']), file=sys.stderr)


if __name__ == '__main__':
    if len(sys.argv) == 3 and sys.argv[1] == 'key':
        try:
            authorized_keys(sys.argv[2])
        except (OSError, ValueError, KeyError, subprocess.SubprocessError, agent.Refused):
            sys.exit('SFTP key lookup failed.')
    elif len(sys.argv) == 3 and sys.argv[1] == 'reconcile-mount' and os.geteuid() == 0:
        reconcile_mount(identifier(int(sys.argv[2])))
    elif sys.argv[1:] == ['restore']:
        restore()
    else:
        sys.exit('Expected key or restore.')
