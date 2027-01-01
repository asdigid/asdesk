"""CSF operations exposed through the administrator-only security agent."""
import base64
import binascii
import fcntl
import hashlib
import ipaddress
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

import agent

CONFIG = Path('/etc/csf')
SYSTEMCTL = '/usr/bin/systemctl'
CSF = Path('/usr/sbin/csf')
CONTROL_UNIT = 'asdig-csf-control.service'
SECURITY_LOCK = '/run/asdesk-security-center.lock'
EDITOR_LIMIT = 262144
MISSING_REVISION = hashlib.sha256(b'missing CSF file').hexdigest()
HOOKS = {'pre-script', 'post-script'}
FILES = {
    'config': CONFIG / 'csf.conf',
    'allow-file': CONFIG / 'csf.allow',
    'deny-file': CONFIG / 'csf.deny',
    'pre-script': CONFIG / 'csfpre.sh',
    'post-script': CONFIG / 'csfpost.sh',
}
READ_COMMANDS = {
    'iptables': ['-l'],
    'ip6tables': ['-l6'],
    'check-updates': ['-c'],
}
CONTROL_COMMANDS = {
    'enable': ['-e'], 'disable': ['-x'], 'restart': ['-ra'], 'quick-restart': ['-q'],
    'flush-permanent': ['-df'], 'flush-temporary': ['-tf'],
}


def trusted_file(path):
    agent.trusted_chain(path)
    if not path.is_file():
        raise ValueError('The requested CSF file is unavailable.')
    return path


def firewall_state(command, unit):
    return command(SYSTEMCTL, 'show', '--property=ActiveState', '--value', unit)


def target(value, single=False):
    if not isinstance(value, str) or '%' in value or len(value) > 64:
        raise ValueError('Enter a valid IP address or CIDR.')
    try:
        if single or '/' not in value:
            return str(ipaddress.ip_address(value))
        network = ipaddress.ip_network(value, strict=True)
        if network.prefixlen == 0:
            raise ValueError
        return str(network)
    except ValueError:
        raise ValueError('Enter a valid IP address or network CIDR. Temporary blocks and unblock require a single address.') from None


def control_arguments(command, operation, confirmation):
    if not CSF.is_file() or not (CONFIG / 'csf.conf').is_file():
        raise ValueError('CSF is not installed.')
    if operation not in CONTROL_COMMANDS and operation != 'lfd-restart':
        raise ValueError('Unsupported CSF control.')
    if confirmation != 'APPLY':
        raise ValueError('Confirm the CSF action.')
    if firewall_state(command, 'firewalld.service') not in {'inactive', 'failed'}:
        raise ValueError('CSF changes require Firewalld to be inactive.')
    if operation == 'lfd-restart':
        return (SYSTEMCTL, 'restart', 'lfd.service')
    executable = trusted_file(CSF.resolve(strict=True))
    agent.trusted_chain(CSF.parent)
    return (str(executable), *CONTROL_COMMANDS[operation])


def control_state(command):
    raw = command(SYSTEMCTL, 'show', '--property=Description,ActiveState,SubState,Result,InvocationID',
                  CONTROL_UNIT, codes=(0, 1))
    return dict(line.split('=', 1) for line in raw.splitlines() if '=' in line)


def control_job(request):
    job = request.get('job')
    if not isinstance(job, str) or not re.fullmatch(r'[0-9a-f]{32}', job):
        raise ValueError('Invalid CSF job identifier.')
    return 'ASDIG CSF action ' + job


def queue_control(command, request):
    description = control_job(request)
    operation = request.get('operation')
    control_arguments(command, operation, request.get('confirmation'))
    state = control_state(command)
    if state.get('Description') == description:
        return {'message': 'CSF action already submitted.'}
    if state.get('ActiveState') in {'activating', 'deactivating'} or state.get('SubState') == 'running':
        raise ValueError('A CSF action is already running.')
    if state.get('SubState') == 'exited':
        command(SYSTEMCTL, 'stop', CONTROL_UNIT)
    elif state.get('ActiveState') == 'failed':
        command(SYSTEMCTL, 'reset-failed', CONTROL_UNIT)
    command('/usr/bin/systemd-run', '--unit=' + CONTROL_UNIT, '--description=' + description,
            '--no-block', '--remain-after-exit', '--property=Type=oneshot',
            '--property=TimeoutStartSec=30', '--property=UMask=0077', '--',
            '/usr/bin/python3', '-Es', str(Path(__file__).resolve()), operation)
    return {'message': 'CSF action queued.'}


def control_status(command, request):
    description = control_job(request)
    state = control_state(command)
    if state.get('Description') != description:
        return {'running': False, 'result': None, 'log': ''}
    invocation = state.get('InvocationID', '')
    log = ''
    if re.fullmatch(r'[0-9a-f]{32}', invocation) and invocation != '0' * 32:
        log = command('/usr/bin/journalctl', '--no-pager', '-q', '-n', '100', '-o', 'cat',
                      '_SYSTEMD_INVOCATION_ID=' + invocation)[-16000:]
    active = state.get('ActiveState')
    running = active in {'activating', 'deactivating'} or state.get('SubState') == 'running'
    result = state.get('Result') if active == 'failed' or state.get('SubState') == 'exited' else None
    return {'running': running, 'result': result, 'log': log}


def run_control(operation):
    from security_center import command

    fd = os.open(SECURITY_LOCK, os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    with os.fdopen(fd, 'r+') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        args = control_arguments(command, operation, 'APPLY')
        print('Running ' + ' '.join(args), flush=True)
        subprocess.run(args, check=True, timeout=18, stdin=subprocess.DEVNULL,
                       env={**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C'})
        print('CSF action completed.', flush=True)


def config_settings(raw):
    settings = {}
    for key in ('TESTING', 'TCP_IN', 'TCP6_IN', 'TCP_OUT', 'TCP6_OUT'):
        pattern = rf'(?m)^[ \t]*{key}[ \t]*=[ \t]*"([^"\r\n]*)"[ \t]*(?:#[^\r\n]*)?\r?$'
        matches = list(re.finditer(pattern, raw))
        if len(matches) != 1:
            raise ValueError(f'Expected exactly one {key} setting in csf.conf.')
        settings[key] = matches[0]
    return settings


def read_config():
    path = trusted_file(FILES['config'])
    with path.open('r', encoding='utf-8', newline='') as stream:
        raw = stream.read(262145)
    if len(raw) > 262144:
        raise ValueError('csf.conf exceeds the configuration editor limit.')
    return path, raw, config_settings(raw)


def add_tcp_ports(value):
    if not isinstance(value, str) or not re.fullmatch(r'[0-9]{1,5}(?:[ \t]*,[ \t]*[0-9]{1,5}){0,31}', value):
        raise ValueError('Enter up to 32 TCP ports separated by commas.')
    ports = dict.fromkeys(int(item) for item in value.split(','))
    if any(not 1 <= port <= 65535 for port in ports):
        raise ValueError('TCP ports must be between 1 and 65535.')

    path, raw, settings = read_config()
    updated = raw
    port_settings = ('TCP_IN', 'TCP6_IN', 'TCP_OUT', 'TCP6_OUT')
    for key in sorted(port_settings, key=lambda key: settings[key].start(1), reverse=True):
        match = settings[key]
        existing = match[1]
        present = {item.strip() for item in existing.split(',')}
        added = [str(port) for port in ports if str(port) not in present]
        if added:
            separator = ',' if existing.strip() and not existing.rstrip().endswith(',') else ''
            replacement = existing + separator + ','.join(added)
            updated = updated[:match.start(1)] + replacement + updated[match.end(1):]
    if updated == raw:
        return {'message': 'Those TCP ports are already present in the inbound and outbound lists.'}

    backup_name = replace_config_file(path, raw.encode('utf-8'), updated.encode('utf-8'))
    return {'message': f'TCP ports saved to the inbound and outbound lists in csf.conf. Backup: {backup_name}.'}


def editor_contents(path, missing_ok=False):
    if missing_ok and not path.exists() and not path.is_symlink():
        agent.trusted_chain(path.parent)
        return None
    with trusted_file(path).open('rb') as stream:
        return stream.read(EDITOR_LIMIT + 1)


def replace_config_file(path, current, updated, check_script=False):
    fd, name = tempfile.mkstemp(prefix=f'.{path.name}.asdig-', dir=path.parent)
    temp = Path(name)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(updated)
            stream.flush()
            if current is None:
                os.fchmod(stream.fileno(), 0o700)
            else:
                original = path.stat()
                os.fchown(stream.fileno(), original.st_uid, original.st_gid)
                shutil.copystat(path, temp)
                os.utime(temp, None)
            os.fsync(stream.fileno())
        if check_script:
            result = subprocess.run(
                ['/usr/bin/bash', '--noprofile', '--norc', '-n', str(temp)],
                capture_output=True, timeout=5, env={'PATH': '/usr/bin:/bin'},
            )
            if result.returncode:
                raise ValueError('The script has a shell syntax error. Fix it before saving.')
        if current is None:
            try:
                os.link(temp, path)
            except FileExistsError as error:
                raise ValueError('The file changed on the server. Reopen it before saving.') from error
            return None
        if editor_contents(path) != current:
            raise ValueError('The file changed on the server. Reopen it before saving.')
        backup_fd, backup_name = tempfile.mkstemp(prefix=f'{path.name}.asdig-', suffix='.bak', dir=path.parent)
        with os.fdopen(backup_fd, 'wb') as backup:
            backup.write(current)
            backup.flush()
            os.fsync(backup.fileno())
        os.replace(temp, path)
        return backup_name
    finally:
        temp.unlink(missing_ok=True)


def save_editor_file(command, request):
    key = request.get('file')
    if not isinstance(key, str) or key not in FILES:
        raise ValueError('Choose a CSF configuration file.')
    if firewall_state(command, 'firewalld.service') not in {'inactive', 'failed'}:
        raise ValueError('CSF changes require Firewalld to be inactive.')
    encoded = request.get('encoded_content')
    if not isinstance(encoded, str) or len(encoded) > 349528:
        raise ValueError('The file exceeds the configuration editor limit.')
    try:
        updated = base64.b64decode(encoded, validate=True)
        text = updated.decode('utf-8')
    except (binascii.Error, UnicodeError) as error:
        raise ValueError('Enter valid UTF-8 text.') from error
    if len(updated) > EDITOR_LIMIT or '\0' in text:
        raise ValueError('The file must be UTF-8 text up to 256 KiB.')

    path = FILES[key]
    current = editor_contents(path, missing_ok=key in HOOKS)
    current_revision = MISSING_REVISION if current is None else hashlib.sha256(current).hexdigest()
    if (current is not None and len(current) > EDITOR_LIMIT) or current_revision != request.get('revision'):
        raise ValueError('The file changed on the server. Reopen it before saving.')
    revision = hashlib.sha256(updated).hexdigest()
    if current == updated:
        return {'revision': revision, 'message': 'No changes to save.'}
    if key == 'config':
        settings = config_settings(text)
        if settings['TESTING'][1] not in {'0', '1'}:
            raise ValueError('TESTING must be set to 0 or 1.')
    backup = replace_config_file(path, current, updated, check_script=key in HOOKS)
    message = f'{path.name} saved. Backup: {backup}.' if backup else f'{path.name} created.'
    return {'revision': revision, 'message': message}


def dispatch(command, request):
    operation = request.get('operation')
    installed = CSF.is_file() and (CONFIG / 'csf.conf').is_file()
    if operation == 'read':
        if not installed:
            return {'installed': False}
        firewalld = firewall_state(command, 'firewalld.service')
        return {
            'installed': True,
            'firewalld': firewalld,
            'can_change': firewalld in {'inactive', 'failed'},
            'lfd': firewall_state(command, 'lfd.service'),
            'disabled': (CONFIG / 'csf.disable').is_file(),
        }
    if not installed:
        raise ValueError('CSF is not installed.')
    if operation == 'read-port-settings':
        _, _, settings = read_config()
        return {'settings': {key: value[1] for key, value in settings.items()}}
    if operation == 'add-tcp-ports':
        return add_tcp_ports(request.get('tcp_ports'))
    if operation == 'save-file':
        return save_editor_file(command, request)
    if operation in FILES:
        data = editor_contents(FILES[operation], missing_ok=operation in HOOKS)
        if data is None:
            return {'encoded_content': '', 'revision': MISSING_REVISION, 'output': ''}
        if len(data) <= EDITOR_LIMIT and b'\0' not in data:
            try:
                data.decode('utf-8')
            except UnicodeError:
                pass
            else:
                return {
                    'encoded_content': base64.b64encode(data).decode('ascii'),
                    'revision': hashlib.sha256(data).hexdigest(),
                    'output': data[:20000].decode('utf-8', errors='replace'),
                    'truncated': len(data) > 20000,
                }
        return {'output': data[:20000].decode('utf-8', errors='replace'), 'truncated': len(data) > 20000}

    executable = trusted_file(CSF.resolve(strict=True))
    agent.trusted_chain(CSF.parent)
    if operation in READ_COMMANDS:
        return {'output': command(str(executable), *READ_COMMANDS[operation], timeout=15)[-20000:]}
    if operation == 'lfd-status':
        return {'output': firewall_state(command, 'lfd.service')}
    if operation == 'iptables-test':
        if firewall_state(command, 'firewalld.service') not in {'inactive', 'failed'}:
            raise ValueError('The iptables test requires Firewalld to be inactive.')
        test = trusted_file(Path('/usr/local/csf/bin/csftest.pl'))
        return {'output': command('/usr/bin/perl', str(test), timeout=15)[-20000:]}
    if operation not in CONTROL_COMMANDS and operation not in {'allow', 'block', 'unblock', 'lfd-restart'}:
        raise ValueError('Unsupported CSF operation.')
    if request.get('confirmation') != 'APPLY':
        raise ValueError('Type APPLY to confirm the CSF change.')
    if firewall_state(command, 'firewalld.service') not in {'inactive', 'failed'}:
        raise ValueError('CSF changes require Firewalld to be inactive.')

    if operation == 'lfd-restart':
        command(SYSTEMCTL, 'restart', 'lfd.service', timeout=18)
    elif operation in CONTROL_COMMANDS:
        command(str(executable), *CONTROL_COMMANDS[operation], timeout=18)
    else:
        permanent = request.get('permanent') is True
        address = target(request.get('ip'), single=operation == 'unblock' or operation == 'block' and not permanent)
        comment = request.get('comment', '')
        if not isinstance(comment, str) or not re.fullmatch(r'[A-Za-z0-9 ._:@()+,-]{0,120}', comment) or comment.startswith('-'):
            raise ValueError('Enter a short comment using letters, numbers, spaces, or basic punctuation.')
        if operation == 'unblock':
            failures = []
            for flag, label in [('-dr', 'permanent deny'), ('-trd', 'temporary deny')]:
                try:
                    command(str(executable), flag, address, timeout=8)
                except ValueError:
                    failures.append(label)
            if failures:
                raise ValueError('Both removals were attempted. CSF could not confirm: ' + ', '.join(failures) + '.')
        else:
            args = ['-a', address] if operation == 'allow' else ['-d', address] if permanent else ['-td', address, '3600']
            command(str(executable), *args, *([comment] if comment else []), timeout=15)
    return {'message': 'CSF command completed.'}



if __name__ == '__main__':
    try:
        run_control(sys.argv[1])
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        print(f'CSF action stopped: {error}', file=sys.stderr, flush=True)
        sys.exit(1)
