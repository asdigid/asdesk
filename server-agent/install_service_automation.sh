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
import time

source = Path(sys.argv[1])
root = Path('/usr/local/libexec/asdesk-agent')
state = Path('/var/lib/asdesk-agent')
for directory in (root, state):
    for entry in (directory, *directory.parents):
        info = entry.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit('Untrusted installation directory: ' + str(entry))
info = (root / 'agent.py').lstat()
if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
    raise SystemExit('Untrusted installed agent.')
def load(name, path):
    specification = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(specification)
    sys.modules[name] = module
    specification.loader.exec_module(module)
    return module
agent = load('asdig_automation_installer_agent', root / 'agent.py')
agent.root_owned(agent.DB_CONFIG, True)
web = load('asdig_automation_installer_web', source / 'web_server.py')
agent.run(['/usr/sbin/nginx', '-t'])
actor = agent.sql('SELECT id FROM users WHERE is_admin=1 AND is_active=1 ORDER BY id LIMIT 1')
if not re.fullmatch(r'[1-9][0-9]*', actor):
    raise SystemExit('An active administrator is required.')
email = agent.sql('SELECT email FROM users WHERE id=' + actor)
if not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', email):
    raise SystemExit('Set a valid administrator email before enabling certificates.')
services = {}
for name, filename, port in (('manage', 'asdesk-manage-panel.conf', 2087), ('mail', 'asdesk-sogo.conf', 443), ('webmail', 'asdesk-webmail-lite.conf', 443)):
    path = Path('/etc/nginx/conf.d') / filename
    agent.trusted_chain(path.parent)
    agent.root_owned(path)
    match = re.search(r'\bserver_name\s+([a-z0-9.-]+);', path.read_text())
    if not match:
        raise SystemExit('Could not identify canonical ' + name + ' hostname. No files changed.')
    services[name] = {'enabled': True, 'target': 'https://' + match[1] + ':' + str(port), 'email': email,
                      'pending': True, 'scan_after': 0}
changes = {}
for name in ('global_service_proxy.py', 'web_server.py', 'queue_wakeup.py', 'dns_auto.py', 'dns_manager.py'):
    destination = root / name
    agent.root_owned(destination)
    text = (source / name).read_text()
    compile(text, name, 'exec')
    changes[destination] = (text, 0o644)
policy_path = state / 'service-proxy-automation.json'
if policy_path.exists() or policy_path.is_symlink():
    agent.root_owned(policy_path, True)
fd = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as lock:
    info = os.fstat(lock.fileno())
    if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise SystemExit('Untrusted worker lock.')
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit('A server operation is running. Retry when it finishes.')
    policy = {'version': 1, 'requested_by': int(actor), 'services': {}}
    if policy_path.exists() or policy_path.is_symlink():
        agent.root_owned(policy_path, True)
        policy = json.loads(policy_path.read_text())
        if not isinstance(policy, dict) or policy.get('version') != 1 or not isinstance(policy.get('services'), dict):
            raise SystemExit('The existing automation policy needs review. No files changed.')
    policy['requested_by'] = int(actor)
    policy['services'].update(services)
    changes[policy_path] = (json.dumps(policy, sort_keys=True) + '\n', 0o600)
    migrated = []
    for row in web.webmail_candidates(agent):
        site = agent.account_site_file(row['id'], row['username']) if row['kind'] == 'account' else agent.domain_site_file(row['id'])
        if not site.exists():
            continue
        try:
            text = web.read_redirect_file(agent, site)
            saved, _, _ = web.inspect_redirects(agent, text)
        except ValueError as error:
            print('Website settings preserved for ' + row['name'] + ': ' + str(error), flush=True)
            continue
        if saved and web.LEGACY_WEBMAIL_SNIPPET in saved:
            match = re.search(r'^    include ([^;\n]+\.redirects);$', text, re.M)
            if not match:
                raise SystemExit('Missing managed redirect include for ' + row['name'])
            path = Path(match[1])
            agent.root_owned(path)
            changes[path] = (saved.replace(web.LEGACY_WEBMAIL_SNIPPET, web.WEBMAIL_SNIPPET, 1), stat.S_IMODE(path.stat().st_mode))
            migrated.append(row['name'])
    backup = Path(tempfile.mkdtemp(prefix='service-automation-backup-', dir=state))
    originals = {}
    for number, path in enumerate(changes):
        if path.exists():
            agent.root_owned(path)
            saved = backup / (str(number) + '-' + path.name)
            shutil.copy2(path, saved)
            originals[path] = saved
        else:
            originals[path] = None
    (backup / 'manifest.json').write_text(json.dumps({str(path): str(saved) if saved else None for path, saved in originals.items()}))
    def write(path, text, mode):
        temporary = path.parent / ('.asdig-automation-' + os.urandom(8).hex())
        try:
            agent.create_file(temporary, text, mode)
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)
    print('Configuration backup: ' + str(backup), flush=True)
    try:
        for path, (text, mode) in changes.items():
            write(path, text, mode)
        agent.run(['/usr/sbin/nginx', '-t'])
        agent.run(['/usr/bin/systemctl', 'reload', 'nginx.service'])
        for hostname in migrated:
            deadline = time.monotonic() + 25
            while True:
                try:
                    output = agent.run(['/usr/bin/curl', '--silent', '--show-error', '--fail', '--noproxy', '*', '--max-time', '10',
                                        '--resolve', hostname + ':443:127.0.0.1', '--location', '--max-redirs', '6',
                                        '-o', '/dev/null', '-w', '%{http_code}\n%{url_effective}', 'https://' + hostname + '/mail/'], 15)
                    lines = output.strip().splitlines()
                    if len(lines) == 2 and lines[0] == '200' and lines[1].startswith('https://' + hostname + '/mail/'):
                        break
                except Exception:
                    pass
                if time.monotonic() >= deadline:
                    raise RuntimeError('Website /mail verification failed for ' + hostname)
                time.sleep(0.5)
    except BaseException:
        for path, saved in originals.items():
            if saved:
                write(path, saved.read_text(), stat.S_IMODE(saved.stat().st_mode))
            else:
                path.unlink(missing_ok=True)
        agent.run(['/usr/sbin/nginx', '-t'])
        agent.run(['/usr/bin/systemctl', 'reload', 'nginx.service'])
        print('Changes rolled back. Backup: ' + str(backup), flush=True)
        raise
    print('Automatic Manage, Mail and Webmail proxy/SSL setup enabled. New inventory and pending DNS/certificates retry automatically.', flush=True)
    print('Migrated /mail URLs on ' + str(len(migrated)) + ' websites. Old /SOGo links remain compatible.', flush=True)
PY
systemctl enable --now asdig-queue-recovery.timer
systemctl start --no-block asdig-queue-recovery.service
