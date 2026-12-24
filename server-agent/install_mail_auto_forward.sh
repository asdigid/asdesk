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
import time

def wait_for_lock(lock, timeout=45):
    deadline = time.monotonic() + timeout
    announced = False
    while True:
        try:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
            return
        except BlockingIOError:
            if time.monotonic() >= deadline:
                raise SystemExit('The worker is still busy after 45 seconds. Nothing changed. Let the current operation finish, then rerun this installer.')
            if not announced:
                print('Waiting up to 45 seconds for the current server operation to finish...', flush=True)
                announced = True
            time.sleep(0.5)

root = Path('/usr/local/libexec/asdesk-agent')
state = Path('/var/lib/asdesk-agent')
source = Path(sys.argv[1]) / 'mail_auto_forward.py'
target = root / 'mail_manager.py'
helper = root / source.name
for directory in (root, state):
    for path in (directory, *directory.parents):
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted worker directory: ' + str(path))
for path in (target, helper):
    if path == helper and not path.exists() and not path.is_symlink():continue
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise SystemExit('Untrusted worker file: ' + str(path))
text = source.read_text()
compile(text, str(helper), 'exec')
lock_fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(lock_fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    wait_for_lock(lock)
    before = target.read_text()
    code = {}
    exec(compile(text, str(source), 'exec'), code)
    after = code['patch_worker'](before)
    if after == before and helper.exists() and helper.read_text() == text:
        print('Mailbox auto-forwarding is already installed.')
        raise SystemExit(0)
    compile(after, str(target), 'exec')
    changes = {helper: text, target: after}
    backup = Path(tempfile.mkdtemp(prefix='mail-auto-forward-backup-', dir=state))
    os.chmod(backup, 0o700)
    for path in changes:
        if path.exists():shutil.copy2(path, backup / path.name)
    installed = []
    try:
        for path, content in changes.items():
            temporary = path.with_name('.mail-verification-' + os.urandom(8).hex())
            try:
                fd = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
                with os.fdopen(fd, 'w') as stream:
                    stream.write(content);stream.flush();os.fsync(stream.fileno())
                os.chmod(temporary, 0o644);os.replace(temporary, path);installed.append(path)
            finally:temporary.unlink(missing_ok=True)
    except Exception:
        for path in reversed(installed):
            saved = backup / path.name
            if saved.exists():shutil.copy2(saved, path)
            else:path.unlink()
        raise
    print('Installed mailbox auto-forwarding. Backup: ' + str(backup))
PY
