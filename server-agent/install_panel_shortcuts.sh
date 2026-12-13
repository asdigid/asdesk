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
spec = importlib.util.spec_from_file_location('asdig_shortcut_installer_agent', root / 'agent.py')
agent = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = agent
spec.loader.exec_module(agent)
agent.root_owned(agent.DB_CONFIG, True)
actor = agent.sql('SELECT id FROM users WHERE is_admin=1 AND is_active=1 ORDER BY id LIMIT 1')
if not re.fullmatch(r'[1-9][0-9]*', actor):
    raise SystemExit('An active administrator is required to own the queued shortcut operations.')
changes = {}
for name in ('web_server.py', 'queue_wakeup.py', 'global_service_proxy.py', 'dns_auto.py', 'dns_manager.py'):
    text = (source / name).read_text()
    compile(text, name, 'exec')
    agent.root_owned(root / name)
    changes[root / name] = (text, 0o644)
canonical = Path('/etc/nginx/conf.d/asdesk-manage-panel.conf')
agent.root_owned(canonical)
match = re.search(r'\bserver_name\s+(manage\.[a-z0-9.-]+);', canonical.read_text())
if not match:
    raise SystemExit('Could not identify the canonical Manage hostname. No files changed.')
for name in ('cpanel', 'panel', 'cwp', 'whm'):
    path = state / ('website-' + name + '-policy.json')
    if path.exists() or path.is_symlink():
        agent.root_owned(path, True)
    policy = {'version': 1, 'enabled': True, 'requested_by': int(actor), 'needs_reconcile': True}
    if name == 'whm':
        policy.update(alias_enabled=True, manage_target='https://' + match[1] + ':2087')
    changes[path] = (json.dumps(policy, sort_keys=True) + '\n', 0o600)
fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    backup = Path(tempfile.mkdtemp(prefix='panel-shortcuts-backup-', dir=state))
    originals = {}
    for path in changes:
        if path.exists():
            agent.root_owned(path)
            shutil.copy2(path, backup / path.name)
            originals[path] = backup / path.name
        else:
            originals[path] = None
    try:
        for path, (text, mode) in changes.items():
            temporary = path.parent / ('.panel-shortcuts-' + os.urandom(8).hex())
            try:
                agent.create_file(temporary, text, mode)
                os.replace(temporary, path)
            finally:
                temporary.unlink(missing_ok=True)
    except BaseException:
        for path, saved in originals.items():
            if saved:
                shutil.copy2(saved, path)
            else:
                path.unlink(missing_ok=True)
        raise
    print('Enabled global /cpanel, /panel, /cwp and /whm defaults. Backup: ' + str(backup))
    print('Existing and future hosted websites will be checked automatically; conflicting paths and unready Manage targets are skipped.')
    print('WHM aliases are checked after path shortcuts; only managed, conflict-free DNS is changed and HTTPS certificates must be issued before aliases are enabled.')
    print('Website changes use the existing operation backups and NGINX validation/rollback. Review results under Operation History.')
PY
systemctl enable --now asdig-queue-recovery.timer
systemctl start --no-block asdig-queue-recovery.service
