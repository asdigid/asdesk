"""Read-only NGINX diagnostics for the root server-settings worker."""
import datetime
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import selectors
import socket
import stat
import sys
import time
import subprocess
import tempfile
from types import SimpleNamespace

MAIN = Path('/etc/nginx/nginx.conf')
SITES = Path('/etc/nginx/conf.d')
MAX_FILES = 1000
MAX_FILE_BYTES = 1024 * 1024
MAX_TOTAL_BYTES = 16 * 1024 * 1024
MAX_SNAPSHOT_BYTES = 24000
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


def utc(epoch=None):
    value = datetime.datetime.now(datetime.timezone.utc) if epoch is None else datetime.datetime.fromtimestamp(epoch, datetime.timezone.utc)
    return value.strftime('%Y-%m-%d %H:%M:%S UTC')


def command(args):
    """Bound captured output without limiting NGINX's own log file writes."""
    limits = {'out': MAX_TOTAL_BYTES if args[:2] == ['/usr/sbin/nginx', '-T'] else 256 * 1024, 'err': 256 * 1024}
    captured = {'out': bytearray(), 'err': bytearray()}
    try:
        with subprocess.Popen(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=ENV) as process:
            try:
                deadline = time.monotonic() + 20
                with selectors.DefaultSelector() as streams:
                    streams.register(process.stdout, selectors.EVENT_READ, 'out')
                    streams.register(process.stderr, selectors.EVENT_READ, 'err')
                    while streams.get_map():
                        remaining = deadline - time.monotonic()
                        if remaining <= 0:
                            raise subprocess.TimeoutExpired(args, 20)
                        for key, _ in streams.select(remaining):
                            data = os.read(key.fd, 65536)
                            if not data:
                                streams.unregister(key.fileobj)
                                continue
                            space = limits[key.data] - len(captured[key.data])
                            if space > 0:
                                captured[key.data].extend(data[:space])
                code = process.wait(timeout=max(0.001, deadline - time.monotonic()))
            except BaseException:
                process.kill()
                process.wait()
                raise
        return code, captured['out'].decode('utf-8', errors='replace'), captured['err'].decode('utf-8', errors='replace')
    except (OSError, subprocess.TimeoutExpired):
        return None, '', ''


def inspect_file(path, agent, budget, expected_socket=None):
    row = {'path': str(path), 'name': path.name, 'kind': 'main' if path == MAIN else 'domain' if path.name.startswith(('asdig-domain-', 'asdesk-domain-')) or '.' in path.stem else 'account',
           'status': 'unavailable', 'bytes': None, 'modified_at': None, 'sha256': None, 'server_names': []}
    try:
        agent.trusted_chain(path.parent)
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(descriptor, 'rb') as handle:
            info = os.fstat(handle.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError('File must be a regular, root-owned configuration without group or other write permission.')
            if info.st_size > MAX_FILE_BYTES or info.st_size > budget[0]:
                raise ValueError('Configuration inspection size limit reached; inspect this file over SSH.')
            raw = handle.read(min(MAX_FILE_BYTES, budget[0]) + 1)
            if len(raw) > MAX_FILE_BYTES or len(raw) > budget[0]:
                raise ValueError('Configuration grew beyond the inspection limit; recheck over SSH.')
            budget[0] -= len(raw)
            after = os.fstat(handle.fileno())
            current = path.lstat()
            if (info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns) != (after.st_ino, after.st_size, after.st_mtime_ns, after.st_ctime_ns) or (current.st_ino, current.st_dev) != (info.st_ino, info.st_dev):
                raise ValueError('Configuration changed during inspection; refresh after other operations finish.')
        text = raw.decode('utf-8')
        names = set()
        for declaration in re.findall(r'^\s*server_name\s+([^;{}\n]+);', text, re.M):
            for name in declaration.split():
                if len(name) <= 253 and re.fullmatch(r'(?:\*\.)?[a-zA-Z0-9_.-]+', name):
                    names.add(name)
        https_redirect = re.search(r'^\s*location / \{ return 301 https://([a-zA-Z0-9.-]+)\$request_uri; \}', text, re.M)
        if https_redirect and https_redirect[1] in names and path != MAIN:
            row['https_redirect'] = https_redirect[1]
        if len(names) == 1 and re.fullmatch(REDIRECT_SITE, path.name):
            try:
                saved, rules, overrides = inspect_redirects(agent, text)
                row['host_overrides'] = overrides
                row['redirect_rules'] = rules
                row['redirect_revision'] = redirect_revision(text, saved)
            except (OSError, ValueError, agent.Refused):
                pass
        if expected_socket is not None:
            directives = re.findall(r'^\s*fastcgi_pass\s+([^;\r\n]+);', text, re.M)
            row['fastcgi_socket_matches'] = bool(directives) and all(
                value.strip() == 'unix:' + expected_socket for value in directives
            )
        row.update(status='inspected', bytes=len(raw), modified_at=utc(info.st_mtime), sha256=hashlib.sha256(raw).hexdigest(), server_names=sorted(names)[:20])
    except FileNotFoundError:
        row['message'] = 'Configuration file is missing. Inspect account/domain provisioning history before recreating it.'
    except (OSError, ValueError, UnicodeError) as error:
        row['message'] = str(error) if isinstance(error, ValueError) and not isinstance(error, UnicodeError) else 'Configuration could not be read safely. Check ownership, permissions and symlinks as root.'
    except agent.Refused:
        row['message'] = 'Configuration directory is not trusted. Review ownership, permissions and symlinks as root.'
    return row


def inventory(agent, diagnostics=True):
    checked = utc()
    code, output, _ = command(['/usr/bin/systemctl', 'show', 'nginx.service', '--property=LoadState', '--property=ActiveState', '--property=SubState', '--property=UnitFileState', '--property=MainPID'])
    properties = dict(line.split('=', 1) for line in output.splitlines() if '=' in line) if code == 0 else {}
    service = {'load_state': properties.get('LoadState', 'unknown'), 'state': properties.get('ActiveState', 'unknown'),
               'substate': properties.get('SubState', 'unknown'), 'startup': properties.get('UnitFileState', 'unknown'),
               'pid': int(properties['MainPID']) if properties.get('MainPID', '').isdigit() else None}
    code, out, err = command(['/usr/sbin/nginx', '-v'])
    match = re.search(r'nginx version: (nginx/[0-9][a-zA-Z0-9.+~_-]*)', out + err) if code == 0 else None
    if diagnostics:
        code, _, _ = command(['/usr/sbin/nginx', '-t'])
        validation = {'status': 'passed' if code == 0 else 'unavailable' if code is None else 'failed',
                      'message': 'On-disk NGINX configuration test passed.' if code == 0 else 'NGINX validation could not run. Check /usr/sbin/nginx and rerun nginx -t as root.' if code is None else 'NGINX configuration test failed. Run nginx -t as root for the exact file and line; repair it before reloading.'}
        validation['checked_at'] = checked
    else:
        prior = agent.sql("SELECT COALESCE(JSON_EXTRACT(facts,'$.web_server.validation'),'null') FROM server_settings_states WHERE id=1")
        validation = json.loads(prior or 'null') or {'status': 'not_checked', 'message': 'Run Check Web Server for NGINX diagnostics.'}
        if validation.get('status') != 'not_checked':
            previous = validation.get('checked_at')
            validation = {'status': validation['status'], 'checked_at': previous,
                          'message': 'Last explicit NGINX test: ' + validation['status'] + (f' ({previous}).' if previous else '.')}
    budget = [MAX_TOTAL_BYTES]
    main = inspect_file(MAIN, agent, budget)
    rows = []
    limited = False
    site_error = None
    short_names = set()
    try:
        accounts = agent.sql("SELECT JSON_OBJECT('id',id,'username',username) FROM hosting_accounts "
                             "WHERE status IN ('active','ssl_pending','suspended')")
        for line in accounts.splitlines():
            account = json.loads(line)
            try:
                agent.root_owned(agent.STATE / f"{int(account['id'])}.json", True)
                site = agent.account_site_file(account['id'], account['username'])
                if re.fullmatch(SHORT_ACCOUNT_SITE, site.name):
                    short_names.add(site.name)
            except (OSError, ValueError, agent.Refused):
                continue
    except (OSError, ValueError, agent.Refused):
        site_error = 'Could not verify short filenames against the managed-account inventory.'
    try:
        domain_state = agent.STATE / 'domains'
        agent.trusted_chain(domain_state)
        for journal in domain_state.glob('*.json'):
            if not re.fullmatch(r'[1-9][0-9]*\.json', journal.name):
                continue
            try:
                site = agent.domain_site_file(int(journal.stem))
                if re.fullmatch(DOMAIN_HOST_SITE, site.name):
                    short_names.add(site.name)
            except (OSError, ValueError, agent.Refused):
                continue
    except (OSError, agent.Refused):
        site_error = 'Could not verify hostname files against the managed-domain journals.'
    try:
        agent.trusted_chain(SITES)
        # Bound directory enumeration, not only file reads, on large installations.
        scanned = 0
        with os.scandir(SITES) as entries:
            for entry in entries:
                scanned += 1
                if scanned > MAX_FILES * 10:
                    limited = True
                    break
                if not re.fullmatch(r'(?:asdig|asdesk)-(?:account-[a-z][a-z0-9_]{0,31}|domain-[1-9][0-9]{0,17})\.conf', entry.name) and entry.name not in short_names:
                    continue
                if len(rows) >= MAX_FILES:
                    limited = True
                    break
                rows.append(inspect_file(SITES / entry.name, agent, budget))
    except (OSError, agent.Refused):
        site_error = 'Managed configuration directory could not be inspected safely. Check /etc/nginx/conf.d ownership and permissions as root.'
    try:
        managed, limit = settings(agent)
        defaults = {'revision': revision(managed), 'body_size_mb': limit}
    except (OSError, ValueError, agent.Refused):
        defaults = None
    templates = preview_templates(agent)
    return {'defaults': defaults, 'templates': templates, 'runtimes': runtime_inventory(), 'host_picker_ready': True,
            'webmail_default': {'enabled': read_webmail_policy(agent)['enabled']},
            'manage_default': {'enabled': read_shortcut_policy(agent, 'manage')['enabled']},
            'webmail_lite_default': {'enabled': read_shortcut_policy(agent, 'webmail')['enabled']},
            'checked_at': checked, 'stack': 'NGINX + PHP-FPM (ASDIG provisioning)', 'version': match[1] if match else 'Unavailable',
            'service': service, 'validation': validation, 'main': main, 'sites': sorted(rows, key=lambda row: row['name']),
            'limited': limited, 'sites_error': site_error,
            'coverage': 'Main configuration and managed account/domain .conf files on disk only. Server names are extracted up to 20 per file. Files are not compared with provisioning receipts. Includes, external virtual hosts, running configuration, HTTP reachability and certificate health are not verified.'}


def preview_templates(agent):
    example = SimpleNamespace(domain='example.com', username='example', account_id=1,
                              document_root='/home/example/public_html', socket='/run/php-fpm/example.sock',
                              site_file=SITES / '.asdig-template-preview.conf')
    return {
        'http': agent.render_nginx(example, redirects=False, waf='', logs=False),
        'https': agent.render_nginx(example, tls=True, redirects=False, waf='', logs=False),
    }


def publish(agent, payload, diagnostics=True):
    if not isinstance(payload, dict) or payload:
        raise ValueError('Web server checks accept an empty payload only.')
    value = inventory(agent, diagnostics=diagnostics)
    # agent.sql passes SQL as one CLI argument; bound the hex-encoded SQL too.
    while len(json.dumps(value).encode('utf-8')) > MAX_SNAPSHOT_BYTES and value.get('sites'):
        value['sites'].pop()
        value['limited'] = True
    if len(json.dumps(value).encode('utf-8')) > MAX_SNAPSHOT_BYTES:
        raise ValueError('Web snapshot exceeds its publication bound. Inspect NGINX configuration as root.')
    expression = "JSON_EXTRACT(" + agent.sql_text(json.dumps(value)) + ",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('web_server'," + expression + "),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.web_server'," + expression + ")")
    return value


MANAGED = SITES / 'asdesk-web-defaults.conf'
HEADER = '# ASDIG managed HTTP defaults\n'


def settings(agent):
    agent.trusted_chain(MANAGED.parent)
    try:
        agent.root_owned(MANAGED)
    except FileNotFoundError:
        return None, None
    info = MANAGED.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_size > 256:
        raise ValueError('Managed NGINX settings require review over SSH.')
    text = MANAGED.read_text(encoding='ascii')
    match = re.fullmatch(re.escape(HEADER) + r'client_max_body_size ([1-9][0-9]{0,3})m;\n', text)
    if not match or int(match[1]) > 2048:
        raise ValueError('Managed NGINX settings require review over SSH.')
    return text, int(match[1])


def revision(text):
    return hashlib.sha256((text or '').encode('ascii')).hexdigest()


def write_settings(text):
    if text is None:
        MANAGED.unlink(missing_ok=True)
        return
    fd, temp = tempfile.mkstemp(prefix='.asdig-web-', dir=MANAGED.parent)
    try:
        with os.fdopen(fd, 'w', encoding='ascii') as output:
            output.write(text)
            os.fchmod(output.fileno(), 0o644)
            output.flush()
            os.fsync(output.fileno())
        os.replace(temp, MANAGED)
        if command(['/usr/sbin/restorecon', str(MANAGED)])[0] != 0:
            raise ValueError('Could not restore the managed file SELinux label.')
    finally:
        Path(temp).unlink(missing_ok=True)


def activate(text):
    code, output, _ = command(['/usr/sbin/nginx', '-T'])
    marker = '# configuration file ' + str(MANAGED) + ':'
    if code != 0 or (text is not None and marker not in output.splitlines()):
        raise ValueError('NGINX rejected the configuration or did not load the managed file. Review nginx -t over SSH.')
    if command(['/usr/bin/systemctl', 'reload', 'nginx.service'])[0] != 0:
        raise ValueError('NGINX reload failed. Review the service journal over SSH.')
    if command(['/usr/bin/systemctl', 'is-active', '--quiet', 'nginx.service'])[0] != 0:
        raise ValueError('NGINX is not active after reload. Review the service journal over SSH.')


def restore(worker, journal):
    current, _ = settings(worker.a)
    if current not in (journal['previous'], journal['proposed']):
        raise ValueError('Managed NGINX settings changed externally. Review the private recovery journal.')
    if current != journal['previous']:
        write_settings(journal['previous'])
    activate(journal['previous'])


def apply(worker, payload, directory):
    if not isinstance(payload, dict) or set(payload) != {'revision', 'body_size_mb'}:
        raise ValueError('Invalid managed NGINX settings request.')
    limit = payload['body_size_mb']
    if limit is not None and (type(limit) is not int or not 1 <= limit <= 2048):
        raise ValueError('Enter an upload limit from 1 to 2048 MiB or leave it blank.')
    previous, _ = settings(worker.a)
    if revision(previous) != payload['revision']:
        raise ValueError('Managed NGINX settings changed. Check Web Server and review them again.')
    proposed = HEADER + f'client_max_body_size {limit}m;\n' if limit is not None else None
    if previous == proposed:
        return 'Managed NGINX upload limit is unchanged.'
    if command(['/usr/bin/systemctl', 'is-active', '--quiet', 'nginx.service'])[0] != 0:
        raise ValueError('Start NGINX before applying an upload limit.')
    if command(['/usr/sbin/nginx', '-t'])[0] != 0:
        raise ValueError('Current NGINX configuration is invalid. Run nginx -t over SSH.')
    journal = {'previous': previous, 'proposed': proposed}
    worker.progress('backup', 'Saving the current managed NGINX settings.')
    worker.save(directory / 'web-settings-before.json', journal)
    try:
        worker.progress('apply', 'Writing the managed NGINX upload limit.')
        write_settings(proposed)
        worker.progress('verification', 'Validating the configuration and reloading NGINX.')
        activate(proposed)
        worker.save(directory / 'web-settings-committed.json', journal)
    except Exception:
        try:
            restore(worker, journal)
        except Exception as error:
            raise ValueError('NGINX rollback needs manual recovery. Inspect the private operation journal.') from error
        raise
    return 'Managed NGINX upload limit saved and NGINX reloaded.'


def recover(worker, directory):
    before = directory / 'web-settings-before.json'
    committed = directory / 'web-settings-committed.json'
    if not before.exists():
        return False, 'NGINX update stopped before changing the managed file.'
    worker.a.root_owned(before, True)
    journal = json.loads(before.read_text())
    if committed.exists():
        worker.a.root_owned(committed, True)
        current, _ = settings(worker.a)
        if current != journal['proposed'] or json.loads(committed.read_text()) != journal:
            raise ValueError('Committed NGINX update conflicts with current settings.')
        return True, 'NGINX upload limit was saved and reloaded before interruption.'
    restore(worker, journal)
    return False, 'Interrupted NGINX update rolled back.'


def runtime_inventory():
    rows = []
    for label, unit, package in (('Apache', 'httpd.service', 'httpd'), ('Node.js', None, 'nodejs'), ('Tomcat', 'tomcat.service', 'tomcat')):
        code, output, _ = command(['/usr/bin/rpm', '-q', '--qf', '%{VERSION}-%{RELEASE}', package])
        version = output.strip()
        installed = version if code == 0 and re.fullmatch(r'[a-zA-Z0-9.+_~-]{1,100}', version) else None
        state = None
        if unit:
            code, output, _ = command(['/usr/bin/systemctl', 'show', unit, '--property=ActiveState', '--property=LoadState'])
            properties = dict(line.split('=', 1) for line in output.splitlines() if '=' in line) if code == 0 else {}
            state = properties.get('ActiveState') if properties.get('LoadState') == 'loaded' else properties.get('LoadState', 'unknown')
        rows.append({'label': label, 'package': package, 'version': installed, 'unit': unit, 'state': state})
    return rows


SHORT_ACCOUNT_SITE = r'[a-z][a-z0-9_]{2,15}\.conf'
DOMAIN_HOST_SITE = r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9]{0,61}[a-z0-9]\.conf'
REDIRECT_SITE = r'(?:(?:(?:asdig|asdesk)-account-)?[a-z][a-z0-9_]{2,15}|(?:asdig|asdesk)-domain-[1-9][0-9]{0,17})\.conf|' + DOMAIN_HOST_SITE
REDIRECT_FILE = r'(?:asdig|asdesk)-(?:account|domain)-[1-9][0-9]*-[a-f0-9]{64}\.redirects'
REDIRECT_HEADER = '# ASDIG managed path redirects\n'
REDIRECT_LINE = r'location = (\S+) \{ absolute_redirect off; return (301|302) (\S+); \}'

WEBMAIL_DISABLED = '# ASDIG website webmail explicitly disabled\n'
WEBMAIL_INHERITED = '# ASDIG website webmail inherited from global default\n'
WEBMAIL_PATHS = ('/mail', '/mail/', '/SOGo', '/SOGo/', '/SOGo.woa/WebServerResources/')
LEGACY_WEBMAIL_SNIPPET = '''# ASDIG website webmail begin
location = /mail { absolute_redirect off; return 302 /SOGo/; }
location = /mail/ { absolute_redirect off; return 302 /SOGo/; }
location = /SOGo { absolute_redirect off; return 302 /SOGo/; }
location ^~ /SOGo.woa/WebServerResources/ {
    alias /usr/lib64/GNUstep/SOGo/WebServerResources/;
    disable_symlinks off;
}
location ^~ /SOGo/ {
    proxy_pass http://127.0.0.1:20000;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Host $host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header X-Forwarded-Port 443;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header x-webobjects-server-name $host;
    proxy_set_header x-webobjects-server-port 443;
    proxy_set_header x-webobjects-server-url https://$host;
    proxy_set_header x-webobjects-remote-host $remote_addr;
    proxy_set_header x-webobjects-server-protocol HTTP/1.0;
    proxy_set_header Accept-Encoding "";
    sub_filter_once on;
    sub_filter '</head>' '<link rel="stylesheet" href="/SOGo.woa/WebServerResources/css/asdig-interface.css"></head>';
    proxy_redirect http://127.0.0.1:20000/ https://$host/;
    proxy_read_timeout 3600s;
    proxy_buffering off;
    client_max_body_size 25m;
}
# ASDIG website webmail end
'''


def website_mail_snippet():
    specification = importlib.util.spec_from_file_location('asdig_website_mail_branding', Path(__file__).with_name('global_service_proxy.py'))
    branding = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(branding)
    common = r'''    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Host $host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header X-Forwarded-Port 443;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header x-webobjects-server-name $host;
    proxy_set_header x-webobjects-server-port 443;
    proxy_set_header x-webobjects-server-url https://$host;
    proxy_set_header x-webobjects-remote-host $remote_addr;
    proxy_set_header x-webobjects-server-protocol HTTP/1.0;
    proxy_set_header Accept-Encoding "";
    proxy_redirect ~^https?://[^/]+/SOGo/so/?(\?.*)?$ /mail/$1;
    proxy_redirect ~^/SOGo/so/?(\?.*)?$ /mail/$1;
    proxy_redirect ~^https?://[^/]+/SOGo/so/(.*)$ /mail/space/$1;
    proxy_redirect ~^/SOGo/so/(.*)$ /mail/space/$1;
    proxy_redirect ~^https?://[^/]+/SOGo/(.*)$ /mail/$1;
    proxy_redirect ~^/SOGo/(.*)$ /mail/$1;
    proxy_cookie_path ~^/SOGo/so/?$ /mail/;
    proxy_cookie_path ~^/SOGo/so/(.*) /mail/space/$1;
    proxy_cookie_path ~^/SOGo(?:/|$)(.*) /mail/$1;
    sub_filter_once off;
    sub_filter '/SOGo/so/' '/mail/space/';
    sub_filter '/SOGo/' '/mail/';
    proxy_read_timeout 3600s;
    proxy_buffering off;
    client_max_body_size 25m;
'''
    common += "    sub_filter '</head>' '<link rel=\"stylesheet\" href=\"/SOGo.woa/WebServerResources/css/asdig-interface.css\">" + branding.mail_title_branding() + branding.mail_favicon_branding() + "</head>';\n"
    return r'''# ASDIG website webmail begin
# ASDIG website /mail URLs v2
location = /mail { absolute_redirect off; return 308 /mail/$is_args$args; }
location = /mail/space { absolute_redirect off; return 308 /mail/$is_args$args; }
location = /mail/space/ { absolute_redirect off; return 308 /mail/$is_args$args; }
location = /SOGo { absolute_redirect off; return 308 /mail/$is_args$args; }
location = /SOGo/ { absolute_redirect off; return 308 /mail/$is_args$args; }
location = /SOGo/so { absolute_redirect off; return 308 /mail/$is_args$args; }
location = /SOGo/so/ { absolute_redirect off; return 308 /mail/$is_args$args; }
location ^~ /SOGo/so/ {
    if ($request_uri ~ ^/SOGo/so/(.*)$) { return 308 /mail/space/$1; }
}
location ^~ /SOGo/ {
    if ($request_uri ~ ^/SOGo/(.*)$) { return 308 /mail/$1; }
}
location ^~ /SOGo.woa/WebServerResources/ {
    alias /usr/lib64/GNUstep/SOGo/WebServerResources/;
    disable_symlinks off;
    sub_filter_types application/javascript text/javascript;
    sub_filter_once off;
    sub_filter '/SOGo/so/' '/mail/space/';
    sub_filter '/SOGo/' '/mail/';
}
location ^~ /mail/ {
    if ($scheme = http) { return 308 https://$host$request_uri; }
    rewrite ^/mail/$ /SOGo/so/ break;
    rewrite ^/mail/space/(.*)$ /SOGo/so/$1 break;
    rewrite ^/mail/(.*)$ /SOGo/$1 break;
    proxy_pass http://127.0.0.1:20000;
''' + common + r'''}
# ASDIG website webmail end
'''


WEBMAIL_SNIPPET = website_mail_snippet()

LITE_DISABLED = '# ASDIG website webmail lite explicitly disabled\n'
LITE_INHERITED = '# ASDIG website webmail lite inherited from global default\n'
LITE_SNIPPET = r'''# ASDIG website webmail lite begin
location = /webmail { absolute_redirect off; return 308 /webmail/$is_args$args; }
location ^~ /webmail/ {
    alias /opt/asdesk/webmail-lite/;
    index index.php;
    disable_symlinks off;
    client_max_body_size 30m;
    location ~ ^/webmail/(?:data|system|vendor|dev|adminpanel)(?:/|$) { return 404; }
    location ~ /\. { return 404; }
    location ~* /(?:[^/]*config[^/]*\.json|composer\.(?:json|lock)|package(?:-lock)?\.json)$ { return 404; }
    location = /webmail/index.php {
        include /etc/nginx/fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /opt/asdesk/webmail-lite/index.php;
        fastcgi_param SCRIPT_NAME /webmail/index.php;
        fastcgi_param DOCUMENT_ROOT /opt/asdesk/webmail-lite;
        fastcgi_param HTTPS on;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 120s;
        fastcgi_pass unix:/var/opt/remi/php84/run/php-fpm/asdesk-webmail.sock;
    }
    location ~ \.php(?:/|$) { return 404; }
    try_files $uri $uri/ /webmail/index.php?$query_string;
}
# ASDIG website webmail lite end
'''


PANEL_SHORTCUT_DESTINATIONS = {'cpanel': ':2083/client/login', 'panel': ':2083/client/login', 'cwp': ':2083/client/login', 'whm': ':2087/admin/login', 'manage': '/'}
PANEL_SHORTCUTS = tuple(PANEL_SHORTCUT_DESTINATIONS)
SHORTCUTS = ('mail', 'webmail') + PANEL_SHORTCUTS


def panel_shortcut_snippet(shortcut):
    if shortcut not in PANEL_SHORTCUTS:
        raise ValueError('Unknown panel shortcut.')
    destination = PANEL_SHORTCUT_DESTINATIONS[shortcut]
    return ''.join('location = /' + shortcut + suffix + ' { return 302 https://manage.$server_name' + destination + '; }\n' for suffix in ('', '/'))


def shortcut_settings(shortcut):
    if shortcut == 'mail':
        return 'webmail_path', '_webmail_default', WEBMAIL_DISABLED, WEBMAIL_INHERITED, WEBMAIL_SNIPPET
    if shortcut == 'webmail':
        return 'webmail_lite_path', '_webmail_lite_default', LITE_DISABLED, LITE_INHERITED, LITE_SNIPPET
    if shortcut in PANEL_SHORTCUTS:
        return shortcut + '_path', '_' + shortcut + '_default', '# ASDIG /' + shortcut + ' disabled\n', '# ASDIG /' + shortcut + ' inherited\n', panel_shortcut_snippet(shortcut)
    raise ValueError('Unknown website shortcut.')


def shortcut_enabled(overrides, shortcut):
    explicit, inherited, _, _, _ = shortcut_settings(shortcut)
    return overrides.get(explicit, overrides.get(inherited, 0)) == 1


def shortcut_text(overrides, shortcut):
    explicit, _, disabled, inherited, snippet = shortcut_settings(shortcut)
    if overrides.get(explicit) == 0:
        return disabled
    if shortcut_enabled(overrides, shortcut):
        return (inherited if explicit not in overrides else '') + snippet
    return ''



def redirect_rules(rows):
    if not isinstance(rows, list) or len(rows) > 8:
        raise ValueError('Use at most eight redirects per site.')
    targets = {}
    for row in rows:
        if not isinstance(row, dict) or set(row) != {'source', 'target', 'code'} or type(row['code']) is not int or row['code'] not in (301, 302):
            raise ValueError('Choose a 301 or 302 redirect.')
        for key in ('source', 'target'):
            value = row[key]
            if not isinstance(value, str) or len(value) > 160 or not re.fullmatch(r'/(?:[a-zA-Z0-9_-][a-zA-Z0-9._~-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9._~-]*)*/?)?', value):
                raise ValueError('Use local paths with simple URL characters and no query string.')
            if any(part.lower().startswith('asdig-') for part in value.split('/')):
                raise ValueError('ASDIG internal paths are reserved.')
        if row['source'] == '/' or row['source'].lower().endswith('.php') or row['source'] in targets:
            raise ValueError('Use a unique source path other than the site root or a PHP script.')
        targets[row['source']] = row['target']
    for source in targets:
        visited = set()
        while source in targets:
            if source in visited:
                raise ValueError('These redirects form a loop.')
            visited.add(source)
            source = targets[source]
    return sorted(rows, key=lambda row: row['source'])


HOST_DIRECTIVES = {
    'client_max_body_size': (1, 2048, 'm'),
    'client_body_timeout': (1, 300, 's'),
    'keepalive_timeout': (0, 300, 's'),
}


def validate_overrides(values, inherited=False):
    flags = {shortcut_settings(name)[0] for name in SHORTCUTS}
    internal = {shortcut_settings(name)[1] for name in SHORTCUTS}
    allowed = HOST_DIRECTIVES.keys() | flags | (internal if inherited else set())
    if not isinstance(values, dict) or set(values) - allowed:
        raise ValueError('Invalid website overrides.')
    for key, value in values.items():
        if key in flags | internal:
            if type(value) is not int or value not in (0, 1):
                raise ValueError('Website shortcut settings must be enabled or disabled.')
            continue
        minimum, maximum, _ = HOST_DIRECTIVES[key]
        if type(value) is not int or not minimum <= value <= maximum:
            raise ValueError(f'{key} must be between {minimum} and {maximum}.')
    return values.copy()


def redirect_text(rows, overrides):
    if not rows and not overrides:
        return None
    return REDIRECT_HEADER + ''.join(
        f'{key} {overrides[key]}{unit};\n'
        for key, (_, _, unit) in HOST_DIRECTIVES.items() if key in overrides
    ) + ''.join(
        'location = {source} {{ absolute_redirect off; return {code} {target}; }}\n'.format(**row)
        for row in rows
    ) + ''.join(shortcut_text(overrides, shortcut) for shortcut in SHORTCUTS)


def read_redirect_file(agent, path, limit=16384):
    agent.trusted_chain(path.parent)
    try:
        agent.root_owned(path)
    except FileNotFoundError:
        return None
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_size > limit:
        raise ValueError('Managed redirect configuration requires review over SSH.')
    return path.read_text(encoding='ascii')


def inspect_redirects(agent, text):
    prefix = '    include ' + str(SITES) + '/'
    includes = [line[len(prefix):-1] for line in text.splitlines()
                if line.startswith(prefix) and line.endswith('.redirects;')]
    if not includes:
        return None, [], {}
    if len(includes) != 1 or not re.fullmatch(REDIRECT_FILE, includes[0]):
        raise ValueError('Unexpected managed redirect include.')
    saved = read_redirect_file(agent, SITES / includes[0])
    if not saved or not saved.startswith(REDIRECT_HEADER):
        raise ValueError('Managed redirect rules are missing or changed.')
    rows = []
    overrides = {}
    body = saved[len(REDIRECT_HEADER):]
    for shortcut in SHORTCUTS:
        explicit, internal, disabled, inherited, snippet = shortcut_settings(shortcut)
        if disabled in body:
            overrides[explicit] = 0
            body = body.replace(disabled, '', 1)
        if shortcut == 'mail' and LEGACY_WEBMAIL_SNIPPET in body:
            snippet = LEGACY_WEBMAIL_SNIPPET
        if snippet in body:
            overrides[internal if inherited in body else explicit] = 1
            body = body.replace(inherited, '', 1).replace(snippet, '', 1)
    for line in body.splitlines():
        directive = re.fullmatch(r'([a-z_]+) ([0-9]{1,4})([ms]);', line)
        if directive and directive[1] in HOST_DIRECTIVES and directive[3] == HOST_DIRECTIVES[directive[1]][2]:
            overrides[directive[1]] = int(directive[2])
            continue
        match = re.fullmatch(REDIRECT_LINE, line)
        if not match:
            raise ValueError('Managed redirect rules were customized.')
        rows.append({'source': match[1], 'target': match[3], 'code': int(match[2])})
    rows = redirect_rules(rows)
    normalized = saved.replace(LEGACY_WEBMAIL_SNIPPET, WEBMAIL_SNIPPET, 1)
    if redirect_text(rows, validate_overrides(overrides, inherited=True)) != normalized:
        raise ValueError('Managed redirect rules were customized.')
    return saved, rows, overrides


def redirect_revision(site, rules):
    return hashlib.sha256((site + '\0' + (rules or '')).encode('ascii')).hexdigest()


def redirect_target(worker, name):
    if not isinstance(name, str) or len(name) > 255 or not re.fullmatch(REDIRECT_SITE, name):
        raise ValueError('Select an ASDIG-managed website.')
    agent = worker.a
    modules = Path('/usr/local/libexec/asdesk-agent')
    loader = importlib.util.spec_from_file_location('asdig_redirect_domains', modules / 'domains.py')
    agent.trusted_chain(modules / 'domains.py')
    domains = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(domains)
    management = domains.load('asdig_redirect_management', modules / 'management.py')
    manager = management.Manager(agent, worker.configuration)
    if not name.startswith(('asdig-domain-', 'asdesk-domain-')) and '.' not in Path(name).stem:
        username = name.removeprefix('asdig-account-').removeprefix('asdesk-account-').removesuffix('.conf')
        raw = agent.sql('SELECT id FROM hosting_accounts WHERE CAST(username AS BINARY)=0x' + username.encode('ascii').hex())
        if not re.fullmatch(r'[1-9][0-9]{0,17}', raw):
            raise ValueError('Hosting account is unavailable.')
        row = manager.row(int(raw))
        if row['status'] not in ('active', 'ssl_pending'):
            raise ValueError('The hosting account must be active.')
        spec, _, _, tls = manager.trusted_account(row, preserve_client_protection=True)
        if spec.site_file.name != name:
            raise ValueError('The selected filename is not assigned to this account.')
        rules = agent.redirect_file('account', spec.account_id, spec.domain)
        expected = agent.render_nginx(spec, tls)
        protected = spec.site_file.read_text() == management.site_with_client_protection(expected, spec.document_root)

        def render(enabled, logs=None):
            site = agent.render_nginx(spec, tls, redirects=enabled, logs=logs)
            return management.site_with_client_protection(site, spec.document_root) if protected else site

        return rules, render
    legacy = re.fullmatch(r'(?:asdig|asdesk)-domain-([1-9][0-9]{0,17})\.conf', name)
    if legacy:
        identifier = int(legacy[1])
    else:
        hostname = name.removesuffix('.conf')
        raw = agent.sql("SELECT id FROM hosting_domains WHERE kind IN ('addon','subdomain') AND CAST(name AS BINARY)=0x" + hostname.encode('ascii').hex())
        if not re.fullmatch(r'[1-9][0-9]{0,17}', raw):
            raise ValueError('Managed domain is unavailable.')
        identifier = int(raw)
    if agent.domain_site_file(identifier).name != name:
        raise ValueError('The selected filename is not assigned to this domain.')
    domain_manager = domains.Domains(agent, worker.configuration, None, manager)
    row = domain_manager.record(identifier)
    if row['kind'] not in ('addon', 'subdomain') or row['status'] not in ('active', 'ssl_pending', 'dns_pending'):
        raise ValueError('Select an active managed addon domain or subdomain.')
    plan, _ = domain_manager.validate(row, actor=worker.operation['requested_by'])
    state_path = domain_manager.state / f'{identifier}.json'
    agent.root_owned(state_path, True)
    state = json.loads(state_path.read_text())
    tls = state.get('stage') == 'active' and plan['ssl_requested']
    if state.get('spec') != plan or state.get('stage') not in ('active', 'http_ready') or (row['ssl_status'] == 'issued') != tls:
        raise ValueError('Domain differs from its trusted provisioning journal.')
    rules = agent.redirect_file('domain', identifier, plan['name'])
    return rules, lambda enabled, logs=None: domains.render(plan, tls, redirects=enabled, logs=logs)


def write_redirect_file(path, text):
    if text is None:
        path.unlink(missing_ok=True)
        return
    fd, temporary = tempfile.mkstemp(prefix='.asdig-redirect-', dir=path.parent)
    try:
        with os.fdopen(fd, 'w', encoding='ascii') as output:
            output.write(text)
            os.fchmod(output.fileno(), 0o640)
            output.flush()
            os.fsync(output.fileno())
        os.replace(temporary, path)
        if command(['/usr/sbin/restorecon', str(path)])[0] != 0:
            raise ValueError('Could not restore the NGINX file label.')
    finally:
        Path(temporary).unlink(missing_ok=True)


def redirect_state(worker, journal, version):
    if not re.fullmatch(REDIRECT_SITE, journal['site']) or not re.fullmatch(REDIRECT_FILE, journal['rules']):
        raise ValueError('Invalid redirect recovery paths.')
    site, rules = SITES / journal['site'], SITES / journal['rules']
    current_site = read_redirect_file(worker.a, site)
    current_rules = read_redirect_file(worker.a, rules)
    if current_site not in (journal['old_site'], journal['new_site']) or current_rules not in (journal['old_rules'], journal['new_rules']):
        raise ValueError('Redirect files changed externally. Review the private operation journal.')
    site_text, rule_text = journal[version + '_site'], journal[version + '_rules']
    if rule_text is not None and current_rules != rule_text:
        write_redirect_file(rules, rule_text)
    if current_site != site_text:
        write_redirect_file(site, site_text)
    if rule_text is None and current_rules is not None:
        write_redirect_file(rules, None)
    if version == 'new':
        worker.progress('verification', 'Testing the virtual host and reloading NGINX.')
    code, output, _ = command(['/usr/sbin/nginx', '-T'])
    loaded = set(output.splitlines())
    if code != 0 or f'# configuration file {site}:' not in loaded or (rule_text is not None and f'# configuration file {rules}:' not in loaded):
        raise ValueError('NGINX rejected the change or did not load the managed virtual host.')
    if command(['/usr/bin/systemctl', 'reload', 'nginx.service'])[0] != 0 or command(['/usr/bin/systemctl', 'is-active', '--quiet', 'nginx.service'])[0] != 0:
        raise ValueError('NGINX reload failed. Review the service journal.')


def webmail_enabled(overrides):
    return overrides.get('webmail_path', overrides.get('_webmail_default', 0)) == 1


def require_running_nginx():
    code, _, error = command(['/usr/sbin/nginx', '-t'])
    if code != 0:
        print(f'Worker nginx -t exit status {code}: {error}', file=sys.stderr, flush=True)
        raise ValueError(f'Worker NGINX configuration test failed (exit {code}). Run sudo nginx -t; see the server settings worker journal for its exact error.')
    code, _, error = command(['/usr/bin/systemctl', 'is-active', '--quiet', 'nginx.service'])
    if code != 0:
        print(f'Worker nginx.service status check exit {code}: {error}', file=sys.stderr, flush=True)
        raise ValueError(f'Worker could not confirm nginx.service is active (exit {code}). Check sudo systemctl status nginx.service.')


def webmail_redirect_conflicts(rows):
    for row in rows:
        source = row['source']
        if source in ('/mail', '/SOGo') or source.startswith(('/mail/', '/SOGo/', '/SOGo.woa/WebServerResources/')):
            raise ValueError(f'Existing redirect {source} conflicts with the /mail webmail setting.')


def check_webmail_path(worker, site):
    """Probe the existing website before claiming any webmail entry points."""
    if not re.search(r'^    listen 443 ssl;', site, re.MULTILINE):
        raise ValueError('Enable valid HTTPS for this website before enabling /mail.')
    names = re.search(r'^    server_name ([a-z0-9.-]+);$', site, re.MULTILINE)
    document_root = re.search(r'^    root ([^;\n]+);$', site, re.MULTILINE)
    if not names or not document_root:
        raise ValueError('The website hostname or document root could not be verified.')
    hostname = names[1]
    root = Path(document_root[1])
    for relative in ('mail', 'mail.php', 'mail.html', 'SOGo', 'SOGo.woa'):
        path = root / relative
        if path.is_symlink() or path.exists():
            raise ValueError(f'Existing website file or directory /{relative} conflicts with webmail.')
    try:
        addresses = {row[4][0] for row in socket.getaddrinfo(hostname, 443, type=socket.SOCK_STREAM)}
    except OSError:
        addresses = set()
    if not addresses or not addresses.issubset({worker.configuration['server_ip']}):
        raise ValueError('The website hostname must resolve only to this server before enabling /mail.')
    worker.progress('validating', 'Checking HTTPS and existing website routes before enabling /mail.')
    for path in WEBMAIL_PATHS:
        code, status, _ = command([
            '/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{hostname}:443:127.0.0.1', '-o', '/dev/null', '-w', '%{http_code}',
            f'https://{hostname}{path}',
        ])
        if code != 0:
            raise ValueError(f'The existing HTTPS route {path} could not be checked; /mail was not enabled.')
        if status.strip() not in ('404', '410'):
            raise ValueError(f'Existing website route {path} returned HTTP {status.strip()}; /mail was not enabled.')
    code, _, _ = command([
        '/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
        'http://127.0.0.1:20000/SOGo/', '-o', '/dev/null',
    ])
    if code != 0:
        raise ValueError('The local webmail service is unavailable; /mail was not enabled.')


def check_lite_path(worker, site):
    if not re.search(r'^    listen 443 ssl;', site, re.MULTILINE):
        raise ValueError('Enable valid HTTPS for this website before enabling /webmail.')
    names = re.search(r'^    server_name ([a-z0-9.-]+);$', site, re.MULTILINE)
    root = re.search(r'^    root ([^;\n]+);$', site, re.MULTILINE)
    if not names or not root:
        raise ValueError('The website hostname or document root could not be verified.')
    for relative in ('webmail', 'webmail.php', 'webmail.html'):
        path = Path(root[1]) / relative
        if path.is_symlink() or path.exists():
            raise ValueError('An existing website file or directory conflicts with /webmail.')
    try:
        addresses = {row[4][0] for row in socket.getaddrinfo(names[1], 443, type=socket.SOCK_STREAM)}
    except OSError:
        addresses = set()
    if not addresses or not addresses.issubset({worker.configuration['server_ip']}):
        raise ValueError('The website hostname must resolve only to this server before enabling /webmail.')
    worker.a.trusted_chain(Path('/opt/asdesk/webmail-lite/index.php'))
    for path in ('/webmail', '/webmail/'):
        code, status, _ = command([
            '/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{names[1]}:443:127.0.0.1', '-o', '/dev/null', '-w', '%{http_code}',
            f'https://{names[1]}{path}',
        ])
        if code != 0 or status.strip() not in ('404', '410'):
            raise ValueError(f'Existing website route {path} conflicts with /webmail or could not be checked.')
    code, _, _ = command(['/usr/bin/systemctl', 'is-active', '--quiet', 'php84-php-fpm.service'])
    if code != 0:
        raise ValueError('The Webmail PHP service is unavailable; /webmail was not enabled.')


def verify_lite_path(site):
    hostname = re.search(r'^    server_name ([a-z0-9.-]+);$', site, re.MULTILINE)[1]
    prefix = f'https://{hostname}/webmail/'
    code, output, _ = command([
        '/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '10',
        '--location', '--max-redirs', '6', '--resolve', f'{hostname}:443:127.0.0.1',
        '-o', '/dev/null', '-w', '%{http_code}\n%{url_effective}', prefix,
    ])
    lines = output.strip().splitlines()
    if code != 0 or len(lines) != 2 or lines[0] != '200' or not lines[1].startswith(prefix):
        raise ValueError('Webmail did not open successfully under /webmail/ on this hostname. The website changes were rolled back.')


def check_panel_shortcut(worker, site, redirects, shortcut):
    """Only claim absent exact paths; a dynamic or uncertain response is a conflict."""
    prefix = '/' + shortcut
    if any(row['source'] == prefix or row['source'].startswith(prefix + '/') for row in redirects):
        raise ValueError('Existing redirect conflicts with ' + prefix + '.')
    names = re.search(r'^    server_name ([a-z0-9.-]+);$', site, re.MULTILINE)
    root = re.search(r'^    root ([^;\n]+);$', site, re.MULTILINE)
    if not names or not root:
        raise ValueError('The website hostname or document root could not be verified.')
    for relative in (shortcut, shortcut + '.php', shortcut + '.html', shortcut + '.htm'):
        path = Path(root[1]) / relative
        if path.is_symlink() or path.exists():
            raise ValueError('Existing website file or directory conflicts with ' + prefix + '.')
    hostname = names[1]
    port = 443 if re.search(r'^    listen 443 ssl;', site, re.MULTILINE) else 80
    scheme = 'https' if port == 443 else 'http'
    for path in (prefix, prefix + '/'):
        code, status, _ = command([
            '/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{hostname}:{port}:127.0.0.1', '-o', '/dev/null', '-w', '%{http_code}',
            f'{scheme}://{hostname}{path}',
        ])
        if code != 0 or status.strip() not in ('404', '410'):
            raise ValueError('Existing route ' + path + ' returned HTTP ' + status.strip() + ' or could not be checked.')
    target = 'manage.' + hostname
    destination = PANEL_SHORTCUT_DESTINATIONS[shortcut]
    port, _, path = destination.partition('/')
    target_port = int(port[1:]) if port else 443
    login = '/' + path
    try:
        addresses = {row[4][0] for row in socket.getaddrinfo(target, target_port, type=socket.SOCK_STREAM)}
    except OSError:
        addresses = set()
    if not addresses or not addresses.issubset({worker.configuration['server_ip']}):
        raise ValueError('The customer Manage hostname is not ready in DNS; retry after its DNS and SSL are configured.')
    code, status, _ = command([
        '/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
        '--resolve', f'{target}:{target_port}:127.0.0.1', '-o', '/dev/null', '-w', '%{http_code}',
        f'https://{target}:{target_port}{login}',
    ])
    if code != 0 or status.strip() != '200':
        raise ValueError('The customer Manage HTTPS login is not ready; its certificate must be valid.')


def verify_panel_shortcuts(site, overrides, old_rules):
    pending = [name for name in PANEL_SHORTCUTS if shortcut_enabled(overrides, name) and panel_shortcut_snippet(name) not in (old_rules or '')]
    if not pending:
        return
    hostname = re.search(r'^    server_name ([a-z0-9.-]+);$', site, re.MULTILINE)[1]
    port = 443 if re.search(r'^    listen 443 ssl;', site, re.MULTILINE) else 80
    scheme = 'https' if port == 443 else 'http'
    deadline = time.monotonic() + 15
    for name in pending:
        destination = PANEL_SHORTCUT_DESTINATIONS[name]
        expected = '302\nhttps://manage.' + hostname + destination
        for suffix in ('', '/'):
            while True:
                code, output, _ = command([
                    '/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
                    '--resolve', f'{hostname}:{port}:127.0.0.1', '-o', '/dev/null', '-w', '%{http_code}\n%{redirect_url}',
                    f'{scheme}://{hostname}/{name}{suffix}',
                ])
                if code == 0 and output.strip() == expected:
                    break
                if time.monotonic() >= deadline:
                    raise ValueError('The /' + name + ' redirect could not be verified; website changes were rolled back.')
                time.sleep(0.25)


def apply_redirects(worker, payload, directory):
    updating_host = worker.operation['action'] == 'web_host_apply'
    field = 'overrides' if updating_host else 'rules'
    if not isinstance(payload, dict) or set(payload) != {'site', 'revision', field}:
        raise ValueError('Invalid website configuration request.')
    name = payload['site']
    rules_path, render = redirect_target(worker, name)
    old_site = read_redirect_file(worker.a, SITES / name)
    old_rules, redirects, overrides = inspect_redirects(worker.a, old_site or '')
    if updating_host:
        submitted = validate_overrides(payload[field])
        panel_keys = {shortcut_settings(name)[0] for name in PANEL_SHORTCUTS if name != 'manage'}
        overrides = {key: value for key, value in overrides.items() if key in panel_keys}
        overrides.update(submitted)
        for shortcut in ('mail', 'webmail'):
            explicit, inherited, _, _, _ = shortcut_settings(shortcut)
            if explicit not in overrides and read_shortcut_policy(worker.a, shortcut)['enabled']:
                overrides[inherited] = 1
    else:
        redirects = redirect_rules(payload[field])
    panel_skipped = []
    for shortcut in PANEL_SHORTCUTS:
        explicit, inherited, _, _, snippet = shortcut_settings(shortcut)
        if explicit not in overrides:
            overrides.pop(inherited, None)
            if not read_shortcut_policy(worker.a, shortcut)['enabled']:
                continue
            try:
                if snippet not in (old_rules or ''):
                    check_panel_shortcut(worker, old_site or '', redirects, shortcut)
                elif any(row['source'] == '/' + shortcut or row['source'].startswith('/' + shortcut + '/') for row in redirects):
                    raise ValueError('A website redirect takes precedence over /' + shortcut + '.')
                overrides[inherited] = 1
            except ValueError as error:
                panel_skipped.append('/' + shortcut + ': ' + str(error))
        elif overrides[explicit] == 1:
            if any(row['source'] == '/' + shortcut or row['source'].startswith('/' + shortcut + '/') for row in redirects):
                raise ValueError('Existing redirect conflicts with /' + shortcut + '.')
            if snippet not in (old_rules or ''):
                check_panel_shortcut(worker, old_site or '', redirects, shortcut)
    if webmail_enabled(overrides):
        webmail_redirect_conflicts(redirects)
    if shortcut_enabled(overrides, 'webmail'):
        if any(row['source'] == '/webmail' or row['source'].startswith('/webmail/') for row in redirects):
            raise ValueError('An existing redirect conflicts with /webmail.')
    new_rules = redirect_text(redirects, overrides)
    if (old_site != render(old_rules is not None) or
            read_redirect_file(worker.a, rules_path) != old_rules):
        raise ValueError('Website configuration differs from the managed template. Review it over SSH.')
    revision = payload['revision']
    legacy_match = updating_host and old_rules is None and hashlib.sha256(old_site.encode('ascii')).hexdigest() == revision
    if redirect_revision(old_site, old_rules) != revision and not legacy_match:
        raise ValueError('Website configuration changed. Refresh the web server snapshot and try again.')
    if old_rules == new_rules:
        return 'Managed website configuration is unchanged.' + (' Skipped: ' + '; '.join(panel_skipped) if panel_skipped else '')
    if webmail_enabled(overrides) and not any(snippet in (old_rules or '') for snippet in (WEBMAIL_SNIPPET, LEGACY_WEBMAIL_SNIPPET)):
        check_webmail_path(worker, old_site)
    if shortcut_enabled(overrides, 'webmail') and LITE_SNIPPET not in (old_rules or ''):
        check_lite_path(worker, old_site)
    require_running_nginx()
    journal = {'site': name, 'rules': rules_path.name, 'old_site': old_site, 'old_rules': old_rules,
               'new_site': render(new_rules is not None), 'new_rules': new_rules}
    worker.progress('backup', 'Saving the virtual host and managed settings.')
    worker.save(directory / 'redirects-before.json', journal)
    try:
        worker.progress('apply', 'Writing the managed website configuration.')
        redirect_state(worker, journal, 'new')
        verify_panel_shortcuts(old_site, overrides, old_rules)
        if shortcut_enabled(overrides, 'webmail') and LITE_SNIPPET not in (old_rules or ''):
            verify_lite_path(old_site)
        worker.save(directory / 'redirects-committed.json', journal)
    except Exception:
        try:
            redirect_state(worker, journal, 'old')
        except Exception as error:
            raise ValueError('Website configuration rollback needs manual recovery. Inspect the private operation journal.') from error
        raise
    return 'Managed website configuration saved and NGINX reloaded.' + (' Skipped: ' + '; '.join(panel_skipped) if panel_skipped else '')


def recover_redirects(worker, directory):
    before = directory / 'redirects-before.json'
    committed = directory / 'redirects-committed.json'
    if not before.exists():
        return False, 'Redirect update stopped before writing any files.'
    worker.a.root_owned(before, True)
    journal = json.loads(before.read_text())
    if committed.exists():
        worker.a.root_owned(committed, True)
        if json.loads(committed.read_text()) != journal:
            raise ValueError('Redirect commit record differs from the recovery journal.')
        if (read_redirect_file(worker.a, SITES / journal['site']) != journal['new_site'] or
                read_redirect_file(worker.a, SITES / journal['rules']) != journal['new_rules']):
            raise ValueError('Committed redirect files changed externally.')
        return True, 'Website configuration was saved and NGINX reloaded before interruption.'
    redirect_state(worker, journal, 'old')
    return False, 'Interrupted website configuration update rolled back.'


def read_site(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'site'}:
        raise ValueError('Select an ASDIG-managed website.')
    name = payload['site']
    rules_path, render = redirect_target(worker, name)
    path = SITES / name
    text = read_redirect_file(worker.a, path)
    saved, _, _ = inspect_redirects(worker.a, text or '')
    if text != render(saved is not None) or read_redirect_file(worker.a, rules_path) != saved:
        raise ValueError('Website configuration differs from the managed template.')
    row = inspect_file(path, worker.a, [MAX_FILE_BYTES])
    if row.get('redirect_revision') != redirect_revision(text, saved):
        raise ValueError('Website configuration changed during the read. Select it again.')
    return row


def website_log(worker, payload, directory, enable):
    if not isinstance(payload, dict) or set(payload) != {'site_kind', 'site_id', 'site_domain', 'log'} or payload['log'] not in ('access', 'error'):
        raise ValueError('Invalid website log request.')
    agent = worker.a
    diagnostics_path = Path('/usr/local/libexec/asdesk-agent/web_site_diagnostics.py')
    agent.trusted_chain(diagnostics_path)
    loader = importlib.util.spec_from_file_location('asdig_log_site_identity', diagnostics_path)
    diagnostics = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(diagnostics)
    site = diagnostics.selected_site(agent, {key: payload[key] for key in ('site_kind', 'site_id', 'site_domain')})
    kind, identifier, hostname = payload['site_kind'], payload['site_id'], site['domain']
    vhost = diagnostics.vhost_path(agent, SITES, kind, identifier, site['username'])
    if vhost.parent != SITES:
        raise ValueError('Unexpected managed virtual host directory.')

    path = agent.site_log_paths(kind, identifier, hostname)[payload['log']]
    current = read_redirect_file(agent, vhost)
    directives = agent.site_log_directives(kind, identifier, hostname)
    if not current or directives not in current or enable:
        rules, render = redirect_target(worker, vhost.name)
        saved, _, _ = inspect_redirects(agent, current or '')
        original = render(saved is not None)
        if current != original or read_redirect_file(agent, rules) != saved:
            raise ValueError('The virtual host differs from the managed template.')
        if not enable:
            raise ValueError('Enable per-site logging for this website first.')
        agent.trusted_chain(path.parent)
        if not path.parent.is_dir():
            raise ValueError('The per-site log directory has not been installed.')
        for log_path in agent.site_log_paths(kind, identifier, hostname).values():
            try:
                agent.create_file(log_path, '', 0o640)
            except FileExistsError:
                pass
            read_log_snapshot(agent, log_path)
            if command(['/usr/sbin/restorecon', str(log_path)])[0] != 0:
                raise ValueError('Could not restore the website log label.')
        updated = render(saved is not None, logs=True)
        if updated != current:
            if command(['/usr/sbin/nginx', '-t'])[0] != 0:
                raise ValueError('NGINX configuration must pass validation before enabling logging.')
            journal = {'site': vhost.name, 'rules': rules.name, 'old_site': current, 'new_site': updated,
                       'old_rules': saved, 'new_rules': saved}
            worker.save(directory / 'redirects-before.json', journal)
            try:
                redirect_state(worker, journal, 'new')
                worker.save(directory / 'redirects-committed.json', journal)
            except Exception:
                redirect_state(worker, journal, 'old')
                raise

    return read_log_snapshot(agent, path)


def read_log_snapshot(agent, path):
    limit = 16 * 1024
    agent.trusted_chain(path.parent)
    try:
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError:
        return {'text': '', 'truncated': False}
    with os.fdopen(descriptor, 'rb') as stream:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_nlink != 1 or info.st_mode & 0o027:
            raise ValueError('The log file failed the ownership or permissions check.')
        start = max(0, info.st_size - limit)
        if start:
            stream.seek(start)
        data = stream.read(limit)
    if start and b'\n' in data:
        data = data.partition(b'\n')[2]
    return {'text': data.decode('utf-8', errors='replace'), 'truncated': start > 0}


WEBMAIL_POLICY_NAME = 'website-webmail-policy.json'


def read_shortcut_policy(agent, shortcut):
    shortcut_settings(shortcut)
    if shortcut in PANEL_SHORTCUTS:
        return _read_shortcut_policy(agent, 'website-' + shortcut + '-policy.json')
    return read_webmail_policy(agent) if shortcut == 'mail' else _read_shortcut_policy(agent, 'website-webmail-lite-policy.json')


def save_shortcut_policy(agent, policy, shortcut):
    if shortcut in PANEL_SHORTCUTS:
        save_webmail_policy(agent, policy, 'website-' + shortcut + '-policy.json')
    elif shortcut == 'mail':
        save_webmail_policy(agent, policy)
    else:
        save_webmail_policy(agent, policy, 'website-webmail-lite-policy.json')


def read_webmail_policy(agent, filename=WEBMAIL_POLICY_NAME):
    return _read_shortcut_policy(agent, filename)


def _read_shortcut_policy(agent, filename):
    path = agent.STATE / filename
    agent.trusted_chain(path.parent)
    if not path.exists() and not path.is_symlink():
        return {'version': 1, 'enabled': False, 'requested_by': None, 'needs_reconcile': False}
    try:
        agent.root_owned(path, True)
    except FileNotFoundError:
        return {'version': 1, 'enabled': False, 'requested_by': None, 'needs_reconcile': False}
    if path.stat().st_size > 16384:
        raise ValueError('The global webmail policy requires administrator review.')
    value = json.loads(path.read_text())
    if not isinstance(value, dict) or value.get('version') != 1 or type(value.get('enabled')) is not bool:
        raise ValueError('Invalid global webmail policy.')
    actor = value.get('requested_by')
    if actor is not None and (type(actor) is not int or actor < 1):
        raise ValueError('Invalid global webmail policy administrator.')
    return value


def save_webmail_policy(agent, policy, filename=WEBMAIL_POLICY_NAME):
    path = agent.STATE / filename
    agent.trusted_chain(path.parent)
    if path.exists() or path.is_symlink():
        agent.root_owned(path, True)
    temporary = path.with_name('.webmail-policy-' + os.urandom(8).hex())
    try:
        agent.create_file(temporary, json.dumps(policy, sort_keys=True) + '\n', 0o600)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def webmail_candidates(agent):
    query = """SELECT JSON_OBJECT('kind','account','id',id,'name',primary_domain,'username',username,'root',document_root,'php',php_version,'ssl',ssl_status) FROM hosting_accounts WHERE status IN ('active','ssl_pending')
UNION ALL
SELECT JSON_OBJECT('kind','domain','id',d.id,'name',d.name,'root',d.document_root,'php',d.php_version,'ssl',d.ssl_status) FROM hosting_domains d JOIN hosting_accounts a ON a.id=d.hosting_account_id WHERE d.kind IN ('addon','subdomain') AND d.status IN ('active','ssl_pending','dns_pending') AND a.status IN ('active','ssl_pending')
ORDER BY 1"""
    rows = [json.loads(line) for line in agent.sql(query).splitlines() if line.strip()]
    for row in rows:
        if row.get('kind') not in ('account', 'domain') or type(row.get('id')) is not int or row['id'] < 1:
            raise ValueError('Invalid website inventory for global webmail.')
        if not isinstance(row.get('name'), str) or not re.fullmatch(DOMAIN_HOST_SITE, row['name'] + '.conf'):
            raise ValueError('Invalid hosted hostname for global webmail.')
    return rows


def webmail_candidates_revision(rows):
    return hashlib.sha256(json.dumps(rows, sort_keys=True).encode()).hexdigest()


def queue_webmail_defaults(agent, shortcut="mail"):
    """Discover newly ready sites through the existing root queue recovery timer."""
    policy = read_shortcut_policy(agent, shortcut)
    if not policy['enabled'] and not policy.get('needs_reconcile'):
        return False
    if int(policy.get('scan_after', 0)) > time.time():
        return False
    with agent.queue_lock('webmail default discovery', foreground=False) as acquired:
        if not acquired:
            return False
        policy = read_shortcut_policy(agent, shortcut)
        if not policy['enabled'] and not policy.get('needs_reconcile'):
            return False
        if agent.sql("SELECT 1 FROM server_settings_operations WHERE status IN ('queued','running') LIMIT 1"):
            return False
        actor = policy.get('requested_by')
        if type(actor) is not int or agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
            return False
        rows = webmail_candidates(agent)
        revision = webmail_candidates_revision(rows)
        now = int(time.time())
        policy['scan_after'] = now + 60
        due = policy.get('needs_reconcile') or revision != policy.get('candidate_revision') or now - int(policy.get('last_reconciled', 0)) >= 3600
        save_shortcut_policy(agent, policy, shortcut)
        if not due:
            return False
        payload = json.dumps({'enabled': int(policy['enabled']), 'automatic': True, **({'shortcut': shortcut} if shortcut != 'mail' else {})})
        agent.sql("INSERT INTO server_settings_operations (requested_by,action,status,stage,message,payload,created_at,updated_at) VALUES ("
                  + str(actor) + ",'web_mail_path_apply','queued','queued',"
                  + agent.sql_text(f'Checking hosted websites against the global /{shortcut} default.') + ','
                  + agent.sql_text(payload) + ',UTC_TIMESTAMP(),UTC_TIMESTAMP())')
        return True


def queue_whm_aliases(agent):
    """Reconcile WHM aliases after path defaults, using the existing service queue."""
    policy = read_shortcut_policy(agent, 'whm')
    if not policy.get('alias_enabled') or int(policy.get('alias_scan_after', 0)) > time.time():
        return False
    with agent.queue_lock('WHM alias discovery', foreground=False) as acquired:
        if not acquired or agent.sql("SELECT 1 FROM server_settings_operations WHERE status IN ('queued','running') LIMIT 1"):
            return False
        policy = read_shortcut_policy(agent, 'whm')
        if not policy.get('alias_enabled') or int(policy.get('alias_scan_after', 0)) > time.time():
            return False
        actor = policy.get('requested_by')
        if type(actor) is not int or agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
            return False
        revision = webmail_candidates_revision(webmail_candidates(agent))
        now = int(time.time())
        due = revision != policy.get('alias_revision') or now - int(policy.get('alias_checked_at', 0)) >= 3600
        policy['alias_scan_after'] = now + 60
        if not due:
            save_shortcut_policy(agent, policy, 'whm')
            return False
        target = policy.get('manage_target', '')
        if not re.fullmatch(r'https://manage\.[a-z0-9.-]+:2087', target):
            raise ValueError('WHM alias policy requires a trusted canonical Manage target.')
        email = agent.sql(f'SELECT email FROM users WHERE id={actor}')
        hostname = agent.run(['/usr/bin/hostnamectl', '--static'], 10).strip()
        payload = {'proxy_service': 'whm', 'expected_hostname': hostname, 'whm_target': target, 'email': email}
        agent.sql("INSERT INTO server_settings_operations (requested_by,action,status,stage,message,payload,created_at,updated_at) VALUES ("
                  + str(actor) + ",'service_proxy_apply','queued','queued',"
                  + agent.sql_text('Checking customer WHM aliases, DNS and HTTPS certificates.') + ','
                  + agent.sql_text(json.dumps(payload)) + ',UTC_TIMESTAMP(),UTC_TIMESTAMP())')
        policy.update(alias_revision=revision, alias_checked_at=now, alias_scan_after=now + 60)
        save_shortcut_policy(agent, policy, 'whm')
        return True


def apply_webmail_defaults(worker, payload, directory):
    if not isinstance(payload, dict) or 'enabled' not in payload or set(payload) - {'enabled', 'automatic', 'shortcut'}:
        raise ValueError('Invalid global webmail request.')
    if type(payload['enabled']) is not int or payload['enabled'] not in (0, 1) or ('automatic' in payload and payload['automatic'] is not True):
        raise ValueError('Choose whether the global /mail default is enabled.')
    shortcut = payload.get('shortcut', 'mail')
    explicit, inherited, _, _, _ = shortcut_settings(shortcut)
    policy = read_shortcut_policy(worker.a, shortcut)
    automatic = payload.get('automatic', False)
    if automatic and (bool(payload['enabled']) != policy['enabled'] or worker.operation['requested_by'] != policy.get('requested_by')):
        return {'shortcut': shortcut, 'message': f'Automatic /{shortcut} refresh skipped because the global policy changed.', 'rows': [], 'counts': {}}
    require_running_nginx()
    if not automatic:
        worker.save(directory / 'webmail-policy-before.json', policy)
        policy.update(enabled=bool(payload['enabled']), requested_by=worker.operation['requested_by'], needs_reconcile=True, cursor=0, processing_revision='', summary={}, skipped=[])
        save_shortcut_policy(worker.a, policy, shortcut)
    rows = webmail_candidates(worker.a)
    revision = webmail_candidates_revision(rows)
    if policy.get('processing_revision') != revision:
        policy.update(cursor=0, summary={}, skipped=[], processing_revision=revision)
    start = int(policy.get('cursor', 0))
    deadline = time.monotonic() + 120
    results = []
    original_action = worker.operation['action']
    try:
        for index, row in enumerate(rows[start:start + 50], start):
            worker.operation['action'] = original_action
            worker.progress('validating', f'Checking /{shortcut} for {row["name"]} ({index + 1}/{len(rows)}).')
            report = {'domain': row['name']}
            try:
                name = (worker.a.account_site_file(row['id'], row['username']) if row['kind'] == 'account' else worker.a.domain_site_file(row['id'])).name
                rules_path, render = redirect_target(worker, name)
                old_site = read_redirect_file(worker.a, SITES / name)
                if not old_site:
                    raise ValueError('The managed website configuration is missing.')
                old_rules, _, overrides = inspect_redirects(worker.a, old_site)
                if explicit in overrides:
                    report.update(status='override', reason='Per-domain ' + ('Enabled' if overrides[explicit] else 'Disabled') + ' override retained.')
                else:
                    overrides.pop(inherited, None)
                    child = directory / f'site-{index + 1}'
                    child.mkdir(mode=0o700)
                    worker.operation['action'] = 'web_host_apply'
                    public_overrides = {key: value for key, value in overrides.items() if not key.startswith('_')}
                    message = apply_redirects(worker, {'site': name, 'revision': redirect_revision(old_site, old_rules), 'overrides': public_overrides}, child)
                    status = 'skipped' if shortcut in PANEL_SHORTCUTS and '/' + shortcut + ':' in message else ('unchanged' if 'unchanged' in message else 'updated')
                    report.update(status=status, reason=message)
            except Exception as error:
                print(f'Global /{shortcut} {row["name"]}: {error}', file=sys.stderr, flush=True)
                report.update(status='skipped', reason=str(error)[:300] if isinstance(error, ValueError) else 'Managed website could not be verified. See the root worker journal.')
                if 'rollback needs manual recovery' in str(error).lower():
                    raise
                require_running_nginx()
            results.append(report)
            path = directory / 'webmail-report.jsonl'
            worker.a.trusted_chain(directory)
            if path.exists() or path.is_symlink():
                worker.a.root_owned(path, True)
            descriptor = os.open(path, os.O_CREAT | os.O_APPEND | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
            with os.fdopen(descriptor, 'w') as stream:
                stream.write(json.dumps(report) + '\n')
                stream.flush()
                os.fsync(stream.fileno())
            summary = policy.setdefault('summary', {})
            summary[report['status']] = int(summary.get(report['status'], 0)) + 1
            if report['status'] == 'skipped' and len(policy.setdefault('skipped', [])) < 10:
                policy['skipped'].append({**report, 'reason': report['reason'][:180]})
            policy.update(cursor=index + 1, needs_reconcile=True)
            save_shortcut_policy(worker.a, policy, shortcut)
            if time.monotonic() >= deadline or worker.a.foreground_waiting():
                break
    finally:
        worker.operation['action'] = original_action
    remaining = max(0, len(rows) - int(policy.get('cursor', 0)))
    if remaining:
        policy.update(needs_reconcile=True, scan_after=int(time.time()) + 10)
    else:
        policy.update(candidate_revision=revision, last_reconciled=int(time.time()), scan_after=int(time.time()) + 60, needs_reconcile=False, cursor=0, processing_revision='')
    save_shortcut_policy(worker.a, policy, shortcut)
    counts = {status: int(policy.get('summary', {}).get(status, 0)) for status in ('updated', 'unchanged', 'override', 'skipped')}
    message = f'Global /{shortcut} default {"enabled" if policy["enabled"] else "disabled"}. {counts["updated"]} updated; {counts["unchanged"]} unchanged; {counts["override"]} per-domain overrides retained; {counts["skipped"]} skipped.'
    message += f' {remaining} domains remain and will continue automatically.' if remaining else ' New HTTPS-ready domains are checked automatically.'
    reports = {row['domain']: row for row in [*policy.get('skipped', []), *results]}
    ordered = sorted(reports.values(), key=lambda row: (row['status'] != 'skipped', row['domain']))
    return {'shortcut': shortcut, 'message': message, 'enabled': policy['enabled'], 'counts': counts, 'rows': ordered[:50], 'total': len(rows), 'remaining': remaining, 'truncated': len(rows) > len(ordered[:50])}


def recover_webmail_defaults(worker, directory):
    for child in sorted(directory.glob('site-*')):
        if not re.fullmatch(r'site-[1-9][0-9]*', child.name):
            raise ValueError('Unexpected global webmail recovery directory.')
        worker.a.trusted_chain(child)
        recover_redirects(worker, child)
    return False, 'Global website shortcut update was interrupted. Completed sites were retained and unfinished writes reconciled. The saved default will be retried automatically.'
