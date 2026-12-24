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

source = Path(sys.argv[1]) / 'dns_auto.py'
root = Path('/usr/local/libexec/asdesk-agent')
state = Path('/var/lib/asdesk-agent')
target = root / 'dns_auto.py'
for directory in (root, state):
    for path in (directory, *directory.parents):
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted worker directory: ' + str(path))
for path in (target, root / 'dns_manager.py', root / 'zone_records.py'):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise SystemExit('Required worker is missing or untrusted: ' + str(path))

def dns_class(text):
    classes = [node for node in ast.parse(text).body if isinstance(node, ast.ClassDef) and node.name == 'DNS']
    if len(classes) != 1:
        raise SystemExit('Expected one DNS class. Nothing changed.')
    return classes[0]

reviewed = source.read_text()
source_lines = reviewed.splitlines(keepends=True)
methods = {node.name: ''.join(source_lines[node.lineno - 1:node.end_lineno]) for node in dns_class(reviewed).body if isinstance(node, ast.FunctionDef) and node.name in ('ensure', 'publish_inventory', 'ensure_mail_auth')}
if set(methods) != {'ensure', 'publish_inventory', 'ensure_mail_auth'}:
    raise SystemExit('Reviewed immediate inventory methods are missing.')
lock_fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(lock_fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    before = target.read_text()
    original = dns_class(before)
    lines = before.splitlines(keepends=True)
    existing = {node.name: node for node in original.body if isinstance(node, ast.FunctionDef)}
    if 'ensure' not in existing:
        raise SystemExit('Installed DNS ensure method is missing. Nothing changed.')
    edits = []
    for name, text in methods.items():
        if name in existing:
            node = existing[name]
            edits.append((node.lineno - 1, node.end_lineno, text + ('' if text.endswith('\n') else '\n')))
        else:
            edits.append((original.end_lineno, original.end_lineno, '\n' + text + '\n'))
    for start, end, text in sorted(edits, reverse=True):
        lines[start:end] = [text]
    after = ''.join(lines)
    compile(after, str(target), 'exec')
    if after == before:
        print('Immediate DNS inventory refresh is already installed.')
        raise SystemExit(0)
    backup = Path(tempfile.mkdtemp(prefix='immediate-dns-inventory-backup-', dir=state))
    os.chmod(backup, 0o700)
    shutil.copy2(target, backup / target.name)
    temporary = target.with_name('.dns-inventory-' + os.urandom(8).hex())
    try:
        descriptor = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(after)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temporary, stat.S_IMODE(target.stat().st_mode))
        os.replace(temporary, target)
    finally:
        temporary.unlink(missing_ok=True)
    print('Installed immediate DNS inventory refresh after provisioning. Backup: ' + str(backup))
    print('Existing DNS worker extensions were preserved. No accounts or DNS records were created by this installer.')
PY
