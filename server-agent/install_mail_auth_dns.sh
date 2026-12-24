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
for path in (target, root / 'dns_manager.py', root / 'zone_records.py', root / 'mail_manager.py', root / 'mail_rules.py'):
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
    wait_for_lock(lock)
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
    mail_target = root / 'mail_manager.py'
    mail_before = mail_target.read_text()
    marker = "load('asdig_automatic_mail_dns',ROOT/'automatic_mail_dns.py').reconcile(self)"
    if marker in mail_before:
        mail_after = mail_before
    else:
        needle = '  self.reconcile();self._rows_cache='
        if mail_before.count(needle) != 1:
            raise SystemExit('Installed mail snapshot requires review. Nothing changed.')
        hook = "  self.reconcile()\n  try:\n   " + marker + "\n  except Exception as error:print('Automatic mail DNS maintenance deferred: '+str(error),flush=True)\n  self._rows_cache="
        mail_after = mail_before.replace(needle, hook, 1)
    auth_target = root / 'automatic_mail_dns.py'
    if auth_target.exists() or auth_target.is_symlink():
        info = auth_target.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted mail DNS helper.')
    changes = {target: after, mail_target: mail_after, auth_target: (source.parent / 'automatic_mail_dns.py').read_text()}
    for path, text in changes.items():
        compile(text, str(path), 'exec')
    backup = Path(tempfile.mkdtemp(prefix='mail-auth-dns-backup-', dir=state))
    os.chmod(backup, 0o700)
    for path in changes:
        if path.exists():shutil.copy2(path, backup / path.name)
    installed = []
    try:
        for path, text in changes.items():
            temporary = path.with_name('.mail-auth-' + os.urandom(8).hex())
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
            if saved.exists():shutil.copy2(saved, path)
            else:path.unlink()
        raise
    print('Installed automatic SPF, actual-key DKIM and DMARC provisioning with maintenance retries. Backup: ' + str(backup))
    print('Existing worker extensions, MX policies and authentication records are preserved.')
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
