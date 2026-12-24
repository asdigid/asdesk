#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this installer as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
python3 -I - "$source_dir" <<'PY'
import ast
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
source = Path(sys.argv[1]) / 'mail_auth_verification.py'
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
    classes = [node for node in ast.parse(before).body if isinstance(node, ast.ClassDef) and node.name == 'Manager']
    methods = [node for node in classes[0].body if isinstance(node, ast.FunctionDef) and node.name == 'dns'] if len(classes) == 1 else []
    if len(methods) != 1:raise SystemExit('Installed mail DNS method requires review. Nothing changed.')
    node = methods[0]
    indentation = ' ' * node.col_offset
    replacement = indentation + 'def dns(self,name,meta):\n' + indentation + " module=load('asdig_mail_auth_verification',ROOT/'mail_auth_verification.py')\n" + indentation + ' module.verify(self,name,meta)\n'
    lines = before.splitlines(keepends=True)
    after = ''.join(lines[:node.lineno - 1]) + replacement + ''.join(lines[node.end_lineno:])
    marker = "load('asdig_mail_auth_verification',ROOT/'mail_auth_verification.py').refresh_signing_state(self)"
    if marker not in after:
        needle = 'self.routing_config(self.root)'
        if after.count(needle) != 1:
            raise SystemExit('Installed signing snapshot requires review. Nothing changed.')
        after = after.replace(needle, needle + ';' + marker, 1)
    compile(after, str(target), 'exec')
    changes = {helper: text, target: after}
    backup = Path(tempfile.mkdtemp(prefix='mail-auth-verification-backup-', dir=state))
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
    print('Installed panel DNS and actual signing-key verification. Backup: ' + str(backup))
    print('In Email > SPF, DKIM or DMARC, choose Verify DNS and signing key for a managed domain.')
    print('No test email was sent, DNS records changed, or signing keys replaced.')
PY
