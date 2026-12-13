#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this repair as root.' >&2; exit 1; }
python3 -I - <<'PY'
import ast
import datetime
import fcntl
import os
from pathlib import Path
import stat
import tempfile

root = Path('/usr/local/libexec/asdesk-agent')
for path in (root, *root.parents):
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise SystemExit('Untrusted worker directory: ' + str(path))
for name in ('agent.py', 'client_management.py', 'client_file_scope.py'):
    info = (root / name).lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise SystemExit('Untrusted worker dependency: ' + name)
lock_path = Path('/var/lib/asdesk-agent/agent.lock')
fd = os.open(lock_path, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry after it finishes.')
    target = root / 'agent.py'
    source = target.read_text()
    marker = '# ASDIG VERIFIED SIBLING IMPORTS V1'
    if marker in source:
        print('Worker import repair is already installed.')
        raise SystemExit(0)
    block = '''
# ASDIG VERIFIED SIBLING IMPORTS V1
# Isolated Python excludes sibling modules; expose only verified root code.
def _asdig_verified_sibling_imports():
    directory = Path('/usr/local/libexec/asdesk-agent')
    for entry in (directory, *directory.parents):
        info = entry.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise RuntimeError('Untrusted worker directory: ' + str(entry))
    for entry in directory.iterdir():
        if entry.suffix == '.py' or entry.is_dir():
            info = entry.lstat()
            if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise RuntimeError('Untrusted worker import: ' + str(entry))
    if str(directory) not in sys.path:
        sys.path.insert(0, str(directory))
_asdig_verified_sibling_imports()
# END ASDIG VERIFIED SIBLING IMPORTS V1

'''
    tree = ast.parse(source)
    assignments = [node for node in tree.body if isinstance(node, ast.Assign) and any(isinstance(t, ast.Name) and t.id == 'CONFIG' for t in node.targets)]
    if len(assignments) != 1:
        raise SystemExit('Worker layout changed; no files edited.')
    for name in ('Path', 'stat', 'sys'):
        if name not in source:
            raise SystemExit('Required worker import missing: ' + name)
    lines = source.splitlines(keepends=True)
    lines.insert(assignments[0].lineno - 1, block)
    updated = ''.join(lines)
    compile(updated, str(target), 'exec')
    backup = target.with_name('agent.py.bak-import-repair-' + datetime.datetime.now().strftime('%Y%m%d-%H%M%S-%f'))
    with backup.open('x') as saved:
        saved.write(source)
    backup.chmod(0o600)
    temporary_fd, temporary_name = tempfile.mkstemp(prefix='.agent-import-', dir=root)
    try:
        with os.fdopen(temporary_fd, 'w') as output:
            output.write(updated)
            output.flush()
            os.fsync(output.fileno())
        os.chmod(temporary_name, 0o644)
        os.replace(temporary_name, target)
    finally:
        if os.path.exists(temporary_name):
            os.unlink(temporary_name)
    print('Worker imports repaired. Backup: ' + str(backup))
PY
