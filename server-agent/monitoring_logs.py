"""Bounded read-only monitoring snapshots from fixed sources."""
import os
from pathlib import Path
import re
import stat
import subprocess

LIMIT = 16 * 1024
JOURNALS = {
    'mail-services': ('-u', 'postfix.service', '-u', 'dovecot.service', '-u', 'rspamd.service', '-u', 'sogod.service'),
    'system': (),
    'kernel': ('-k',),
    'ssh': ('-u', 'sshd.service'),
    'nginx': ('-u', 'nginx.service'),
    'panel-workers': ('-u', 'asdig-queue@*.service', '-u', 'asdig-server-settings.service',
                      '-u', 'asdig-provision@*.service', '-u', 'asdig-queue-recovery.service',
                      '-u', 'asdesk-provision@*.service', '-u', 'asdesk-queue-recovery.service',
                      '-u', 'asdesk-queue@*.service', '-u', 'asdesk-server-settings.service'),
    'panel-php': ('-u', 'php84-php-fpm.service'),
    'rotation-journal': ('-u', 'logrotate.service'),
}
FILES = {
    'mail-file': Path('/var/log/maillog'),
}
ROTATION_POLICY = Path('/etc/logrotate.d/asdesk-site-logs')

# This reader runs with the panel account's permissions because Laravel owns its log directory.
PANEL_READER = """
import os, stat, sys
path = '/opt/asdig/desk/storage/logs/laravel.log'
try:
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
except FileNotFoundError:
    sys.exit(0)
with os.fdopen(fd, 'rb') as stream:
    info = os.fstat(stream.fileno())
    if not stat.S_ISREG(info.st_mode):
        sys.exit(1)
    stream.seek(max(0, info.st_size - 16385))
    sys.stdout.buffer.write(stream.read(16385))
"""


def bounded_output(args):
    try:
        result = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                timeout=10, check=True,
                                env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8',
                                     'SYSTEMD_COLORS': '0'})
    except (OSError, subprocess.SubprocessError) as error:
        raise ValueError('The selected log source could not be read.') from error
    data = result.stdout
    truncated = len(data) > LIMIT
    if truncated:
        data = data[-LIMIT:]
        if b'\n' in data:
            data = data.partition(b'\n')[2]
    return {'text': data.decode('utf-8', errors='replace'), 'truncated': truncated}


def read_rotation_policy(agent):
    agent.trusted_chain(ROTATION_POLICY.parent)
    try:
        descriptor = os.open(ROTATION_POLICY, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError as error:
        raise ValueError('The website log rotation policy is not installed.') from error
    except OSError as error:
        raise ValueError('The website log rotation policy could not be opened safely.') from error

    with os.fdopen(descriptor, 'rb') as stream:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_nlink != 1 or info.st_mode & 0o022:
            raise ValueError('The website log rotation policy must be a root-owned regular file with no group or other write permissions.')
        data = stream.read(LIMIT + 1)

    return {'text': data[:LIMIT].decode('utf-8', errors='replace'), 'truncated': len(data) > LIMIT}


def snapshot(worker, payload):
    source = payload.get('source') if isinstance(payload, dict) and set(payload) == {'source'} else None
    if not isinstance(source, str):
        raise ValueError('Invalid monitoring log source.')
    if source in JOURNALS:
        result = bounded_output(['/usr/bin/journalctl', '-b', '--no-pager', '--quiet',
                                 '-n', '100', '-o', 'short-iso', *JOURNALS[source]])
    elif source == 'rotation-policy':
        result = read_rotation_policy(worker.a)
    elif source in FILES:
        path = FILES[source]
        if not path.exists():
            raise ValueError('The selected log file is not present on this server.')
        result = worker.web_server().read_log_snapshot(worker.a, path)
    elif source == 'panel-application':
        result = bounded_output(['/usr/sbin/runuser', '-u', 'asdesk', '--',
                                 '/usr/bin/python3', '-I', '-c', PANEL_READER])
    else:
        raise ValueError('Invalid monitoring log source.')

    # Strip terminal control characters from the downloadable snapshot as well as the preview.
    result['text'] = re.sub(r'[\x00-\x08\x0b-\x1f\x7f-\x9f]', '', result['text'])
    return result
