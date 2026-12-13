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
    for path in (directory, *directory.parents):
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted worker directory: ' + str(path))
for name in ('agent.py', 'management.py', 'account_backups.py', 'backup_storage.py', 'sql_manager.py', 'sql_rules.py', 'mail_manager.py', 'mail_rules.py', 'mail_delegates.py', 'domains.py'):
    path = root / name
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise SystemExit('Required worker is missing or untrusted: ' + str(path))
changes = {}
for name in ('management.py', 'account_deletion.py'):
    text = (source / name).read_text()
    compile(text, name, 'exec')
    target = root / name
    if target.exists() or target.is_symlink():
        info = target.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted target: ' + str(target))
    changes[target] = text
fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    backup = Path(tempfile.mkdtemp(prefix='account-deletion-backup-', dir=state))
    os.chmod(backup, 0o700)
    for path in changes:
        if path.exists():
            shutil.copy2(path, backup / path.name)
    installed = []
    try:
        for path, text in changes.items():
            temporary = path.with_name('.' + path.name + '-' + os.urandom(8).hex())
            try:
                descriptor = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
                with os.fdopen(descriptor, 'w') as stream:
                    stream.write(text)
                    stream.flush()
                    os.fsync(stream.fileno())
                os.chmod(temporary, 0o644)
                os.replace(temporary, path)
                installed.append(path)
            finally:
                temporary.unlink(missing_ok=True)
    except Exception:
        for path in reversed(installed):
            saved = backup / path.name
            if saved.exists():
                shutil.copy2(saved, path)
            else:
                path.unlink()
        raise
    print('Installed backed-up account-owned resource deletion. Configuration backup: ' + str(backup))
    print('No account was deleted or requeued. Reopen Delete Account, review the new scope, and confirm again.')
PY
