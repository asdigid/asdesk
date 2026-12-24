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
import subprocess
import sys
import tempfile

source = Path(sys.argv[1]) / 'agent.py'
target = Path('/usr/local/libexec/asdesk-agent/agent.py')
state = Path('/var/lib/asdesk-agent')
credentials = Path('/root/asdesk/database.cnf')
for directory in (target.parent, state, credentials.parent):
    for path in (directory, *directory.parents):
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted root directory: ' + str(path))
for path in (target, credentials):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & (0o077 if path == credentials else 0o022):
        raise SystemExit('Untrusted root file: ' + str(path))

def function(text):
    functions = [node for node in ast.parse(text).body if isinstance(node, ast.FunctionDef) and node.name == 'sql_text']
    if len(functions) != 1:
        raise SystemExit('Expected one shared SQL text helper. Nothing changed.')
    return functions[0]

reviewed = source.read_text()
replacement = ast.get_source_segment(reviewed, function(reviewed))
namespace = {}
exec(compile(replacement, '<reviewed-sql-text-helper>', 'exec'), namespace)
quote = namespace['sql_text']
# A temporary table exercises actual column coercibility in this MariaDB connection.
# It disappears when this client exits; no application tables are changed.
statements = ["CREATE TEMPORARY TABLE asdig_collation_probe (u VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, g VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)"]
for value in ('kerja.site', 'école.example', '', "quote'\\value"):
    literal = quote(value)
    statements += ['DELETE FROM asdig_collation_probe', 'INSERT INTO asdig_collation_probe VALUES (' + literal + ',' + literal + ')',
                   'SELECT COUNT(*) FROM asdig_collation_probe WHERE u=' + literal + ' AND g=' + literal,
                   'SELECT COUNT(*) FROM asdig_collation_probe WHERE u LIKE ' + literal + ' AND g LIKE ' + literal if value != "quote'\\value" else 'SELECT COUNT(*) FROM asdig_collation_probe']
# Existing callers may explicitly apply the same collation around the helper.
statements.append('SELECT COUNT(*) FROM asdig_collation_probe WHERE u=' + quote("quote'\\value") + ' COLLATE utf8mb4_unicode_ci')
query = ';\n'.join(statements) + ';\n'
lock_fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(lock_fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    result = subprocess.run(['/usr/bin/mariadb', '--defaults-extra-file=' + str(credentials), '--batch', '--raw', '--skip-column-names', 'asdesk_panel'], input=query, capture_output=True, text=True, timeout=30)
    if result.returncode or result.stdout.splitlines() != ['1'] * 9:
        raise SystemExit('MariaDB collation compatibility check failed. Nothing changed.\n' + result.stderr[-1500:])
    before = target.read_text()
    node = function(before)
    lines = before.splitlines(keepends=True)
    after = ''.join(lines[:node.lineno - 1]) + replacement + '\n' + ''.join(lines[node.end_lineno:])
    compile(after, str(target), 'exec')
    if after == before:
        print('Shared SQL collation fix is already installed. All nine MariaDB checks passed.')
        raise SystemExit(0)
    backup = Path(tempfile.mkdtemp(prefix='sql-collation-backup-', dir=state))
    os.chmod(backup, 0o700)
    shutil.copy2(target, backup / target.name)
    temporary = target.with_name('.agent-collation-' + os.urandom(8).hex())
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
    print('Shared SQL collation fix installed. All nine MariaDB checks passed.')
    print('Backup: ' + str(backup))
    print('Only sql_text was updated; existing worker extensions and SQL transport were preserved. No operations were retried.')
PY
