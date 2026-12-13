"""Manage a constrained SSH policy and hosting account public keys."""
import base64
import binascii
import hashlib
import os
from pathlib import Path
import pwd
import re
import secrets
import stat
import tempfile

import agent

SSHD = '/usr/sbin/sshd'
POLICY = Path('/etc/ssh/sshd_config.d/00-asdig-security-hardening.conf')
HEADER = '# Managed by ASDIG Security Center.\n'
LIMIT = 65536
KEY = re.compile(r'ssh-ed25519 ([A-Za-z0-9+/=]+)(?: [^\x00-\x1f]*)?')


def config(command):
    fields = {'port', 'listenaddress', 'permitrootlogin', 'passwordauthentication', 'pubkeyauthentication',
              'authenticationmethods', 'kbdinteractiveauthentication', 'maxauthtries', 'logingracetime',
              'maxstartups', 'permittty', 'allowtcpforwarding', 'x11forwarding', 'usepam'}
    effective = command(SSHD, '-T')
    return '\n'.join(line for line in effective.splitlines() if line.split(' ', 1)[0].lower() in fields)


def hardening(command, request):
    tries, grace = request.get('tries'), request.get('grace')
    if type(tries) is not int or type(grace) is not int or not 2 <= tries <= 10 or not 15 <= grace <= 120:
        raise ValueError('Enter 2–10 authentication attempts and a grace time of 15–120 seconds.')
    main = Path('/etc/ssh/sshd_config')
    agent.trusted_chain(main)
    agent.trusted_chain(POLICY.parent)
    directives = [line.strip() for line in main.read_text().splitlines() if line.strip() and not line.lstrip().startswith('#')]
    if not directives or directives[0].lower() != 'include /etc/ssh/sshd_config.d/*.conf':
        raise ValueError('SSH must load its global drop-in directory first.')
    before = config(command)
    previous = None
    if POLICY.exists() or POLICY.is_symlink():
        agent.trusted_chain(POLICY)
        previous = POLICY.read_text()
        if not re.fullmatch(re.escape(HEADER) + r'MaxAuthTries [0-9]+\nLoginGraceTime [0-9]+\n', previous):
            raise ValueError('The SSH policy file was customized outside ASDIG.')

    def publish(contents):
        if contents is None:
            POLICY.unlink(missing_ok=True)
            return
        fd, temporary = tempfile.mkstemp(prefix='.asdig-security-', dir=POLICY.parent)
        try:
            with os.fdopen(fd, 'w') as stream:
                stream.write(contents)
            os.replace(temporary, POLICY)
            command('/usr/sbin/restorecon', str(POLICY))
        finally:
            Path(temporary).unlink(missing_ok=True)

    def stable(values):
        return [line for line in values.splitlines() if line.split(' ', 1)[0].lower() not in {'maxauthtries', 'logingracetime'}]

    try:
        publish(HEADER + f'MaxAuthTries {tries}\nLoginGraceTime {grace}\n')
        command(SSHD, '-t')
        after = config(command)
        lower = after.lower().splitlines()
        if not {f'maxauthtries {tries}', f'logingracetime {grace}'} <= set(lower) or stable(before) != stable(after):
            raise ValueError('SSH did not confirm the requested settings and unchanged access policy.')
        command('/usr/bin/systemctl', 'reload', 'sshd')
    except Exception:
        publish(previous)
        command(SSHD, '-t')
        command('/usr/bin/systemctl', 'reload', 'sshd')
        raise
    return {'message': 'SSH limits updated and the SSH service reloaded.'}


def decode_key(blob):
    try:
        data = base64.b64decode(blob, validate=True)
    except binascii.Error:
        raise ValueError('The Ed25519 public key is invalid.') from None
    if len(data) != 51 or not data.startswith(b'\0\0\0\x0bssh-ed25519\0\0\0\x20'):
        raise ValueError('The Ed25519 public key is invalid.')
    return data


def fingerprint(blob):
    digest = hashlib.sha256(decode_key(blob)).digest()
    return 'SHA256:' + base64.b64encode(digest).decode().rstrip('=')


def private_regular(fd):
    info = os.fstat(fd)
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_nlink != 1 or info.st_mode & 0o022:
        raise ValueError('The SSH key file is not a private account-owned regular file.')


def read_keys(directory):
    try:
        fd = os.open('authorized_keys', os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory)
    except FileNotFoundError:
        return None
    with os.fdopen(fd, 'rb') as stream:
        private_regular(stream.fileno())
        data = stream.read(LIMIT + 1)
    if len(data) > LIMIT:
        raise ValueError('The authorized keys file is larger than 64 KiB.')
    return data


def edit_keys(command, name, home, request, *, client=False):
    user = pwd.getpwnam(name)
    mode = request['operation']
    if user.pw_shell != '/bin/bash':
        raise ValueError('The hosting account must have SSH shell access enabled.')
    effective = command(SSHD, '-T', '-C', f'user={name},host=localhost,addr=127.0.0.1')
    file_line = next((line.split()[1:] for line in effective.splitlines()
                      if line.lower().startswith('authorizedkeysfile ')), [])
    if not {'.ssh/authorized_keys', '%h/.ssh/authorized_keys', str(home / '.ssh/authorized_keys')} & set(file_line):
        raise ValueError('The SSH service does not use the standard account key file.')
    key_id = secrets.token_hex(16)
    value = request.get('public_key')
    if mode == 'key-add':
        match = KEY.fullmatch(value) if isinstance(value, str) and len(value) <= 1024 else None
        if match is None:
            raise ValueError('Enter one Ed25519 public key.')
        blob = base64.b64encode(decode_key(match[1])).decode()

    os.setgroups([])
    os.setgid(user.pw_gid)
    os.setuid(user.pw_uid)
    os.umask(0o077)
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    home_fd = os.open(home, flags)
    try:
        if os.fstat(home_fd).st_uid != os.getuid():
            raise ValueError('The hosting home ownership changed.')
        if mode == 'key-add':
            try:
                os.mkdir('.ssh', 0o700, dir_fd=home_fd)
            except FileExistsError:
                pass
        try:
            directory = os.open('.ssh', flags, dir_fd=home_fd)
        except FileNotFoundError:
            if mode == 'read':
                return {'keys': []}
            raise
        try:
            return update_file(directory, request, key_id, blob if mode == 'key-add' else '', client=client)
        finally:
            os.close(directory)
    finally:
        os.close(home_fd)


def update_file(directory, request, key_id, blob, *, client=False):
    info = os.fstat(directory)
    if info.st_uid != os.getuid() or info.st_mode & 0o022:
        raise ValueError('The SSH directory has unsafe ownership or permissions.')
    previous = read_keys(directory)
    lines = (previous or b'').splitlines(keepends=True)
    namespace = 'asdig-client' if client else 'asdig-security'
    managed = re.compile(rf'ssh-ed25519 ([A-Za-z0-9+/=]+) {namespace}-([0-9a-f]{{32}})')
    parsed = [(line, managed.fullmatch(line.rstrip(b'\r\n').decode('utf-8', errors='replace'))) for line in lines]
    operation = request['operation']
    if operation == 'read':
        return {'keys': [{'id': key[2], 'fingerprint': fingerprint(key[1])} for _, key in parsed if key]}
    if operation == 'key-add':
        if any(blob.encode() in line.split() for line in lines):
            raise ValueError('That key already exists in the hosting account.')
        data = previous or b''
        if data and not data.endswith(b'\n'):
            data += b'\n'
        data += f'ssh-ed25519 {blob} {namespace}-{key_id}\n'.encode()
    elif operation == 'key-remove':
        data = b''.join(line for line, key in parsed if key is None or key[2] != request.get('key_id'))
        if data == (previous or b''):
            raise ValueError('That managed SSH key was not found.')
    else:
        raise ValueError('Unknown SSH key operation.')
    if len(data) > LIMIT:
        raise ValueError('The authorized keys file would exceed 64 KiB.')
    temporary = '.asdig-key-' + secrets.token_hex(16)
    fd = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600, dir_fd=directory)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        if read_keys(directory) != previous:
            raise ValueError('The authorized keys file changed. Reload and try again.')
        os.replace(temporary, 'authorized_keys', src_dir_fd=directory, dst_dir_fd=directory)
    finally:
        try:
            os.unlink(temporary, dir_fd=directory)
        except FileNotFoundError:
            pass
    return {'message': 'Hosting SSH public key updated.'}
