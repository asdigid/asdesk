#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this installer as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
python3 -I - "$source_dir" <<'PY'
import fcntl
import importlib.util
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile

source = Path(sys.argv[1])
root = Path('/usr/local/libexec/asdesk-agent')
state = Path('/var/lib/asdesk-agent')
for directory in (root, state):
    for entry in (directory, *directory.parents):
        info = entry.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted installation directory: ' + str(entry))
fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    specification = importlib.util.spec_from_file_location('sogo_root_proxy', source / 'global_service_proxy.py')
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    changes = {}
    for name in ('global_service_proxy.py', 'configure_sogo.py'):
        text = (source / name).read_text()
        compile(text, name, 'exec')
        changes[root / name] = text
    canonical = Path('/etc/nginx/conf.d/asdesk-sogo.conf')
    current = canonical.read_text()
    host = re.search(r'\bserver_name\s+([a-z0-9.-]+);', current)
    certificate = re.search(r'ssl_certificate\s+/etc/letsencrypt/live/([A-Za-z0-9_.-]+)/fullchain.pem;', current)
    if not host or not certificate or host[1] != 'mail.xkar.web.id':
        raise SystemExit('Canonical SOGo configuration is unexpected; no files changed.')
    servers = module.proxy_server(host[1], {'host': host[1], 'port': 443}, certificate[1], mail=True)
    changes[canonical] = '# ASDIG SOGo. Mail authentication remains owned by the mail foundation.\nserver {\n' + servers.split('\nserver {\n', 1)[1]
    customer = Path('/etc/nginx/conf.d/asdesk-global-service-proxy.conf')
    count = [0]
    if customer.exists():
        saved = customer.read_text()
        if not saved.startswith(module.MARKER):
            raise SystemExit('Customer proxy configuration is unexpected; no files changed.')
        changes[customer], count[0] = module.upgrade_mail_servers(saved, host[1])
    backup = Path(tempfile.mkdtemp(prefix='sogo-root-backup-', dir=state))
    originals = {}
    for destination in changes:
        if destination.exists():
            info = destination.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise SystemExit('Untrusted destination: ' + str(destination))
            saved = backup / destination.name
            shutil.copy2(destination, saved)
            originals[destination] = saved
        else:
            originals[destination] = None
    def write(destination, text):
        handle, temporary = tempfile.mkstemp(prefix='.asdig-sogo-', dir=destination.parent)
        try:
            with os.fdopen(handle, 'w') as output:
                output.write(text)
                output.flush()
                os.fsync(output.fileno())
            os.chmod(temporary, 0o644)
            os.replace(temporary, destination)
        finally:
            if os.path.exists(temporary):
                os.unlink(temporary)
    try:
        for destination, text in changes.items():
            write(destination, text)
        subprocess.run(['/usr/sbin/nginx', '-t'], check=True)
        subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], check=True)
    except BaseException:
        for destination, saved in originals.items():
            if saved is None:
                destination.unlink(missing_ok=True)
            else:
                shutil.copy2(saved, destination)
        subprocess.run(['/usr/sbin/nginx', '-t'], check=False)
        subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], check=False)
        print('Deployment rolled back. Backup: ' + str(backup), file=sys.stderr)
        raise
    print('Root URLs installed for canonical Mail and ' + str(count[0]) + ' customer Mail hostname(s).')
    print('Legacy /SOGo/ routes remain available. Backup: ' + str(backup))
PY
