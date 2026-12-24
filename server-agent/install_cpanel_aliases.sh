#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this installer as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
python3 -I - "$source_dir" <<'PY'
import fcntl
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import stat
import sys
import tempfile

source = Path(sys.argv[1])
root = Path('/usr/local/libexec/asdesk-agent')
state = Path('/var/lib/asdesk-agent')
for directory in (root, state):
    for entry in (directory, *directory.parents):
        info = entry.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted worker directory: ' + str(entry))
info = (root / 'agent.py').lstat()
if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
    raise SystemExit('Untrusted installed agent.')
specification = importlib.util.spec_from_file_location('asdig_cpanel_alias_installer', root / 'agent.py')
agent = importlib.util.module_from_spec(specification)
sys.modules[specification.name] = agent
specification.loader.exec_module(agent)
agent.root_owned(agent.DB_CONFIG, True)
canonical = Path('/etc/nginx/conf.d/asdesk-manage-panel.conf')
agent.trusted_chain(canonical.parent)
agent.root_owned(canonical)
match = re.search(r'\bserver_name\s+(manage\.[a-z0-9.-]+);', canonical.read_text())
if not match:
    raise SystemExit('The canonical Manage hostname could not be identified.')
changes = {}
for name in ('global_service_proxy.py', 'dns_auto.py', 'dns_manager.py', 'queue_wakeup.py', 'web_server.py'):
    text = (source / name).read_text()
    compile(text, name, 'exec')
    agent.root_owned(root / name)
    changes[root / name] = (text, 0o644)
fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    path = state / 'service-proxy-automation.json'
    if path.exists() or path.is_symlink():
        agent.root_owned(path, True)
        policy = json.loads(path.read_text())
        if not isinstance(policy, dict) or policy.get('version') != 1 or not isinstance(policy.get('services'), dict):
            raise SystemExit('The automation policy needs review. No files changed.')
        actor = policy.get('requested_by')
        if type(actor) is not int or actor < 1 or agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
            raise SystemExit('The existing automation administrator is not active. No files changed.')
    else:
        actor = agent.sql('SELECT id FROM users WHERE is_admin=1 AND is_active=1 ORDER BY id LIMIT 1')
        if not re.fullmatch(r'[1-9][0-9]*', actor):
            raise SystemExit('An active administrator is required.')
        actor = int(actor)
        policy = {'version': 1, 'requested_by': actor, 'services': {}}
    email = agent.sql(f'SELECT email FROM users WHERE id={actor}')
    if not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', email):
        raise SystemExit('Set a valid administrator email before issuing certificates.')
    policy['services']['cpanel'] = {'enabled': True, 'target': 'https://' + match[1] + ':2087',
                                    'email': email, 'pending': True, 'scan_after': 0}
    changes[path] = (json.dumps(policy, sort_keys=True) + '\n', 0o600)
    backup = Path(tempfile.mkdtemp(prefix='cpanel-aliases-backup-', dir=state))
    originals = {}
    for number, destination in enumerate(changes):
        if destination.exists():
            agent.root_owned(destination)
            saved = backup / (str(number) + '-' + destination.name)
            shutil.copy2(destination, saved)
            originals[destination] = saved
        else:
            originals[destination] = None
    (backup / 'manifest.json').write_text(json.dumps({str(target): str(saved) if saved else None for target, saved in originals.items()}))
    def write(destination, text, mode):
        temporary = destination.parent / ('.cpanel-aliases-' + os.urandom(8).hex())
        try:
            agent.create_file(temporary, text, mode)
            os.replace(temporary, destination)
        finally:
            temporary.unlink(missing_ok=True)
    try:
        for destination, (text, mode) in changes.items():
            write(destination, text, mode)
    except BaseException:
        for destination, saved in originals.items():
            if saved:
                write(destination, saved.read_text(), stat.S_IMODE(saved.stat().st_mode))
            else:
                destination.unlink(missing_ok=True)
        raise
    print('cPanel aliases enabled for existing and future hosted domains. Backup: ' + str(backup))
    print('cpanel.<domain> redirects to https://manage.<domain>:2083/client/login after DNS and SSL checks.')
    print('Existing automation settings were retained. Conflicts are skipped and pending setup retries automatically.')
PY
systemctl enable --now asdig-queue-recovery.timer
systemctl start --no-block asdig-queue-recovery.service
