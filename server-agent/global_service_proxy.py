"""Apply independent white-label Manage and Mail proxies for hosted customer domains."""
import base64
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import socket
import sys
import time
from urllib.parse import urlsplit
from types import SimpleNamespace

CONFIG = Path('/etc/nginx/conf.d/asdesk-global-service-proxy.conf')
ACME_ROOT = '/var/www/asdesk-acme'
MARKER = '# ASDIG global service proxies v1'
# Request certificates only for Manage aliases, independently of website and mail DNS.
MAX_DOMAINS_PER_CERTIFICATE = 30


def valid_hostname(value):
    pattern = r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]'
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(pattern, value.lower()):
        raise ValueError('A service target or customer domain is not a valid public hostname.')
    return value.lower()


def parse_target(value, kind):
    try:
        parsed = urlsplit(value)
        port = parsed.port
    except (TypeError, ValueError):
        raise ValueError(f'Invalid canonical {kind} URL.') from None
    if parsed.scheme != 'https' or parsed.username or parsed.password or parsed.query or parsed.fragment or parsed.path not in ('', '/'):
        raise ValueError(f'Canonical {kind} URL must be HTTPS and contain only a hostname and optional port.')
    host = valid_hostname(parsed.hostname)
    port = port or (2087 if kind in ('Manage', 'WHM', 'cPanel') else 443)
    if not 1 <= port <= 65535:
        raise ValueError(f'Invalid canonical {kind} service port.')
    if kind in ('Manage', 'WHM', 'cPanel') and port != 2087:
        raise ValueError('Canonical Manage service must use HTTPS port 2087.')
    if kind in ('Mail', 'Webmail') and port != 443:
        raise ValueError('Canonical Mail service must use HTTPS port 443.')
    return {'host': host, 'port': port}


def resolve_addresses(host):
    try:
        return {str(ipaddress.ip_address(row[4][0])) for row in socket.getaddrinfo(host, None, type=socket.SOCK_STREAM)}
    except (OSError, ValueError):
        return set()


def local_addresses(worker):
    address = ipaddress.ip_address(worker.configuration['server_ip'])
    if address.version != 4 or not address.is_global:
        raise ValueError('Global service proxy requires the configured public IPv4 address.')
    return {str(address)}


def require_public_dns(worker, hostname):
    """Refuse certificate issuance until every public address targets this server."""
    addresses = set()
    for record_type in ('A', 'AAAA'):
        output = worker.a.run(['/usr/bin/dig', '@1.1.1.1', hostname + '.', record_type,
                               '+time=2', '+tries=1', '+noall', '+comments', '+answer'], 8)
        if not re.search(r'(?m)^;; ->>HEADER<<- .*status: NOERROR,', output):
            raise ValueError('Public DNS for ' + hostname + ' is not ready for SSL issuance.')
        for line in output.splitlines():
            fields = line.split()
            if len(fields) == 5 and fields[2:4] == ['IN', record_type]:
                addresses.add(str(ipaddress.ip_address(fields[4])))
    expected = local_addresses(worker)
    if addresses != expected:
        raise ValueError('Public DNS for ' + hostname + ' must resolve only to this server before SSL issuance.')


def customer_domains(worker):
    query = """SELECT JSON_OBJECT('domain',LOWER(primary_domain),'account_id',id) FROM hosting_accounts WHERE status IN ('active','ssl_pending')
UNION
SELECT JSON_OBJECT('domain',LOWER(d.name),'account_id',d.hosting_account_id) FROM hosting_domains d JOIN hosting_accounts a ON a.id=d.hosting_account_id WHERE d.status IN ('active','ssl_pending') AND a.status IN ('active','ssl_pending') AND d.kind IN ('addon','subdomain')
ORDER BY 1"""
    rows = []
    for line in worker.a.sql(query).splitlines():
        try:
            item = json.loads(line)
            domain = valid_hostname(item['domain'])
            rows.append({'domain': domain, 'account_id': int(item['account_id'])})
        except (KeyError, TypeError, ValueError, json.JSONDecodeError):
            continue
    return sorted({row['domain']: row for row in rows}.values(), key=lambda row: row['domain'])


def reserved_domain_names(worker):
    query = """SELECT LOWER(primary_domain) FROM hosting_accounts WHERE status NOT IN ('deleted','failed')
UNION
SELECT LOWER(name) FROM hosting_domains WHERE status NOT IN ('deleted','failed')"""
    names = set()
    for line in worker.a.sql(query).splitlines():
        try:
            names.add(valid_hostname(line.strip()))
        except ValueError:
            continue
    return names


def cert_name(domains, service='manage'):
    names = [aliases(domain)[service] for domain in domains]
    fingerprint = hashlib.sha256('\n'.join(sorted(names)).encode('ascii')).hexdigest()[:20]
    return f'asdig-global-{service}-v1-' + fingerprint


def aliases(domain):
    return {'manage': 'manage.' + domain, 'mail': 'mail.' + domain, 'webmail': 'webmail.' + domain, 'whm': 'whm.' + domain, 'cpanel': 'cpanel.' + domain}


def acme_server():
    return f'''server {{
    listen 80;
    server_name manage.* mail.* webmail.* whm.* cpanel.*;
    location ^~ /.well-known/acme-challenge/ {{
        root {ACME_ROOT};
        default_type text/plain;
        try_files $uri =404;
    }}
    location / {{ return 404; }}
}}
'''


def ensure_acme(configuration):
    """Upgrade our old wildcard challenge block without duplicate server names."""
    current = acme_server()
    if current in configuration:
        return configuration
    for names in ('manage.* mail.* webmail.* whm.*;', 'manage.* mail.* webmail.*;'):
        legacy = current.replace('manage.* mail.* webmail.* whm.* cpanel.*;', names)
        if legacy in configuration:
            return configuration.replace(legacy, current, 1)
    return configuration + current


def mail_title_branding():
    """Keep the product suffix branded when SOGo updates the browser title."""
    return r'''<script id="asdig-space-title">(function(){"use strict";var title=document.querySelector("head > title");if(!title)return;function brand(value){var parts=value.split("|"),last=parts.length-1;if(parts[last].trim()==="SOGo")parts[last]=parts[last].replace("SOGo","ASDIG Space");return parts.join("|");}function update(){var next=brand(document.title);if(next!==document.title)document.title=next;var base=title.getAttribute("sg-default");if(base&&brand(base)!==base)title.setAttribute("sg-default",brand(base));}update();new MutationObserver(update).observe(title,{childList:true,characterData:true,subtree:true});})();</script>'''


def mail_favicon_branding():
    """Reuse the panel's blue A mark without fetching a cross-origin asset."""
    svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#2453e9"/><text x="32" y="45" text-anchor="middle" font-family="Arial,sans-serif" font-weight="700" font-size="44" fill="white">A</text></svg>'
    icon = 'data:image/svg+xml;base64,' + base64.b64encode(svg.encode('ascii')).decode('ascii')
    return '<script id="asdig-space-favicon">(function(){"use strict";var icons=document.querySelectorAll("head link[rel~=icon]");if(!icons.length){var icon=document.createElement("link");icon.rel="icon";document.head.appendChild(icon);icons=[icon];}icons.forEach(function(icon){icon.type="image/svg+xml";icon.href="' + icon + '";});})();</script>'


def mail_root_locations(upstream):
    """Expose login at / and authenticated SOGo routes at /space/."""
    upstream = upstream or {"host": "$host"}
    directives = f'''        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header x-webobjects-server-name $host;
        proxy_set_header x-webobjects-server-port 443;
        proxy_set_header x-webobjects-server-url https://$host;
        proxy_set_header x-webobjects-remote-host $remote_addr;
        proxy_set_header x-webobjects-server-protocol HTTP/1.0;
        proxy_set_header Accept-Encoding "";
        proxy_redirect ~^https?://[^/]+/(?:(?:SOGo/)?so|space)/?(\\?.*)?$ /$1;
        proxy_redirect ~^/(?:(?:SOGo/)?so|space)/?(\\?.*)?$ /$1;
        proxy_redirect ~^https?://[^/]+/(?:SOGo/)?so/(.*)$ /space/$1;
        proxy_redirect ~^/(?:SOGo/)?so/(.*)$ /space/$1;
        proxy_redirect ~^https?://[^/]+/SOGo/(.*)$ /$1;
        proxy_redirect ~^/SOGo/(.*)$ /$1;
        proxy_redirect https://{upstream['host']}/ https://$host/;
        proxy_cookie_domain {upstream['host']} $host;
        proxy_cookie_path ~^/(?:(?:SOGo/)?so|space)/?$ /;
        proxy_cookie_path ~^/(?:SOGo/)?so/(.*) /space/$1;
        proxy_cookie_path ~^/SOGo(?:/|$)(.*) /$1;
        sub_filter_once off;
        sub_filter '/SOGo/so/' '/space/';
        sub_filter '/SOGo/' '/';
        sub_filter '</head>' '<link rel="stylesheet" href="/SOGo.woa/WebServerResources/css/asdig-interface.css">{mail_title_branding()}{mail_favicon_branding()}</head>';
        proxy_read_timeout 3600s;
        proxy_buffering off;
'''
    return '''    # ASDIG SOGo root URLs v4
    location = /space { return 308 /$is_args$args; }
    location = /space/ { return 308 /$is_args$args; }
    location = /so { return 308 /$is_args$args; }
    location = /so/ { return 308 /$is_args$args; }
    location = /SOGo/so { return 308 /$is_args$args; }
    location = /SOGo/so/ { return 308 /$is_args$args; }
    location = /SOGo { return 308 /$is_args$args; }
    location ^~ /SOGo.woa/WebServerResources/ {
        alias /usr/lib64/GNUstep/SOGo/WebServerResources/;
        sub_filter_types application/javascript text/javascript;
        sub_filter_once off;
        sub_filter '/SOGo/so/' '/space/';
        sub_filter '/SOGo/' '/';
    }
    location ^~ /so/ {
        if ($request_uri ~ ^/so/(.*)$) { return 308 /space/$1; }
    }
    location ^~ /SOGo/so/ {
        if ($request_uri ~ ^/SOGo/so/(.*)$) { return 308 /space/$1; }
    }
    location ^~ /space/ {
        proxy_pass http://127.0.0.1:20000/SOGo/so/;
''' + directives + '''    }
    location ^~ /SOGo/ {
        proxy_pass http://127.0.0.1:20000;
''' + directives + '''    }
    location = / {
        proxy_pass http://127.0.0.1:20000/SOGo/so/;
''' + directives + '''    }
    location / {
        proxy_pass http://127.0.0.1:20000/SOGo/;
''' + directives + '''    }
'''


def proxy_server(name, upstream, certificate, *, mail=False):
    if mail:
        return f'''server {{
    listen 80;
    server_name {name};
    location ^~ /.well-known/acme-challenge/ {{ root {ACME_ROOT}; }}
    location / {{ return 301 https://$host$request_uri; }}
}}
server {{
    listen 443 ssl;
    server_name {name};
    ssl_certificate /etc/letsencrypt/live/{certificate}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{certificate}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 128m;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
{mail_root_locations(upstream)}}}
'''
    path_redirect = '    location = / { return 302 /SOGo/; }\n    location = /SOGo { return 301 /SOGo/; }\n' if mail else ''
    if not mail:
        landing_proxy = f"""        proxy_pass https://127.0.0.1:2083/login;
        proxy_set_header Host {upstream['host']};
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Port 443;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_ssl_server_name on;
        proxy_ssl_name {upstream['host']};
        proxy_ssl_verify on;
        proxy_ssl_verify_depth 3;
        proxy_ssl_trusted_certificate /etc/pki/tls/certs/ca-bundle.crt;
        proxy_redirect off;
"""
        path_redirect = '    location = / {\n' + landing_proxy + '    }\n    location = /login {\n' + landing_proxy + '    }\n'
    static_assets = '''    location ^~ /SOGo.woa/WebServerResources/ {
        alias /usr/lib64/GNUstep/SOGo/WebServerResources/;
    }
''' if mail else ''
    proxy_pass = 'http://127.0.0.1:20000' if mail else 'https://127.0.0.1:2087'
    host_header = '$host' if mail else upstream['host']
    proxy_identity = f'''        proxy_set_header x-webobjects-server-name $host;
        proxy_set_header x-webobjects-server-port 443;
        proxy_set_header x-webobjects-server-url https://$host;
        proxy_set_header x-webobjects-remote-host $remote_addr;
        proxy_set_header x-webobjects-server-protocol HTTP/1.0;
''' if mail else ''
    proxy_tls = '' if mail else f'''        proxy_ssl_server_name on;
        proxy_ssl_name {upstream['host']};
        proxy_ssl_verify on;
        proxy_ssl_trusted_certificate /etc/pki/tls/certs/ca-bundle.crt;
        proxy_ssl_verify_depth 3;
        proxy_redirect https://{upstream['host']}:2083/ https://$host:2083/;
        proxy_redirect http://{upstream['host']}:2083/ https://$host:2083/;
        proxy_redirect https://{upstream['host']}:{upstream['port']}/ https://$host:2083/;
        proxy_redirect http://{upstream['host']}:{upstream['port']}/ https://$host:2083/;
        proxy_redirect https://{upstream['host']}/ https://$host:2083/;
        proxy_redirect http://{upstream['host']}/ https://$host:2083/;
        proxy_cookie_domain {upstream['host']} $host;
'''
    if mail and upstream:
        proxy_tls = f'''        proxy_redirect https://{upstream['host']}/ https://$host/;
        proxy_redirect https://{upstream['host']}:443/ https://$host/;
        proxy_redirect http://{upstream['host']}/ https://$host/;
        proxy_cookie_domain {upstream['host']} $host;
        proxy_set_header Accept-Encoding "";
        sub_filter_once on;
        sub_filter '</head>' '<link rel="stylesheet" href="/SOGo.woa/WebServerResources/css/asdig-interface.css"></head>';
'''
    return f'''server {{
    listen 80;
    server_name {name};
    location ^~ /.well-known/acme-challenge/ {{
        root {ACME_ROOT};
        default_type text/plain;
        try_files $uri =404;
    }}
    location / {{ return 301 https://$host$request_uri; }}
}}
server {{
    listen 443 ssl;
    server_name {name};
    ssl_certificate /etc/letsencrypt/live/{certificate}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{certificate}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 128m;
{path_redirect}{static_assets}    location / {{
        proxy_pass {proxy_pass};
        proxy_http_version 1.1;
        proxy_set_header Host {host_header};
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Port 443;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 3600s;
        proxy_buffering off;
{proxy_identity}{proxy_tls}        proxy_set_header X-Content-Type-Options nosniff;
    }}
}}
'''


def upgrade_mail_servers(configuration, canonical_host):
    """Upgrade only managed SOGo TLS blocks, preserving all other services."""
    canonical_host = valid_hostname(canonical_host)
    count = 0

    def replace(match):
        nonlocal count
        block = match[0]
        names = re.search(r'\bserver_name\s+([^;]+);', block)
        certificate = re.search(r'ssl_certificate\s+/etc/letsencrypt/live/([A-Za-z0-9_.-]+)/fullchain.pem;', block)
        if not names or not certificate or 'proxy_pass http://127.0.0.1:20000' not in block:
            return block
        if not all(name.startswith('mail.') and valid_hostname(name) for name in names[1].split()):
            raise ValueError('Unexpected customer Mail server name.')
        count += len(names[1].split())
        rendered = proxy_server(names[1], {'host': canonical_host, 'port': 443}, certificate[1], mail=True)
        return 'server {\n' + rendered.split('\nserver {\n', 1)[1].rstrip('\n')

    updated = re.sub(r'(?ms)^server \{\n.*?^\}', replace, configuration)
    return updated, count


def upgrade_manage_login_servers(configuration, canonical_host):
    """Update customer Manage entrypoints without touching mail or port proxies."""
    count = 0

    def replace(match):
        nonlocal count
        block = match[0]
        names = re.search(r'\bserver_name\s+([^;]+);', block)
        certificate = re.search(r'ssl_certificate\s+/etc/letsencrypt/live/([A-Za-z0-9_.-]+)/fullchain.pem;', block)
        if not names or not certificate or '    listen 443 ssl;' not in block:
            return block
        if not all(name.startswith('manage.') and valid_hostname(name) for name in names[1].split()):
            return block
        if canonical_host in names[1].split() or 'proxy_pass https://127.0.0.1:2087;' not in block:
            return block
        count += len(names[1].split())
        rendered = proxy_server(names[1], {'host': canonical_host, 'port': 2087}, certificate[1])
        return 'server {\n' + rendered.split('\nserver {\n', 1)[1].rstrip('\n')

    return re.sub(r'(?ms)^server \{\n.*?^\}', replace, configuration), count


def panel_port_server(name, upstream, certificate, port):
    """Keep each panel service on its matching customer HTTPS port."""
    if port not in (2083, 2087):
        raise ValueError('Customer panel proxies only support ports 2083 and 2087.')
    return f'''server {{
    listen {port} ssl;
    error_page 497 =302 https://$host:$server_port$request_uri;
    server_name {name};
    ssl_certificate /etc/letsencrypt/live/{certificate}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{certificate}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 128m;
    location / {{
        proxy_pass https://127.0.0.1:{port};
        proxy_http_version 1.1;
        proxy_set_header Host {upstream['host']};
        proxy_set_header X-Forwarded-Host $host:$server_port;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Port {port};
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 3600s;
        proxy_buffering off;
        proxy_ssl_server_name on;
        proxy_ssl_name {upstream['host']};
        proxy_ssl_verify on;
        proxy_ssl_trusted_certificate /etc/pki/tls/certs/ca-bundle.crt;
        proxy_ssl_verify_depth 3;
        proxy_redirect https://{upstream['host']}:2083/ https://$host:2083/;
        proxy_redirect http://{upstream['host']}:2083/ https://$host:2083/;
        proxy_redirect https://{upstream['host']}:2087/ https://$host:2087/;
        proxy_redirect http://{upstream['host']}:2087/ https://$host:2087/;
        proxy_redirect https://{upstream['host']}/ https://$host:$server_port/;
        proxy_redirect http://{upstream['host']}/ https://$host:$server_port/;
        proxy_cookie_domain {upstream['host']} $host;
    }}
}}
'''


def webmail_server(name, upstream, certificate):
    """Use canonical TLS and Host routing, preserving customer-facing URLs."""
    host = valid_hostname(upstream['host'])
    return f'''server {{
    listen 80;
    server_name {name};
    location ^~ /.well-known/acme-challenge/ {{ root {ACME_ROOT}; }}
    location / {{ return 301 https://$host$request_uri; }}
}}
server {{
    listen 443 ssl;
    server_name {name};
    ssl_certificate /etc/letsencrypt/live/{certificate}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{certificate}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 30m;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    location / {{
        proxy_pass https://127.0.0.1:443;
        proxy_set_header Host {host};
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Port 443;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_ssl_server_name on;
        proxy_ssl_name {host};
        proxy_ssl_verify on;
        proxy_ssl_trusted_certificate /etc/pki/tls/certs/ca-bundle.crt;
        proxy_ssl_verify_depth 3;
        proxy_redirect https://{host}/ https://$host/;
        proxy_redirect https://{host}:443/ https://$host/;
        proxy_redirect http://{host}/ https://$host/;
        proxy_cookie_domain {host} $host;
        proxy_set_header Accept-Encoding "";
        sub_filter_once off;
        sub_filter 'https://{host}/' 'https://$host/';
        proxy_read_timeout 120s;
    }}
}}
'''


def preserved_auxiliary_servers(before, service='manage'):
    """Retain the other service and legacy apex proxies from the generated format."""
    blocks = re.findall(r'^server \{\n.*?^\}\n', before or '', re.MULTILINE | re.DOTALL)
    preserved = []
    for block in blocks:
        match = re.search(r'^    server_name ([a-z0-9.-]+);$', block, re.MULTILINE)
        if not match:
            continue
        name = match.group(1)
        prefix = {'manage': 'manage.', 'mail': 'mail.', 'webmail': 'webmail.', 'whm': 'whm.', 'cpanel': 'cpanel.'}[service]
        legacy_manage = service == 'manage' and not name.startswith(('manage.', 'mail.', 'webmail.')) and '    listen 2083 ssl;' in block
        if not name.startswith(prefix) or legacy_manage:
            preserved.append(block)
    return ''.join(preserved)


AUTO_POLICY = 'service-proxy-automation.json'
SERVICE_LABELS = {'manage': 'Manage', 'mail': 'Mail', 'webmail': 'Webmail', 'cpanel': 'cPanel'}


def read_automation(agent):
    path = agent.STATE / AUTO_POLICY
    if not path.exists() and not path.is_symlink():
        return {'version': 1, 'requested_by': None, 'services': {}}
    agent.root_owned(path, True)
    if path.stat().st_size > 32768:
        raise ValueError('Service proxy automation policy needs review.')
    value = json.loads(path.read_text())
    if not isinstance(value, dict) or value.get('version') != 1 or not isinstance(value.get('services'), dict):
        raise ValueError('Invalid service proxy automation policy.')
    return value


def save_automation(agent, policy):
    path = agent.STATE / AUTO_POLICY
    agent.trusted_chain(path.parent)
    if path.exists() or path.is_symlink():
        agent.root_owned(path, True)
    temporary = path.with_name('.service-automation-' + os.urandom(8).hex())
    try:
        agent.create_file(temporary, json.dumps(policy, sort_keys=True) + '\n', 0o600)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def queue_automatic(agent):
    """Discover inventory changes and retry pending DNS/certificates every five minutes."""
    with agent.queue_lock('service proxy discovery', foreground=False) as acquired:
        if not acquired or agent.sql("SELECT 1 FROM server_settings_operations WHERE status IN ('queued','running') LIMIT 1"):
            return False
        policy = read_automation(agent)
        actor = policy.get('requested_by')
        if type(actor) is not int or agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
            return False
        rows = customer_domains(SimpleNamespace(a=agent))
        revision = hashlib.sha256(json.dumps(rows, sort_keys=True).encode()).hexdigest()
        now = int(time.time())
        for service, label in SERVICE_LABELS.items():
            options = policy['services'].get(service, {})
            if not options.get('enabled') or int(options.get('scan_after', 0)) > now:
                continue
            changed = options.get('candidate_revision') != revision
            if not changed:
                if options.get('pending') and now < int(options.get('retry_after', 0)):
                    continue
                if not options.get('pending') and now - int(options.get('last_attempt', 0)) < 3600:
                    continue
            parse_target(options.get('target'), label)
            hostname = agent.run(['/usr/bin/hostnamectl', '--static'], 10).strip()
            payload = {'automatic': True, 'proxy_service': service, 'expected_hostname': hostname,
                       service + '_target': options['target'], 'email': options['email']}
            agent.sql("INSERT INTO server_settings_operations (requested_by,action,status,stage,message,payload,created_at,updated_at) VALUES ("
                      + str(actor) + ",'service_proxy_apply','queued','queued',"
                      + agent.sql_text('Automatically checking new customer ' + label + ' DNS and HTTPS.') + ','
                      + agent.sql_text(json.dumps(payload)) + ',UTC_TIMESTAMP(),UTC_TIMESTAMP())')
            options.update(candidate_revision=revision, scan_after=now + 60, retry_after=now + 300, last_attempt=now, pending=True)
            save_automation(agent, policy)
            return True
        return False


def automation_finished(worker, service, pending):
    policy = read_automation(worker.a)
    options = policy.get('services', {}).get(service)
    if options is not None:
        options.update(pending=bool(pending), scan_after=int(time.time()) + 60, retry_after=int(time.time()) + 300)
        save_automation(worker.a, policy)


def unmanaged_service_names(agent, service):
    loaded = agent.run(['/usr/sbin/nginx', '-T'], 30)
    names = set()
    sections = re.split(r'(?m)^# configuration file (.+):\n', loaded)
    for index in range(1, len(sections), 2):
        if sections[index] == str(CONFIG):
            continue
        for value in re.findall(r'\bserver_name\s+([^;]+);', sections[index + 1]):
            for token in value.split():
                name = token.lower().strip("\"'")
                if name.startswith(service + '.') and re.fullmatch(r'[a-z0-9.-]+', name):
                    names.add(name)
                elif re.fullmatch(r'\*?\.[a-z0-9.-]+', name):
                    names.add(name)
    return names


def configured_service_names(configuration, service):
    return {name for value in re.findall(r'\bserver_name\s+([^;]+);', configuration or '') for name in value.split() if name.startswith(service + '.')}


def apply_automatic_certificates(worker, payload, directory, service, target, before, eligible, skipped):
    """Add up to ten newly ready hosts; keep all previously working server blocks."""
    agent = worker.a
    if not eligible:
        automation_finished(worker, service, bool(skipped))
        result = {'proxy_service': service, 'enabled_domains': [], 'skipped_domains': skipped,
                  'message': 'Automatic ' + service + ' check complete. Working proxies retained; ' + str(len(skipped)) + ' pending or conflicting hostname(s). Pending checks retry automatically.'}
        return result, result['message']
    worker.save(directory / 'service-proxy-before.json', {'text': before})
    text = before or MARKER + '\n' + acme_server()
    pending = len(eligible) > 10
    added = []
    try:
        text = ensure_acme(text)
        write_config(agent, text)
        reload_nginx(agent)
        for row in eligible[:10]:
            domain = row['domain']
            hostname = aliases(domain)[service]
            certificate = cert_name([domain], service)
            worker.progress('certificate', 'Checking HTTPS for ' + hostname + '.')
            try:
                require_public_dns(worker, hostname)
                agent.run(['/usr/bin/certbot', 'certonly', '--webroot', '-w', ACME_ROOT, '--cert-name', certificate,
                           '-d', hostname, '--email', payload['email'], '--agree-tos', '--non-interactive', '--keep-until-expiring',
                           '--deploy-hook', '/usr/sbin/nginx -t && /usr/bin/systemctl reload nginx'], 150)
            except Exception as error:
                print('Automatic certificate for ' + hostname + ': ' + str(error), file=sys.stderr, flush=True)
                skipped.append({'domain': domain, 'hostname': hostname, 'reason': 'Certificate issuance failed; it will retry automatically.'})
                continue
            generated = render([domain], target, {domain: certificate}, None, service)
            text += generated[len(MARKER + '\n' + acme_server()):]
            added.append(domain)
        worker.progress('apply', 'Adding newly certified customer proxies while retaining existing services.')
        write_config(agent, text)
        reload_nginx(agent)
        worker.progress('verification', 'Checking new customer HTTPS endpoints.')
        for domain in added:
            hostname = aliases(domain)[service]
            for port in ((443, 2083, 2087) if service == 'manage' else ((443, 2083) if service == 'cpanel' else (443,))):
                deadline = time.monotonic() + 20
                while True:
                    try:
                        agent.run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
                                   '--resolve', f'{hostname}:{port}:127.0.0.1', f'https://{hostname}:{port}/', '-o', '/dev/null'], 8)
                        break
                    except Exception:
                        if time.monotonic() >= deadline:
                            raise ValueError('New customer HTTPS proxy did not pass verification: ' + hostname)
                        time.sleep(0.5)
    except Exception:
        recover(worker, directory)
        raise
    automation_finished(worker, service, pending or bool(skipped))
    if added:
        # Proxy readiness can unblock website entry points before the hourly rescan.
        for name in ('cpanel', 'panel', 'cwp', 'whm'):
            path = agent.STATE / ('website-' + name + '-policy.json')
            if path.exists():
                agent.root_owned(path, True)
                policy = json.loads(path.read_text())
                policy.update(needs_reconcile=True, scan_after=0)
                if name == 'whm' and service == 'manage':
                    policy.update(alias_revision='', alias_scan_after=0)
                temporary = path.with_name('.proxy-ready-' + os.urandom(8).hex())
                try:
                    agent.create_file(temporary, json.dumps(policy) + '\n', 0o600)
                    os.replace(temporary, path)
                finally:
                    temporary.unlink(missing_ok=True)
    result = {'proxy_service': service, 'enabled_domains': added, 'skipped_domains': skipped,
              'message': f'Automatic {service} setup: {len(added)} added; {len(skipped)} pending or conflicting. Working proxies were retained; pending checks retry automatically.'}
    return result, result['message']


def unmanaged_whm_names(agent):
    """Never claim a WHM hostname configured outside the ASDIG proxy file."""
    loaded = agent.run(['/usr/sbin/nginx', '-T'], 30)
    names = set()
    sections = re.split(r'(?m)^# configuration file (.+):\n', loaded)
    for index in range(1, len(sections), 2):
        if sections[index] == str(CONFIG):
            continue
        for value in re.findall(r'\bserver_name\s+([^;]+);', sections[index + 1]):
            names.update(name for name in value.split() if re.fullmatch(r'whm\.[a-z0-9.-]+', name))
    return names


def panel_alias_server(domain, certificate, service):
    """Familiar entry aliases redirect to the customer's corresponding Manage login."""
    if service not in ('whm', 'cpanel'):
        raise ValueError('Invalid panel entry alias.')
    domain = valid_hostname(domain)
    login_port, login_path = (2087, '/admin/login') if service == 'whm' else (2083, '/client/login')
    target = 'https://manage.' + domain + ':' + str(login_port) + login_path
    text = f"""server {{
    listen 80;
    server_name {service}.{domain};
    location ^~ /.well-known/acme-challenge/ {{
        root {ACME_ROOT};
        default_type text/plain;
        try_files $uri =404;
    }}
    location / {{ return 302 {target}; }}
}}
"""
    for port in (443, login_port):
        text += f"""server {{
    listen {port} ssl;
    server_name {service}.{domain};
    ssl_certificate /etc/letsencrypt/live/{certificate}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{certificate}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    location / {{ return 302 {target}; }}
}}
"""
    return text


def whm_server(domain, certificate):
    return panel_alias_server(domain, certificate, 'whm')


def cpanel_server(domain, certificate):
    return panel_alias_server(domain, certificate, 'cpanel')


def render(domains, manage, certificates, before=None, service='manage'):
    text = MARKER + '\n' + acme_server() + preserved_auxiliary_servers(before, service)
    for domain in domains:
        name = aliases(domain)[service]
        if name == manage['host']:
            continue
        certificate = certificates[domain]
        if service == 'cpanel':
            text += cpanel_server(domain, certificate)
        elif service == 'whm':
            text += whm_server(domain, certificate)
        elif service == 'webmail':
            text += webmail_server(name, manage, certificate)
        elif service == 'mail':
            text += proxy_server(name, manage, certificate, mail=True)
        else:
            text += proxy_server(name, manage, certificate)
            for port in (2083, 2087):
                text += panel_port_server(name, manage, certificate, port)
    return text


def write_config(agent, text):
    agent.trusted_chain(CONFIG.parent)
    temporary = CONFIG.with_name('.' + CONFIG.name + '-' + os.urandom(8).hex())
    agent.create_file(temporary, text, 0o640)
    os.replace(str(temporary), str(CONFIG))


def read_config(agent):
    if not CONFIG.exists() and not CONFIG.is_symlink():
        return None
    agent.trusted_chain(CONFIG)
    agent.root_owned(CONFIG)
    text = CONFIG.read_text()
    if not text.startswith(MARKER):
        raise ValueError('A file already uses the global service proxy path. Review it before applying ASDIG rules.')
    return text


def reload_nginx(agent):
    agent.run(['/usr/sbin/nginx', '-t'])
    agent.run(['/usr/bin/systemctl', 'reload', 'nginx'])


def recover(worker, directory):
    agent = worker.a
    journal = directory / 'service-proxy-before.json'
    if not journal.exists():
        return False, 'Interrupted customer service proxy update requires manual NGINX review.'
    agent.root_owned(journal, True)
    before = json.loads(journal.read_text()).get('text')
    if before is None:
        if CONFIG.exists():
            if read_config(agent) is None:
                return False, 'Interrupted proxy update changed an unmanaged NGINX file; manual review is required.'
            CONFIG.unlink()
    else:
        if read_config(agent) is None:
            write_config(agent, before)
        else:
            write_config(agent, before)
    reload_nginx(agent)
    return False, 'Interrupted service proxy update was rolled back. Review DNS and retry.'


def apply(worker, payload, directory):
    agent = worker.a
    if not isinstance(payload, dict):
        raise ValueError('Unexpected global service proxy request.')
    service = payload.get('proxy_service', 'manage')
    if service not in ('manage', 'mail', 'webmail', 'whm', 'cpanel'):
        raise ValueError('Unexpected global service proxy selection.')
    automatic = payload.get('automatic', False)
    if 'automatic' in payload and automatic is not True:
        raise ValueError('Invalid automatic service proxy request.')
    required = {'expected_hostname', f'{service}_target', 'email'}
    if automatic:
        required.add('automatic')
    if 'proxy_service' in payload:
        required.add('proxy_service')
    if set(payload) != required:
        raise ValueError('Unexpected global service proxy request.')
    if automatic:
        policy = read_automation(agent)
        options = policy.get('services', {}).get(service, {})
        if not options.get('enabled') or policy.get('requested_by') != worker.operation['requested_by'] or options.get('target') != payload[service + '_target'] or options.get('email') != payload['email']:
            return {'message': 'Automatic proxy request skipped because its saved policy changed.'}, 'Automatic proxy request skipped because its saved policy changed.'
    label = {'manage': 'Manage', 'mail': 'Mail', 'webmail': 'Webmail', 'whm': 'WHM', 'cpanel': 'cPanel'}[service]
    description = 'WHM aliases to customer Manage HTTPS port 2087' if service == 'whm' else (f'{label} proxies on HTTPS port 443' if service != 'manage' else 'Manage proxies on ports 2083 and 2087')
    if service == 'cpanel':
        description = 'cPanel aliases to customer Manage HTTPS port 2083'
    if payload['expected_hostname'] != worker.identity()['hostname']:
        raise ValueError('The server identity changed. Refresh Server Settings and retry.')
    if not isinstance(payload['email'], str) or not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', payload['email']) or len(payload['email']) > 254:
        raise ValueError('Set a valid administrator email before issuing customer certificates.')
    manage = parse_target(payload[f'{service}_target'], label)
    server_ips = local_addresses(worker)
    if not server_ips:
        raise ValueError('The agent could not verify the server public IP addresses.')
    addresses = resolve_addresses(manage['host'])
    if not addresses or not addresses.issubset(server_ips):
        raise ValueError(f'Canonical {label} hostname must resolve only to this server before proxying.')
    if service == 'webmail':
        agent.run([
            '/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{manage["host"]}:443:127.0.0.1', f'https://{manage["host"]}/', '-o', '/dev/null',
        ], 8)
    elif service == 'mail':
        agent.run([
            '/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{manage["host"]}:443:127.0.0.1', f'https://{manage["host"]}/SOGo/', '-o', '/dev/null',
        ], 8)
        agent.run([
            '/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            'http://127.0.0.1:20000/SOGo/', '-o', '/dev/null',
        ], 8)
    else:
        agent.run([
            '/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{manage["host"]}:2087:127.0.0.1', f'https://{manage["host"]}:2087/', '-o', '/dev/null',
        ], 8)
        agent.run([
            '/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5',
            '--resolve', f'{manage["host"]}:2083:127.0.0.1', f'https://{manage["host"]}:2083/login', '-o', '/dev/null',
        ], 8)

    before_auto = read_config(agent) if automatic else None
    already_configured = configured_service_names(before_auto, service) if automatic else set()
    domains = customer_domains(worker)
    if not domains and not automatic:
        raise ValueError('No active hosted domains were found.')
    all_domain_names = reserved_domain_names(worker)
    if automatic or service == 'cpanel':
        all_domain_names |= unmanaged_service_names(agent, service)
    elif service == 'whm':
        all_domain_names |= unmanaged_whm_names(agent)
    eligible = []
    skipped = []
    worker.progress('dns', f'Checking customer {label} hostnames independently of other service DNS.')
    for row in domains:
        name = aliases(row['domain'])[service]
        if automatic and (name == manage['host'] or name in already_configured):
            continue
        if name == manage['host']:
            skipped.append({'domain': row['domain'], 'reason': f'The canonical {label} hostname already serves the service directly.'})
            continue
        wildcard_conflict = automatic and any(pattern.startswith(('*.', '.')) and name.endswith(pattern.lstrip('*')) for pattern in all_domain_names)
        if name in all_domain_names or wildcard_conflict:
            skipped.append({'domain': row['domain'], 'reason': f'The {label} hostname is already assigned to a hosted website or custom virtual host.'})
            continue
        addresses = resolve_addresses(name)
        dns_note = ''
        if (automatic or service in ('webmail', 'whm', 'cpanel')) and not addresses:
            try:
                worker.progress('dns', f'Checking whether ASDIG can publish the missing A record for {name}.')
                worker.create_dns({'hostname': name, 'expected_hostname': payload['expected_hostname']})
                dns_note = 'DNS setup checked; wait for public DNS propagation before enabling the proxy.'
            except Exception as error:
                print(f'{label} DNS setup for {name}: {error}', file=sys.stderr, flush=True)
                dns_note = str(error) if isinstance(error, ValueError) else 'Automatic DNS setup is unavailable; review the DNS operation journal.'
            addresses = resolve_addresses(name)
        if not addresses or not addresses.issubset(server_ips):
            required = f'A record required: {name} -> {worker.configuration["server_ip"]}, TTL 300.'
            reason = required + ' ' + dns_note if not addresses else f'{name} resolves elsewhere or has conflicting address records. Existing DNS records were preserved.'
            if service != 'webmail':
                reason = f'{name} must resolve only to this server.'
            skipped.append({'domain': row['domain'], 'reason': reason, 'hostname': name})
            continue
        if service in ('whm', 'cpanel'):
            target = 'manage.' + row['domain']
            login_port, login_path = (2087, '/admin/login') if service == 'whm' else (2083, '/client/login')
            if not resolve_addresses(target) or not resolve_addresses(target).issubset(server_ips):
                skipped.append({'domain': row['domain'], 'reason': 'The customer Manage hostname is not ready.'})
                continue
            try:
                agent.run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5', '--resolve', f'{target}:{login_port}:127.0.0.1', f'https://{target}:{login_port}{login_path}', '-o', '/dev/null'], 8)
            except Exception:
                skipped.append({'domain': row['domain'], 'reason': 'The customer Manage HTTPS login is not ready.'})
                continue
        eligible.append(row)
    if automatic:
        return apply_automatic_certificates(worker, payload, directory, service, manage, before_auto, eligible, skipped)
    if not eligible:
        details = '; '.join(f"{row['domain']}: {row['reason']}" for row in skipped[:5])
        raise ValueError(f'No customer {label} hostnames are ready. ' + details)

    before = read_config(agent)
    journal = directory / 'service-proxy-before.json'
    worker.save(journal, {'text': before})
    try:
        if before is None or acme_server() not in before:
            prepared = ensure_acme(before or MARKER + '\n')
            write_config(agent, prepared)
            reload_nginx(agent)

        domains_to_enable = [row['domain'] for row in eligible]
        certificates = {}
        for offset in range(0, len(domains_to_enable), MAX_DOMAINS_PER_CERTIFICATE):
            batch = domains_to_enable[offset:offset + MAX_DOMAINS_PER_CERTIFICATE]
            worker.progress('certificate', f'Issuing HTTPS certificates for hosted domains {offset + 1}–{offset + len(batch)} of {len(eligible)}.')
            requested_names = [aliases(domain)[service] for domain in batch]
            certificate = cert_name(batch, service)
            try:
                for hostname in requested_names:
                    require_public_dns(worker, hostname)
                command = ['/usr/bin/certbot', 'certonly', '--webroot', '-w', ACME_ROOT, '--cert-name', certificate]
                for hostname in requested_names:
                    command.extend(['-d', hostname])
                command.extend([
                    '--email', payload['email'], '--agree-tos', '--non-interactive', '--keep-until-expiring',
                    '--deploy-hook', '/usr/sbin/nginx -t && /usr/bin/systemctl reload nginx',
                ])
                agent.run(command, 150)
            except Exception as error:
                print(f'Global service proxy certificate request: {error}', file=sys.stderr, flush=True)
                raise ValueError('Customer proxies were not updated because a service certificate could not be issued. Check DNS, port 80, CAA records and the administrator email.') from None
            certificates.update({domain: certificate for domain in batch})
        certified = eligible
        worker.progress('apply', f'Writing customer-branded {description}.')
        write_config(agent, render(domains_to_enable, manage, certificates, before, service))
        worker.progress('verification', 'Testing NGINX configuration and reloading the proxy rules.')
        reload_nginx(agent)
    except Exception:
        try:
            recover(worker, directory)
        except Exception as recovery_error:
            print(str(recovery_error), file=sys.stderr, flush=True)
        raise

    if service in SERVICE_LABELS:
        policy = read_automation(agent)
        options = policy.get('services', {}).get(service)
        if options is not None and options.get('enabled'):
            options.update(target=payload[service + '_target'], email=payload['email'], pending=True, scan_after=0)
            save_automation(agent, policy)

    return {
        'message': f'{description} applied for {len(certified)} hosted domains. {len(skipped)} domain(s) need DNS, certificate or hostname review; certificates renew through Certbot.',
        'enabled_domains': [row['domain'] for row in certified],
        'skipped_domains': skipped,
        f'{service}_target': payload[f'{service}_target'],
        'proxy_service': service,
    }, f'{description} are active for {len(certified)} hosted domains; {len(skipped)} skipped pending DNS, certificate or hostname review.'
