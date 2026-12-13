#!/usr/bin/python3
"""Rename the installed Manage vhost and align its request limit with File Manager."""
import fcntl
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tempfile

DIRECTORY = Path('/etc/nginx/conf.d')
OLD = DIRECTORY / 'asdig-manage-panel.conf'
NEW = DIRECTORY / 'asdesk-manage-panel.conf'
SERVICE_SSL = Path('/usr/local/libexec/asdesk-agent/service_ssl.py')
STATE = Path('/var/lib/asdesk-agent')


def panel_config(source):
    servers = list(re.finditer(r'^server[ \t]*\{', source, re.MULTILINE))
    listeners = list(re.finditer(r'^([ \t]*)listen[ \t]+2087[ \t]+ssl;[ \t]*$', source, re.MULTILINE))
    if len(listeners) != 1:
        raise ValueError('Could not identify the single Manage HTTPS server.')
    listener = listeners[0]
    start = max(match.start() for match in servers if match.start() < listener.start())
    end = next((match.start() for match in servers if match.start() > listener.start()), len(source))
    block = source[start:end]
    if not re.search(r'^\s*server_name\s+manage\.[a-z0-9.-]+;', block, re.MULTILINE):
        raise ValueError('Could not identify the canonical Manage hostname.')
    indent = listener[1]
    # The main vhost directives precede the first explicit location in the installed template.
    first_location = re.search(r'^' + re.escape(indent) + r'location\s', block, re.MULTILINE)
    header_end = start + first_location.start() if first_location else end
    header = source[start:header_end]
    limit = re.compile(r'^' + re.escape(indent) + r'client_max_body_size\s+[^;\n]+;', re.MULTILINE)
    matches = list(limit.finditer(header))
    if len(matches) > 1:
        raise ValueError('The Manage server has multiple upload limits before its locations.')
    if matches:
        return source[:start] + limit.sub(indent + 'client_max_body_size 6m;', header, count=1) + source[header_end:]
    return source[:listener.end()] + '\n' + indent + 'client_max_body_size 6m;' + source[listener.end():]


def trusted(path, kind):
    for entry in (path, *path.parents):
        info = entry.lstat()
        expected = kind if entry == path else stat.S_ISDIR
        if not expected(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError(f'Untrusted installation path: {entry}')


def publish(path, content, original):
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.asdesk-panel-', delete=False) as stream:
        temp = Path(stream.name)
        try:
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
            os.fchown(stream.fileno(), original.st_uid, original.st_gid)
            os.fchmod(stream.fileno(), stat.S_IMODE(original.st_mode))
            os.replace(temp, path)
            subprocess.run(['/usr/sbin/restorecon', str(path)], check=True)
        finally:
            temp.unlink(missing_ok=True)


def main():
    if os.geteuid() != 0:
        raise SystemExit('Run this installer as root.')
    for directory in (DIRECTORY, STATE):
        trusted(directory, stat.S_ISDIR)
    lock_fd = os.open(STATE / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lock_fd, 'w') as lock:
        trusted(STATE / 'agent.lock', stat.S_ISREG)
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        installed = [path for path in (OLD, NEW) if path.exists() or path.is_symlink()]
        if len(installed) != 1:
            raise ValueError('Expected exactly one installed Manage configuration.')
        current, = installed
        trusted(current, stat.S_ISREG)
        trusted(SERVICE_SSL, stat.S_ISREG)
        old_config, old_ssl = current.read_bytes(), SERVICE_SSL.read_bytes()
        new_config = panel_config(old_config.decode()).encode()
        if old_ssl.count(str(OLD).encode()) == 1 and str(NEW).encode() not in old_ssl:
            new_ssl = old_ssl.replace(str(OLD).encode(), str(NEW).encode(), 1)
        elif old_ssl.count(str(NEW).encode()) == 1 and str(OLD).encode() not in old_ssl:
            new_ssl = old_ssl
        else:
            raise ValueError('The installed certificate worker configuration requires review.')
        compile(new_ssl, str(SERVICE_SSL), 'exec')
        subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
        if current == NEW and new_config == old_config and new_ssl == old_ssl:
            print('ASDesk Manage configuration and upload limit are already installed.')
            return
        backup = Path(tempfile.mkdtemp(prefix='asdesk-manage-panel-', dir=STATE))
        for path in (current, SERVICE_SSL):
            shutil.copy2(path, backup / path.name)
        config_metadata, ssl_metadata = current.stat(), SERVICE_SSL.stat()
        reload_attempted = False
        try:
            if current == OLD:
                os.rename(OLD, NEW)
            publish(NEW, new_config, config_metadata)
            if old_ssl != new_ssl:
                publish(SERVICE_SSL, new_ssl, ssl_metadata)
            subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
            reload_attempted = True
            subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], check=True)
        except BaseException:
            if current == OLD and NEW.exists():
                os.rename(NEW, OLD)
            publish(current, old_config, config_metadata)
            if old_ssl != new_ssl:
                publish(SERVICE_SSL, old_ssl, ssl_metadata)
            if reload_attempted:
                subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], check=True)
            raise
        print(f'Installed {NEW} with a 6 MiB request limit. Backup saved in {backup}.')


if __name__ == '__main__':
    main()
