#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this installer as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
python3 -I - "$source_dir" "${1:-}" <<'PY'
import ast
import fcntl
import importlib.util
import json
import re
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
repair_domain = sys.argv[2]
if repair_domain and not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}', repair_domain):
    raise SystemExit('Pass a lowercase hosted domain or no argument.')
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
methods = {node.name: ''.join(source_lines[node.lineno - 1:node.end_lineno]) for node in dns_class(reviewed).body if isinstance(node, ast.FunctionDef) and node.name in ('edit_existing', 'ensure', 'publish_inventory', 'ensure_mail_auth')}
functions = {node.name: ''.join(source_lines[node.lineno - 1:node.end_lineno]) for node in ast.parse(reviewed).body if isinstance(node, ast.FunctionDef) and node.name in ('default_zone', 'add_mail_exchange')}
if set(methods) != {'edit_existing', 'ensure', 'publish_inventory', 'ensure_mail_auth'} or set(functions) != {'default_zone', 'add_mail_exchange'}:
    raise SystemExit('Reviewed account MX changes are missing.')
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
    if 'edit_existing' not in existing:
        raise SystemExit('Installed DNS editing method is missing. Nothing changed.')
    edits = []
    for name, text in methods.items():
        if name in existing:
            node = existing[name]
            edits.append((node.lineno - 1, node.end_lineno, text + ('' if text.endswith('\n') else '\n')))
        else:
            edits.append((original.end_lineno, original.end_lineno, '\n' + text + '\n'))
    top = {node.name: node for node in ast.parse(before).body if isinstance(node, ast.FunctionDef)}
    if 'default_zone' not in top:
        raise SystemExit('Installed default zone template is missing.')
    for name, text in functions.items():
        if name in top:
            node = top[name]
            edits.append((node.lineno - 1, node.end_lineno, text + ('' if text.endswith('\n') else '\n')))
        else:
            edits.append((original.lineno - 1, original.lineno - 1, text + '\n\n'))
    for start, end, text in sorted(edits, reverse=True):
        lines[start:end] = [text]
    after = ''.join(lines)
    compile(after, str(target), 'exec')
    backup = Path(tempfile.mkdtemp(prefix='account-mx-backup-', dir=state))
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
    print('Installed account MX defaults and immediate DNS inventory refresh. Backup: ' + str(backup))
    print('Existing DNS worker extensions were preserved.')
    if repair_domain:
        def load(name, path):
            info = path.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise SystemExit('Untrusted root worker: ' + str(path))
            specification = importlib.util.spec_from_file_location(name, path)
            module = importlib.util.module_from_spec(specification)
            sys.modules[name] = module
            specification.loader.exec_module(module)
            return module
        agent = load('asdig_mx_installer_agent', root / 'agent.py')
        agent.root_owned(agent.CONFIG, True)
        agent.root_owned(agent.DB_CONFIG, True)
        config = json.loads(agent.CONFIG.read_text())
        value = '0x' + repair_domain.encode('ascii').hex()
        if agent.sql("SELECT COUNT(*) FROM hosting_accounts WHERE CAST(LOWER(primary_domain) AS BINARY)=" + value + " AND status IN ('active','ssl_pending','suspended')") != '1':
            raise SystemExit('Template installed. Requested repair domain is not an existing managed account.')
        module = load('asdig_mx_installer_dns', target)
        from types import SimpleNamespace
        module.DNS(agent).ensure(SimpleNamespace(domain=repair_domain), config, dedicated=True)
        print('Checked account DNS for ' + repair_domain + '; any existing MX policy was preserved.')
PY
