#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this installer as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
python3 -I - "$source_dir" <<'PY'
import fcntl
import os
from pathlib import Path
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
changes = {}
for name in ('web_server.py', 'queue_wakeup.py'):
    text = (source / name).read_text()
    compile(text, name, 'exec')
    target = root / name
    info = target.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise SystemExit('Untrusted installed worker: ' + str(target))
    changes[target] = text
fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    backup = Path(tempfile.mkdtemp(prefix='website-shortcuts-backup-', dir=state))
    for target in changes:
        shutil.copy2(target, backup / target.name)
    try:
        for target, text in changes.items():
            handle, temporary = tempfile.mkstemp(prefix='.asdig-shortcut-', dir=root)
            try:
                with os.fdopen(handle, 'w') as output:
                    output.write(text)
                    output.flush()
                    os.fsync(output.fileno())
                os.chmod(temporary, 0o644)
                os.replace(temporary, target)
            finally:
                if os.path.exists(temporary):
                    os.unlink(temporary)
    except BaseException:
        for target in changes:
            shutil.copy2(backup / target.name, target)
        print('Worker update rolled back. Backup: ' + str(backup), file=sys.stderr)
        raise
    print('Website shortcut workers installed. Backup: ' + str(backup))
    print('Run Check Web Server, then apply the Global /webmail default under Domain Configuration.')
PY
systemctl enable --now asdig-queue-recovery.timer
