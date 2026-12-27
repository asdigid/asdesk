"""Install the canonical Manage HTTPS entry without changing customer proxies."""
import fcntl
import ipaddress
import importlib.util
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tempfile
import time

HOST = 'manage.xkar.web.id'
TARGET = Path('/etc/nginx/conf.d/asdesk-manage-landing.conf')
PORT_MAP = Path('/etc/nginx/conf.d/asdesk-panel-ports-map.conf')
MARKER = '# ASDIG login landing v1\n'
ALLOW = '    ~^2083:/asdig-login-landing[.]js([?]|$) 0;\n'
EMAIL_ALLOW = '    ~^2083:/client/email/(?:account|protection|activities|follow-ups)/?(?:[?]|$) 0;\n'


def server_blocks(text):
    """Find server blocks while ignoring quoted strings and comments."""
    tokens = list(re.finditer(r'#[^\n]*|"(?:\\.|[^"\\])*"|\'(?:\\.|[^\'\\])*\'|[{};]|[^\s{};#]+', text))
    stack = []
    previous = ''
    for token in tokens:
        value = token.group()
        if value.startswith('#'):
            continue
        if value == '{':
            stack.append((previous, token.start()))
        elif value == '}':
            if not stack:
                raise ValueError('Unbalanced NGINX configuration.')
            name, start = stack.pop()
            if name == 'server':
                yield text[start + 1:token.start()]
        previous = value


def http_landing(text):
    """Change only the canonical HTTP redirect; keep ACME locations intact."""
    for block in list(server_blocks(text)):
        names = re.findall(r'\bserver_name\s+([^;]+);', block)
        if not any(HOST in value.split() for value in names):
            continue
        if not re.search(r'\blisten\s+(?:[^;\s]*:)?80(?:\s|;)', block):
            continue
        revised = re.sub(r'(return\s+30[1278]\s+https://(?:' + re.escape(HOST) + r'|\$host|\$server_name)):2087(?=[/$;])', r'\1', block)
        if revised != block:
            text = text.replace(block, revised, 1)
    return text


def https_bindings(loaded):
    """Join existing address-specific HTTPS listeners as well as wildcard IPv4."""
    addresses = set()
    for value in re.findall(r'(?m)^\s*listen\s+(\d+\.\d+\.\d+\.\d+):443(?:\s|;)', loaded):
        address = str(ipaddress.IPv4Address(value))
        if address != '0.0.0.0':
            addresses.add(address)
    return sorted(addresses)


def config(bindings=()):
    proxy = f'''        proxy_pass https://127.0.0.1:2083;
        proxy_set_header Host {HOST};
        proxy_ssl_server_name on;
        proxy_ssl_name {HOST};
        proxy_ssl_verify on;
        proxy_ssl_verify_depth 3;
        proxy_ssl_trusted_certificate /etc/pki/tls/certs/ca-bundle.crt;
        proxy_redirect off;
'''
    login_proxy = proxy.replace('https://127.0.0.1:2083;', 'https://127.0.0.1:2083/login;')
    listeners = '\n'.join('    listen ' + address + ':443 ssl;' for address in bindings)
    return MARKER + f'''server {{
    listen 443 ssl;
{listeners}
    server_name {HOST};
    error_log /var/log/nginx/asdig-login-landing.error.log warn;
    ssl_certificate /etc/letsencrypt/live/asdig-manage-panel/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/asdig-manage-panel/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    location = / {{
{login_proxy}    }}
    location = /login {{
{login_proxy}    }}
    location = /asdesk-login-landing.js {{
{proxy}    }}
    location ^~ /build/ {{
{proxy}    }}
    location = /admin {{ return 302 https://{HOST}:2087$request_uri; }}
    location ^~ /admin/ {{ return 302 https://{HOST}:2087$request_uri; }}
    location / {{ return 302 https://{HOST}:2083$request_uri; }}
}}
'''


def trusted_directory(path):
    for entry in (path, *path.parents):
        info = entry.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise RuntimeError('Untrusted directory: ' + str(entry))


def read_config(path):
    trusted_directory(path.parent)
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise RuntimeError('Untrusted configuration: ' + str(path))
    return path.read_text()


def atomic_write(path, data, mode=0o644):
    descriptor, temporary = tempfile.mkstemp(prefix='.asdig-login-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'wb') as output:
            output.write(data)
            output.flush()
            os.fsync(output.fileno())
        os.chmod(temporary, mode)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def run(*args):
    return subprocess.run(args, check=True, capture_output=True, text=True, timeout=45).stdout


def verify(port, path, content=None, host=HOST):
    body = run('/usr/bin/curl', '--noproxy', '*', '--resolve', f'{host}:{port}:127.0.0.1', '--resolve', f'{host}:2083:127.0.0.1',
               '--fail', '--silent', '--show-error', '--location', '--max-redirs', '3', '--max-time', '20', f'https://{host}:{port}{path}')
    if content and content not in body:
        raise RuntimeError(f'Unexpected response at port {port}{path}')


def verify_ready(checks, timeout=20):
    """Reload signals are asynchronous; require verified TLS and expected content."""
    deadline = time.monotonic() + timeout
    while True:
        try:
            for check in checks:
                port, path = check[:2]
                verify(*check)
            return
        except (subprocess.CalledProcessError, RuntimeError) as error:
            if time.monotonic() >= deadline:
                detail = (error.stderr or error.stdout or str(error)) if isinstance(error, subprocess.CalledProcessError) else str(error)
                raise RuntimeError('HTTPS verification failed at port ' + str(port) + path + ': ' + detail.strip()) from error
            time.sleep(0.5)


def main():
    if os.geteuid() != 0:
        raise SystemExit('Run this installer as root.')
    state = Path('/var/lib/asdesk-agent')
    trusted_directory(state)
    trusted_directory(TARGET.parent)
    descriptor = os.open(state / 'agent.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(descriptor, 'w') as lock:
        info = os.fstat(lock.fileno())
        if info.st_uid != 0 or not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
            raise RuntimeError('Untrusted worker lock.')
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        loaded = run('/usr/sbin/nginx', '-T')
        pending_changes = {}
        for filename in re.findall(r'^# configuration file (.+):$', loaded, re.M):
            path = Path(filename)
            text = read_config(path)
            revised = http_landing(text)
            if revised != text:
                pending_changes[path] = revised
            for block in server_blocks(text):
                names = re.findall(r'\bserver_name\s+([^;]+);', block)
                canonical = any(HOST in namestring.split() for namestring in names)
                if canonical and re.search(r'\blisten\s+(?:[^;\s]*:)?443(?:\s|;)', block) and path != TARGET:
                    raise RuntimeError('An existing HTTPS vhost already owns Manage: ' + filename + '. No files changed; review that vhost before installation.')
        source = Path(__file__).resolve().parent
        specification = importlib.util.spec_from_file_location('asdig_manage_proxy', source / 'global_service_proxy.py')
        proxy_module = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(proxy_module)
        worker = Path('/usr/local/libexec/asdesk-agent/global_service_proxy.py')
        read_config(worker)
        worker_text = (source / 'global_service_proxy.py').read_text()
        compile(worker_text, str(worker), 'exec')
        pending_changes[worker] = worker_text
        customer = Path('/etc/nginx/conf.d/asdesk-global-service-proxy.conf')
        customer_hosts = []
        if customer.exists():
            current = read_config(customer)
            if not current.startswith(proxy_module.MARKER):
                raise RuntimeError('Unrecognized customer proxy configuration. No files changed.')
            pending_changes[customer], count = proxy_module.upgrade_manage_login_servers(current, HOST)
            customer_hosts = sorted(set(re.findall(r'\bserver_name\s+(manage\.[a-z0-9.-]+);', current)) - {HOST})
            print('Customer Manage entrypoints to update: ' + str(count), flush=True)
        original = {path: (path.read_bytes(), stat.S_IMODE(path.stat().st_mode)) for path in pending_changes}
        if TARGET.exists() or TARGET.is_symlink():
            existing = read_config(TARGET)
            if not existing.startswith(MARKER):
                raise RuntimeError('Refusing to replace an unmanaged landing configuration.')
            original[TARGET] = (TARGET.read_bytes(), stat.S_IMODE(TARGET.stat().st_mode))
        else:
            original[TARGET] = None
        mapping = read_config(PORT_MAP)
        opening = re.search(r'map\s+"\$server_port:\$request_uri"\s+\$asdig_panel_customer_port_blocked\s*\{', mapping)
        if not opening:
            raise RuntimeError('Customer port map was not recognized. No files changed.')
        if ALLOW.strip() not in mapping:
            mapping = mapping[:opening.end()] + '\n' + ALLOW + mapping[opening.end():]
        if EMAIL_ALLOW.strip() not in mapping:
            mapping = mapping[:opening.end()] + '\n' + EMAIL_ALLOW + mapping[opening.end():]
        original[PORT_MAP] = (PORT_MAP.read_bytes(), stat.S_IMODE(PORT_MAP.stat().st_mode))
        # Check deployed routes before touching NGINX, preserving old login pages.
        verify(2083, '/login', 'data-login-landing')
        verify(2083, '/client/login', '<form')
        verify(2087, '/admin/login', '<form')
        backup = Path(tempfile.mkdtemp(prefix='login-landing-backup-', dir=state))
        for path, saved in original.items():
            if saved:
                shutil.copy2(path, backup / path.name)
        print('Configuration backup: ' + str(backup), flush=True)
        try:
            for path, revised in pending_changes.items():
                atomic_write(path, revised.encode(), original[path][1])
            atomic_write(TARGET, config(https_bindings(loaded)).encode())
            atomic_write(PORT_MAP, mapping.encode(), original[PORT_MAP][1])
            run('/usr/sbin/nginx', '-t')
            run('/usr/bin/systemctl', 'reload', 'nginx.service')
            verify_ready([
                (443, '/', 'data-login-landing'),
                (443, '/login', 'data-login-landing'),
                (443, '/asdesk-login-landing.js', '15000'),
                (2083, '/asdesk-login-landing.js', '15000'),
                (2083, '/client/login', '<form'),
                (2087, '/admin/login', '<form'),
            ] + [(443, '/', 'https://' + host + ':2083/client/login', host) for host in customer_hosts])
        except BaseException:
            diagnostic = Path('/var/log/nginx/asdig-login-landing.error.log')
            if diagnostic.is_file():
                with diagnostic.open('rb') as output:
                    output.seek(0, os.SEEK_END)
                    output.seek(max(0, output.tell() - 8192))
                    recent = output.read().decode(errors='replace').splitlines()[-8:]
                print('Landing proxy error log (latest entries):', flush=True)
                for line in recent:
                    print(line, flush=True)
            for path, saved in original.items():
                if saved:
                    atomic_write(path, saved[0], saved[1])
                else:
                    path.unlink(missing_ok=True)
            run('/usr/sbin/nginx', '-t')
            run('/usr/bin/systemctl', 'reload', 'nginx.service')
            print('NGINX changes rolled back. Backup: ' + str(backup), flush=True)
            raise
        print('Login choices installed at https://' + HOST + '/ and https://' + HOST + ':2083/login')


if __name__ == '__main__':
    main()
