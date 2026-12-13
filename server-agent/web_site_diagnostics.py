"""Bounded local diagnostics for one active ASDIG-managed website."""
import json
from pathlib import Path
import re
import stat

HOST = re.compile(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]')
NGINX_USER = ['/usr/sbin/runuser', '-u', 'nginx', '--']
CONNECT = """import socket, sys
with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as connection:
    connection.settimeout(3)
    connection.connect(sys.argv[1])
"""


def selected_site(agent, payload):
    if not isinstance(payload, dict) or set(payload) != {'site_kind', 'site_id', 'site_domain'}:
        raise ValueError('Invalid website check request.')
    kind, identifier, domain = payload['site_kind'], payload['site_id'], payload['site_domain']
    if (kind not in ('account', 'domain') or type(identifier) is not int or not 0 < identifier < 10**18
            or not isinstance(domain, str) or len(domain) > 253 or not HOST.fullmatch(domain)):
        raise ValueError('Invalid managed website identity.')
    fields = "'username',a.username,'php',a.php_version,'ssl_requested',site.ssl_requested,'ssl_status',site.ssl_status"
    if kind == 'account':
        query = ("SELECT JSON_OBJECT('username',site.username,'php',site.php_version,"
                 "'ssl_requested',site.ssl_requested,'ssl_status',site.ssl_status,'domain',site.primary_domain) "
                 "FROM hosting_accounts site WHERE site.status IN ('active','ssl_pending') AND site.id=")
    else:
        query = ("SELECT JSON_OBJECT(" + fields + ",'domain',site.name) "
                 "FROM hosting_domains site JOIN hosting_accounts a ON a.id=site.hosting_account_id "
                 "WHERE site.kind IN ('addon','subdomain') AND site.status IN ('active','ssl_pending') "
                 "AND a.status IN ('active','ssl_pending') AND site.id=")
    raw = agent.sql(query + str(identifier))
    if not raw:
        raise ValueError('The selected website is no longer active.')
    site = json.loads(raw)
    if (site.get('domain') != domain or not re.fullmatch(r'[a-z][a-z0-9_]{0,31}', str(site.get('username', '')))
            or not re.fullmatch(r'8\.[0-9]', str(site.get('php', '')))):
        raise ValueError('The selected website identity changed. Review it and submit again.')
    return site


def http_probe(command, domain, protocol):
    port = 443 if protocol == 'https' else 80
    code, output, _ = command(NGINX_USER + [
        '/usr/bin/curl', '-q', '--head', '--silent', '--output', '/dev/null',
        '--write-out', '%{http_code}', '--noproxy', '*', '--proto', '=' + protocol,
        '--connect-timeout', '3', '--max-time', '7', '--resolve', f'{domain}:{port}:127.0.0.1',
        f'{protocol}://{domain}/',
    ])
    if code == 60:
        return {'status': 'certificate_verification_failed', 'code': None}
    if code == 35:
        return {'status': 'tls_handshake_failed', 'code': None}
    if code == 28:
        return {'status': 'timed_out', 'code': None}
    if code != 0 or not re.fullmatch(r'[1-5][0-9]{2}', output.strip()):
        return {'status': 'unavailable', 'code': None}
    status = int(output.strip())
    outcome = 'server_error' if status >= 500 else 'client_error' if status >= 400 else 'redirect' if status >= 300 else 'responding'
    return {'status': outcome, 'code': status}


def socket_status(agent, command, path):
    try:
        agent.trusted_chain(path.parent)
        if not stat.S_ISSOCK(path.lstat().st_mode):
            return 'invalid_socket'
    except FileNotFoundError:
        return 'missing'
    except (OSError, agent.Refused):
        return 'unavailable'
    code, _, _ = command(NGINX_USER + ['/usr/bin/python3', '-I', '-c', CONNECT, str(path)])
    return 'connects_as_nginx_user' if code == 0 else 'connection_failed'


def vhost_path(agent, sites, kind, identifier, username):
    if kind == 'account':
        resolver = getattr(agent, 'account_site_file', None)
        return resolver(identifier, username) if resolver else sites / f'asdesk-account-{username}.conf'
    resolver = getattr(agent, 'domain_site_file', None)
    return resolver(identifier) if resolver else sites / f'asdesk-domain-{identifier}.conf'


def diagnose(agent, web, payload):
    site = selected_site(agent, payload)
    version = site['php'].replace('.', '')
    socket_path = Path(f"/var/opt/remi/php{version}/run/php-fpm/asdesk-{site['username']}.sock")
    domain = site['domain']
    try:
        path = vhost_path(agent, web.SITES, payload['site_kind'], payload['site_id'], site['username'])
        if path.parent != web.SITES:
            raise ValueError('Unexpected virtual host directory.')
        row = web.inspect_file(path, agent, [web.MAX_FILE_BYTES], expected_socket=str(socket_path))
    except (OSError, ValueError, agent.Refused):
        row = {'status': 'identity_unverified'}
    named = row['status'] == 'inspected' and domain in row['server_names']
    validation, _, _ = web.command(['/usr/sbin/nginx', '-t'])
    fpm_code, fpm_output, _ = web.command(['/usr/bin/systemctl', 'is-active', f'php{version}-php-fpm.service'])
    fpm_state = fpm_output.strip()
    if fpm_state not in {'active', 'inactive', 'failed', 'activating', 'deactivating'} or fpm_code is None:
        fpm_state = 'unavailable'
    skipped = {'status': 'not_checked', 'code': None}
    tls_expected = site.get('ssl_requested') in (1, '1') or site.get('ssl_status') == 'issued'
    return {
        'checked_at': web.utc(),
        'nginx': 'passed' if validation == 0 else 'unavailable' if validation is None else 'failed',
        'vhost': 'hostname_declared' if named else 'hostname_missing' if row['status'] == 'inspected' else row['status'],
        'upstream': ('matches_expected_socket' if row.get('fastcgi_socket_matches') else 'missing_or_different') if named else 'not_checked',
        'php': site['php'], 'fpm_service': fpm_state,
        'fpm_socket': socket_status(agent, web.command, socket_path),
        'http': http_probe(web.command, domain, 'http') if named else skipped,
        'https': (http_probe(web.command, domain, 'https') if named else skipped) if tls_expected else {'status': 'not_requested', 'code': None},
    }
