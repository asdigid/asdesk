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
PORT_POLICY = Path('/etc/ssh/sshd_config.d/00-asdig-ssh-ports.conf')
PORT_HEADER = '# Managed by ASDIG Security Center. Keep these listeners until the replacement is tested.\n'
MAIN_CONFIG = Path('/etc/ssh/sshd_config')
TERMINAL_UNIT = Path('/etc/systemd/system/asdesk-web-terminal.service')
TERMINAL_ENV = Path('/etc/asdesk-web-terminal.env')
LIMIT = 65536
KEY = re.compile(r'ssh-ed25519 ([A-Za-z0-9+/=]+)(?: [^\x00-\x1f]*)?')


def config(command):
    fields = {'port', 'listenaddress', 'permitrootlogin', 'passwordauthentication', 'pubkeyauthentication',
              'authenticationmethods', 'kbdinteractiveauthentication', 'maxauthtries', 'logingracetime',
              'maxstartups', 'permittty', 'allowtcpforwarding', 'x11forwarding', 'usepam'}
    effective = command(SSHD, '-T')
    return '\n'.join(line for line in effective.splitlines() if line.split(' ', 1)[0].lower() in fields)


def active_ports(command):
    ports = set()
    for line in command(SSHD, '-T').splitlines():
        fields = line.split()
        if fields and fields[0].lower() == 'port' and len(fields) == 2 and fields[1].isdigit():
            port = int(fields[1])
            if 1 <= port <= 65535:
                ports.add(port)
    if not ports:
        raise ValueError('The active SSH configuration did not report a listening port.')
    return sorted(ports)


def read_main_config():
    agent.trusted_chain(MAIN_CONFIG)
    info = MAIN_CONFIG.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise ValueError('The main SSH configuration file is not a trusted root-owned file.')
    contents = MAIN_CONFIG.read_text()
    if len(contents.encode('utf-8')) > LIMIT:
        raise ValueError('The main SSH configuration file is too large to edit here.')
    return contents


def save_main_config(command, request):
    contents = request.get('sshd_config')
    if not isinstance(contents, str) or not contents or len(contents.encode('utf-8')) > LIMIT:
        raise ValueError('Provide a non-empty SSH configuration no larger than 64 KiB.')
    if request.get('ssh_config_recovery') is not True:
        raise ValueError('Confirm that you have another SSH session or provider console available.')
    if '\x00' in contents or any(ord(character) < 32 and character not in '\n\r\t' for character in contents):
        raise ValueError('The SSH configuration contains unsupported control characters.')

    agent.trusted_chain(MAIN_CONFIG)
    info = MAIN_CONFIG.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise ValueError('The main SSH configuration file is not a trusted root-owned file.')
    previous = MAIN_CONFIG.read_bytes()
    previous_ports = active_ports(command)
    managed = managed_ports()
    if managed is not None and managed != previous_ports:
        raise ValueError('SSH ports changed outside ASDesk. Reload the page and review the server configuration.')

    def write_config(data):
        descriptor, temporary = tempfile.mkstemp(prefix='.asdesk-sshd-config-', dir=MAIN_CONFIG.parent)
        try:
            with os.fdopen(descriptor, 'wb') as stream:
                stream.write(data)
                stream.flush()
                os.fchmod(stream.fileno(), stat.S_IMODE(info.st_mode))
                os.fchown(stream.fileno(), info.st_uid, info.st_gid)
                os.fsync(stream.fileno())
            os.replace(temporary, MAIN_CONFIG)
            command('/usr/sbin/restorecon', str(MAIN_CONFIG))
        finally:
            Path(temporary).unlink(missing_ok=True)

    try:
        write_config(contents.encode('utf-8'))
        command(SSHD, '-t')
        if active_ports(command) != previous_ports:
            raise ValueError('The editor cannot change SSH listening ports. Use the staged port controls above.')
        command('/usr/bin/systemctl', 'reload', 'sshd')
        if not all(port_is_listening(command, port) for port in previous_ports):
            raise ValueError('SSH did not retain every current listener. The previous configuration was restored.')
    except Exception:
        write_config(previous)
        command(SSHD, '-t')
        command('/usr/bin/systemctl', 'reload', 'sshd')
        raise

    return {'message': 'The main SSH configuration passed validation and SSH reloaded with all existing listening ports.'}


def managed_ports():
    if not PORT_POLICY.exists() and not PORT_POLICY.is_symlink():
        return None
    agent.trusted_chain(PORT_POLICY)
    contents = PORT_POLICY.read_text()
    if not contents.startswith(PORT_HEADER):
        raise ValueError('The SSH port file is not managed by ASDesk; review it from the server console.')
    ports = []
    for line in contents[len(PORT_HEADER):].splitlines():
        match = re.fullmatch(r'Port ([1-9][0-9]{0,4})', line)
        if match is None or not 1 <= int(match[1]) <= 65535:
            raise ValueError('The ASDesk SSH port file was customized; review it from the server console.')
        ports.append(int(match[1]))
    if not ports or len(ports) != len(set(ports)):
        raise ValueError('The ASDesk SSH port file has an invalid listener list.')
    return sorted(ports)


def port_is_listening(command, port):
    for line in command('/usr/sbin/ss', '-H', '-ltn').splitlines():
        fields = line.split()
        if len(fields) >= 4:
            address = fields[3]
            if address.rsplit(':', 1)[-1] == str(port):
                return True
    return False


def ensure_selinux_port(command, port):
    if command('/usr/sbin/getenforce').strip() == 'Disabled':
        return False
    local_listing = command('/usr/sbin/semanage', 'port', '-l', '-C')
    listing = command('/usr/sbin/semanage', 'port', '-l')

    def assigned_type(contents):
        for line in contents.splitlines():
            fields = line.split()
            if len(fields) < 3 or fields[1] != 'tcp':
                continue
            for item in ''.join(fields[2:]).split(','):
                if not item:
                    continue
                bounds = item.split('-', 1)
                if len(bounds) == 1:
                    matches = port == int(bounds[0])
                else:
                    matches = int(bounds[0]) <= port <= int(bounds[1])
                if matches:
                    return fields[0]
        return None

    local_type = assigned_type(local_listing)
    if local_type is not None:
        if local_type != 'ssh_port_t':
            raise ValueError('SELinux locally assigns this port to another service; review it from the server console.')
        return False
    existing_type = assigned_type(listing)
    if existing_type == 'ssh_port_t':
        return False
    if existing_type not in {None, 'unreserved_port_t'}:
        raise ValueError('SELinux assigns this port to another service; review it from the server console.')
    command('/usr/sbin/semanage', 'port', '-a', '-t', 'ssh_port_t', '-p', 'tcp', str(port))
    return True


def sync_web_terminal_port(command, ports):
    if not TERMINAL_UNIT.exists() and not TERMINAL_UNIT.is_symlink():
        return
    agent.trusted_chain(TERMINAL_UNIT)
    agent.trusted_chain(TERMINAL_ENV.parent)
    unit_contents = TERMINAL_UNIT.read_text()
    default_match = re.search(r'^Environment=ASDIG_TERMINAL_SSH_PORT=([1-9][0-9]{0,4})$', unit_contents, re.M)
    if TERMINAL_ENV.exists() or TERMINAL_ENV.is_symlink():
        agent.trusted_chain(TERMINAL_ENV)
        previous = TERMINAL_ENV.read_text()
        env_match = re.fullmatch(r'ASDIG_TERMINAL_SSH_PORT=([1-9][0-9]{0,4})\n?', previous)
        if env_match is None or not 1 <= int(env_match[1]) <= 65535:
            raise ValueError('The Web Terminal SSH port file needs review before changing this listener.')
        previous_port = int(env_match[1])
    elif default_match is not None:
        previous = None
        previous_port = int(default_match[1])
    else:
        return
    if previous_port in ports:
        return
    next_port = ports[0]
    active = command('/usr/bin/systemctl', 'show', '--property=ActiveState', '--value', 'asdesk-web-terminal.service').strip() == 'active'
    descriptor, temporary = tempfile.mkstemp(prefix='.asdig-terminal-ssh-', dir=TERMINAL_ENV.parent)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(f'ASDIG_TERMINAL_SSH_PORT={next_port}\n')
            stream.flush()
            os.fchmod(stream.fileno(), 0o644)
            os.fsync(stream.fileno())
        os.replace(temporary, TERMINAL_ENV)
        command('/usr/sbin/restorecon', str(TERMINAL_ENV))
        if active:
            command('/usr/bin/systemctl', 'restart', 'asdesk-web-terminal.service')
            command('/usr/bin/systemctl', 'is-active', '--quiet', 'asdesk-web-terminal.service')
    except Exception:
        if previous is None:
            TERMINAL_ENV.unlink(missing_ok=True)
        else:
            descriptor, rollback = tempfile.mkstemp(prefix='.asdig-terminal-ssh-rollback-', dir=TERMINAL_ENV.parent)
            try:
                with os.fdopen(descriptor, 'w') as stream:
                    stream.write(previous)
                    stream.flush()
                    os.fchmod(stream.fileno(), 0o644)
                    os.fsync(stream.fileno())
                os.replace(rollback, TERMINAL_ENV)
                command('/usr/sbin/restorecon', str(TERMINAL_ENV))
            finally:
                Path(rollback).unlink(missing_ok=True)
        if active:
            command('/usr/bin/systemctl', 'restart', 'asdesk-web-terminal.service')
        raise
    finally:
        Path(temporary).unlink(missing_ok=True)


def publish_ports(command, ports):
    agent.trusted_chain(PORT_POLICY.parent)
    previous = managed_ports()
    ports = sorted(set(ports))
    contents = PORT_HEADER + ''.join(f'Port {port}\n' for port in ports)
    descriptor, temporary = tempfile.mkstemp(prefix='.asdig-ssh-ports-', dir=PORT_POLICY.parent)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(contents)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, PORT_POLICY)
        command('/usr/sbin/restorecon', str(PORT_POLICY))
        command(SSHD, '-t')
        if active_ports(command) != sorted(set(ports)):
            raise ValueError('Other SSH configuration still defines a different port list; review it from the server console.')
        command('/usr/bin/systemctl', 'reload', 'sshd')
        if not all(port_is_listening(command, port) for port in ports):
            raise ValueError('SSH did not open every requested listener. The previous port settings were restored.')
        sync_web_terminal_port(command, ports)
    except Exception:
        if previous is None:
            PORT_POLICY.unlink(missing_ok=True)
        else:
            descriptor, rollback = tempfile.mkstemp(prefix='.asdig-ssh-ports-rollback-', dir=PORT_POLICY.parent)
            try:
                with os.fdopen(descriptor, 'w') as stream:
                    stream.write(PORT_HEADER + ''.join(f'Port {port}\n' for port in previous))
                    stream.flush()
                    os.fsync(stream.fileno())
                os.replace(rollback, PORT_POLICY)
                command('/usr/sbin/restorecon', str(PORT_POLICY))
            finally:
                Path(rollback).unlink(missing_ok=True)
        command(SSHD, '-t')
        command('/usr/bin/systemctl', 'reload', 'sshd')
        raise
    finally:
        Path(temporary).unlink(missing_ok=True)


def add_port(command, request):
    port = request.get('ssh_port')
    if type(port) is not int or not 1024 <= port <= 65535:
        raise ValueError('Choose a new SSH port between 1024 and 65535.')
    current = active_ports(command)
    managed = managed_ports()
    if managed is not None and managed != current:
        raise ValueError('SSH ports changed outside ASDesk. Reload the page and review the server configuration.')
    if port in current:
        raise ValueError('That port is already an active SSH listener.')
    if port_is_listening(command, port):
        raise ValueError('Another service is already listening on that port.')
    added_label = ensure_selinux_port(command, port)
    try:
        publish_ports(command, [*current, port])
    except Exception:
        if added_label:
            command('/usr/sbin/semanage', 'port', '-d', '-p', 'tcp', str(port))
        raise
    return {'message': f'SSH is now listening on port {port} and the existing port(s). Open TCP {port} in any server or provider firewalls, then test a new SSH login before removing an old port.'}


def remove_port(command, request):
    port = request.get('remove_port')
    if type(port) is not int or not 1 <= port <= 65535:
        raise ValueError('Choose a valid SSH listener to remove.')
    if request.get('port_tested') is not True:
        raise ValueError('Confirm that you tested a new SSH login from a separate terminal first.')
    current = active_ports(command)
    managed = managed_ports()
    if managed is None or managed != current:
        raise ValueError('Manageable ASDesk SSH port configuration was not found. Review Port directives from the server console.')
    if port not in current:
        raise ValueError('That port is not an active SSH listener. Reload the page and try again.')
    remaining = [active for active in current if active != port]
    if not remaining:
        raise ValueError('At least one SSH listener must remain active.')
    publish_ports(command, remaining)
    return {'message': f'SSH no longer listens on port {port}. Remove its firewall allowance separately if it is no longer needed.'}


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
