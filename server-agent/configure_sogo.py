#!/usr/bin/env python3
"""Configure installed SOGo packages without replacing the mail foundation."""
import argparse
from contextlib import nullcontext
import datetime
import hashlib
import http.client
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import socket
import subprocess
import sys
import time

AGENT = Path('/usr/local/libexec/asdesk-agent/agent.py')
SQL = ['/usr/bin/mariadb', '--no-defaults', '--protocol=socket',
       '--socket=/var/lib/mysql/mysql.sock', '--user=root', '--batch',
       '--raw', '--skip-column-names']
DATABASE = 'asdesk_sogo'
AUTH_USER = 'asdesk_sogo_auth'
STORE_USER = 'asdesk_sogo_store'
VIEW = 'asdesk_sogo_users'


def hostname(value):
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(
            r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}', value):
        raise ValueError('Invalid foundation hostname.')
    return value


def native_password(value):
    return '*' + hashlib.sha1(hashlib.sha1(value.encode()).digest()).hexdigest().upper()


def certificate_email(value):
    if not isinstance(value, str) or not re.fullmatch(r'[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}', value):
        raise ValueError('Supply a valid certificate contact with --certificate-email.')
    return value


def sogo_config(host, auth_secret, store_secret):
    hostname(host)
    if any(not re.fullmatch(r'[a-f0-9]{64}', value) for value in (auth_secret, store_secret)):
        raise ValueError('Unexpected service secret format.')
    storage = f'mysql://{STORE_USER}:{store_secret}@127.0.0.1:3306/{DATABASE}'
    return f'''{{
  WOPort = "127.0.0.1:20000";
  SOGoMemcachedHost = "127.0.0.1:11212";
  SOGoProfileURL = "{storage}/sogo_user_profile";
  OCSFolderInfoURL = "{storage}/sogo_folder_info";
  OCSSessionsFolderURL = "{storage}/sogo_sessions_folder";
  SOGoUserSources = ({{
    type = sql;
    id = asdig;
    viewURL = "mysql://{AUTH_USER}:{auth_secret}@127.0.0.1:3306/asdesk_mail/{VIEW}";
    canAuthenticate = YES;
    isAddressBook = NO;
    userPasswordAlgorithm = "sha512-crypt";
  }});
  SOGoPasswordChangeEnabled = NO;
  SOGoTrustProxyAuthentication = NO;
  SOGoIMAPServer = "imaps://{host}:993";
  SOGoMailingMechanism = smtp;
  SOGoSMTPServer = "smtp://{host}:587/?tls=YES";
  SOGoSMTPAuthenticationType = PLAIN;
  SOGoForceExternalLoginWithEmail = YES;
  SOGoSMTPMasterUserEnabled = NO;
  SOGoSieveScriptsEnabled = NO;
  SOGoVacationEnabled = NO;
  SOGoForwardEnabled = NO;
  SOGoLanguage = English;
  SOGoTimeZone = UTC;
  SOGoSentFolderName = Sent;
  SOGoTrashFolderName = Trash;
  SOGoDraftsFolderName = Drafts;
  SOGoJunkFolderName = Junk;
  SOGoMaximumMessageSizeLimit = 25600;
  WOMaxUploadSize = 25600;
  SxVMemLimit = 384;
  SOGoLoginModule = Mail;
  SOGoAppointmentSendEMailNotifications = NO;
  SOGoACLsSendEMailNotifications = NO;
  SOGoFoldersSendEMailNotifications = NO;
}}
'''


def nginx_config(host, certificate='asdig-server-hostname'):
    hostname(host)
    if not re.fullmatch(r'[A-Za-z0-9_-][A-Za-z0-9_.-]{0,100}', certificate):
        raise ValueError('Invalid certificate lineage name.')
    path = AGENT.parent / 'global_service_proxy.py'
    for entry in (path, *path.parents):
        info = entry.lstat()
        if entry.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Untrusted service proxy module.')
    specification = importlib.util.spec_from_file_location('asdig_sogo_root_proxy', path)
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    servers = module.proxy_server(host, {'host': host, 'port': 443}, certificate, mail=True)
    return '# ASDIG SOGo. Mail authentication remains owned by the mail foundation.\nserver {\n' + servers.split('\nserver {\n', 1)[1]



def conflicting_host(configuration, host, port=443):
    for match in re.finditer(r'\bserver\s*\{', configuration):
        start = match.end()
        depth = 1
        end = start
        while end < len(configuration) and depth:
            depth += (configuration[end] == '{') - (configuration[end] == '}')
            end += 1
        block = configuration[start:end - 1]
        names = re.findall(r'\bserver_name\s+([^;]+);', block)
        listens = re.findall(r'\blisten\s+([^;]+);', block)
        if any(host in name.split() for name in names) and any(
                re.search(r'(?:^|:)' + str(port) + r'(?:\s|$)', listen.strip()) for listen in listens):
            return True
    return False


def add_webmail_alias(agent, run, host, alias, email):
    """Add an HTTPS hostname to the existing SOGo service without changing its primary URL."""
    hostname(host)
    hostname(alias)
    if host == alias:
        return
    marker = Path('/etc/asdesk-mail/sogo-ready.json')
    agent.root_owned(marker, True)
    details = json.loads(marker.read_text())
    if details.get('url') != 'https://' + host + '/':
        raise ValueError('Installed SOGo marker does not match its primary hostname.')

    foundation = Path('/etc/asdesk-mail/foundation.json')
    agent.root_owned(foundation, True)
    options = json.loads(foundation.read_text())
    email = certificate_email(email) if email else None
    try:
        ipv4 = {value[4][0] for value in socket.getaddrinfo(alias, 443, socket.AF_INET, socket.SOCK_STREAM)}
    except OSError as error:
        raise ValueError('Mail alias DNS could not be checked.') from error
    if ipv4 != {options['server_ip']}:
        raise ValueError('Mail alias DNS must point only to the foundation server IP: ' + options['server_ip'])
    try:
        ipv6 = socket.getaddrinfo(alias, 443, socket.AF_INET6, socket.SOCK_STREAM)
    except socket.gaierror as error:
        if error.errno not in (socket.EAI_NONAME, socket.EAI_NODATA):
            raise
        ipv6 = []
    if ipv6:
        raise ValueError('Mail alias has IPv6 DNS; review IPv6 HTTPS routing before applying it.')

    http_path = Path('/etc/nginx/conf.d/asdesk-sogo-http.conf')
    https_path = Path('/etc/nginx/conf.d/asdesk-sogo.conf')
    for path in (http_path, https_path):
        agent.trusted_chain(path)
        agent.root_owned(path)
    http_before = http_path.read_text()
    https_before = https_path.read_text()
    http_names = re.findall(r'(?m)^\s*server_name\s+([^;]+);', http_before)
    https_names = re.findall(r'(?m)^\s*server_name\s+([^;]+);', https_before)
    if len(http_names) == 1 and len(https_names) == 1 and http_names[0].split() == [host, alias] and https_names[0].split() == [host, alias]:
        run(['/usr/bin/openssl', 'x509', '-in', '/etc/letsencrypt/live/asdig-webmail/fullchain.pem',
             '-checkhost', alias, '-noout'])
        run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*',
             '--location', '--max-redirs', '3', '--proto', '=https', '--proto-redir', '=https',
             '--resolve', alias + ':443:127.0.0.1', '--max-time', '15',
             'https://' + alias + '/'], timeout=80)
        return
    if len(http_names) != 1 or http_names[0].split() != [host]:
        raise ValueError('Existing SOGo HTTP hostname configuration requires review.')
    if len(https_names) != 1 or https_names[0].split() != [host]:
        raise ValueError('Existing SOGo HTTPS hostname configuration requires review.')
    active_nginx = run(['/usr/sbin/nginx', '-T'])
    if conflicting_host(active_nginx, alias, 80) or conflicting_host(active_nginx, alias, 443):
        raise ValueError('An HTTP/HTTPS site already uses ' + alias + '; no configuration overwritten.')

    def publish(path, content):
        temporary = path.with_name('.' + path.name + '-' + secrets.token_hex(8))
        try:
            agent.create_file(temporary, content, path.stat().st_mode & 0o777)
            os.chown(temporary, 0, path.stat().st_gid)
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)

    def verify_certificate():
        run(['/usr/bin/openssl', 'x509', '-in', '/etc/letsencrypt/live/asdig-webmail/fullchain.pem',
             '-checkhost', alias, '-noout'])
        run(['/usr/bin/openssl', 'x509', '-in', '/etc/letsencrypt/live/asdig-webmail/fullchain.pem',
             '-checkend', '86400', '-noout'])

    http_after = re.sub(r'(?m)^(\s*server_name\s+)' + re.escape(host) + r'(;)$',
                        r'\g<1>' + host + ' ' + alias + r'\g<2>', http_before, count=1)
    if http_after == http_before:
        raise ValueError('Could not safely add the SOGo HTTP alias.')
    publish(http_path, http_after)
    try:
        run(['/usr/sbin/nginx', '-t'])
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        certbot = shutil.which('certbot')
        if not certbot or not re.fullmatch(r'/[A-Za-z0-9_./-]+', certbot):
            raise ValueError('Certbot is unavailable or has an unexpected executable path.')
        agent.trusted_chain(Path(certbot).resolve())
        certificate_command = [certbot, 'certonly', '--webroot', '-w', '/var/www/asdesk-webmail-acme',
                               '--cert-name', 'asdig-webmail', '--expand', '-d', host, '-d', alias,
                               '--non-interactive', '--agree-tos']
        if email:
            certificate_command.extend(['--email', email])
        certificate_command.extend(['--deploy-hook', '/usr/bin/systemctl reload nginx'])
        run(certificate_command, timeout=180)
        verify_certificate()
        https_after = re.sub(r'(?m)^(\s*server_name\s+)' + re.escape(host) + r'(;)$',
                             r'\g<1>' + host + ' ' + alias + r'\g<2>', https_before, count=1)
        if https_after == https_before:
            raise ValueError('Could not safely add the SOGo HTTPS alias.')
        publish(https_path, https_after)
        run(['/usr/sbin/nginx', '-t'])
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        time.sleep(3)
        run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*',
             '--location', '--max-redirs', '3', '--proto', '=https', '--proto-redir', '=https',
             '--resolve', alias + ':443:127.0.0.1', '--max-time', '15',
             'https://' + alias + '/'], timeout=80)
    except BaseException:
        publish(http_path, http_before)
        publish(https_path, https_before)
        run(['/usr/sbin/nginx', '-t'])
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        raise


def validate_resume(sql, credentials):
    if set(credentials) != {'auth', 'store'} or any(
            not isinstance(value, str) or not re.fullmatch(r'[a-f0-9]{64}', value)
            for value in credentials.values()):
        raise ValueError('Unexpected recovery credentials.')
    if sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='asdesk_sogo'") != '1':
        raise ValueError('Recovery database is missing.')
    for user, key, grant in ((AUTH_USER, 'auth', 'grant select on asdesk_mail.asdesk_sogo_users'),
                             (STORE_USER, 'store', 'grant all privileges on asdesk_sogo.*')):
        rows = sql("SELECT Host,plugin,authentication_string FROM mysql.user WHERE BINARY User=BINARY '" + user + "'").splitlines()
        if rows != ['127.0.0.1\tmysql_native_password\t' + native_password(credentials[key])]:
            raise ValueError('Recovery SQL identity differs from the private backup: ' + user)
        grants = sql("SHOW GRANTS FOR '" + user + "'@'127.0.0.1'").lower().replace('`', '').splitlines()
        if any('with grant option' in line for line in grants) or {
                line.split(' to ', 1)[0] for line in grants} != {'grant usage on *.*', grant}:
            raise ValueError('Recovery SQL privileges require review: ' + user)
    definition = sql("SELECT VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA='asdesk_mail' AND TABLE_NAME='asdesk_sogo_users' AND SECURITY_TYPE='DEFINER' AND DEFINER='root@localhost'")
    normalized = definition.lower().replace('`', '')
    normalized = re.sub(r'\b(?:asdesk_mail\.)?dovecot_auth\.(email|password)\b', r'\1', normalized)
    normalized = re.sub(r'\s+', '', normalized)
    expected = 'select email as c_uid,email as c_name,password as c_password,email as c_cn,email as mail from asdesk_mail.dovecot_auth'
    if normalized != re.sub(r'\s+', '', expected):
        raise ValueError('Recovery authentication view differs from the installer definition.')


def webmail_worker(source):
    old = "re.fullmatch(r'https://[a-z0-9.-]+/SOGo/',url)"
    new = "re.fullmatch(r'https://[a-z0-9.-]+/(?:SOGo/)?',url)"
    if source.count(new) == 1 and old not in source:
        return source
    if source.count(old) != 1 or new in source:
        raise ValueError('Installed webmail URL validation requires review.')
    return source.replace(old, new)


def main(argv=None, *, queue_locked=False):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', required=True)
    parser.add_argument('--add-alias', action='store_true')
    parser.add_argument('--webmail-host', required=True)
    parser.add_argument('--resume-from', type=Path)
    parser.add_argument('--certificate-email', type=certificate_email)
    args = parser.parse_args(argv)
    if os.geteuid() != 0:
        raise ValueError('Run this installer as root.')
    web_host = hostname(args.webmail_host)
    for path in (Path(__file__).absolute(), AGENT):
        for part in (path, *path.parents):
            info = part.lstat()
            if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError('Untrusted installer or agent path.')
    spec = importlib.util.spec_from_file_location('asdig_sogo_agent', AGENT)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    with (nullcontext(True) if queue_locked else agent.queue_lock('SOGo configuration', foreground=True, timeout=60)) as acquired:
        if not acquired:
            raise ValueError('Another server operation is busy; no changes made.')
        backup = Path('/root') / ('asdig-sogo-before-' + datetime.datetime.now().strftime('%Y%m%d-%H%M%S') + '-' + secrets.token_hex(4))
        backup.mkdir(mode=0o700)
        print('Private backup and diagnostic log: ' + str(backup), flush=True)
        def run(args, input=None, timeout=60):
            result = subprocess.run(args, input=input, text=True, capture_output=True, timeout=timeout)
            with (backup / 'commands.log').open('a') as log:
                log.write(result.stdout + result.stderr)
            if result.returncode:
                detail = (' ' + result.stderr.strip()[:1200]) if args[0] == '/usr/bin/curl' else ''
                raise ValueError('Command failed: ' + args[0] + '; review the private commands.log.' + detail)
            return result.stdout.strip()
        def sql(query):
            return run(SQL, query + ';\n')
        if args.add_alias:
            marker = Path('/etc/asdesk-mail/sogo-ready.json')
            agent.root_owned(marker, True)
            primary_url = json.loads(marker.read_text()).get('url', '')
            match = re.fullmatch(r'https://([a-z0-9.-]+)/', primary_url)
            if not match:
                raise ValueError('Installed SOGo marker has an invalid primary URL.')
            add_webmail_alias(agent, run, match[1], web_host, args.certificate_email)
            print('Verified SOGo HTTPS alias: https://' + web_host + '/', flush=True)
            return 0
        foundation = Path('/etc/asdesk-mail/foundation.json')
        agent.root_owned(foundation, True)
        options = json.loads(foundation.read_text())
        host = hostname(options['hostname'])
        run(['/usr/local/sbin/asdesk-mail-health'], timeout=90)
        run(['/usr/bin/rpm', '-q', 'sogo', 'sope49-gdl1-mysql', 'memcached'])
        run(['/usr/sbin/nginx', '-t'])
        active_nginx = run(['/usr/sbin/nginx', '-T'])
        if conflicting_host(active_nginx, web_host) or conflicting_host(active_nginx, web_host, 80):
            raise ValueError('An HTTP/HTTPS host already exists for ' + web_host + '; no configuration overwritten.')
        for service in ('sogod', 'asdesk-sogo-cache'):
            if subprocess.run(['/usr/bin/systemctl', 'is-active', '--quiet', service]).returncode == 0:
                raise ValueError('Existing active SOGo installation requires review.')
            state = subprocess.run(['/usr/bin/systemctl', 'is-enabled', service], capture_output=True, text=True).stdout.strip()
            if state.startswith('masked'):
                raise ValueError('Administrator service mask requires review: ' + service)
        for port in (20000, 11212):
            with socket.socket() as listener:
                listener.bind(('127.0.0.1', port))
        if not Path('/usr/lib64/GNUstep/SOGo/WebServerResources').is_dir():
            raise ValueError('SOGo static resources are missing.')
        recovery = None
        if args.resume_from:
            if not re.fullmatch(r'/root/asdig-sogo-before-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}', str(args.resume_from)):
                raise ValueError('Use the exact private SOGo backup directory.')
            agent.trusted_chain(args.resume_from)
            agent.root_owned(args.resume_from, True)
            credentials_file = args.resume_from / 'credentials.json'
            agent.root_owned(credentials_file)
            recovery = json.loads(credentials_file.read_text())
            original = args.resume_from / 'sogo.conf'
            agent.root_owned(original)
            if original.read_bytes() != Path('/etc/sogo/sogo.conf').read_bytes():
                raise ValueError('SOGo configuration changed after rollback; review before resuming.')
            validate_resume(sql, recovery)
        else:
            if sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='asdesk_sogo'") != '0':
                raise ValueError('Existing SOGo database requires --resume-from its verified backup.')
            for name in (AUTH_USER, STORE_USER):
                if sql("SELECT COUNT(*) FROM mysql.user WHERE BINARY User=BINARY '" + name + "'") != '0':
                    raise ValueError('Existing SOGo SQL account requires review.')
            if sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='asdesk_mail' AND TABLE_NAME='" + VIEW + "'") != '0':
                raise ValueError('Existing SOGo authentication view requires review.')
        targets = {
            'sogo.conf': Path('/etc/sogo/sogo.conf'),
            'nginx.conf': Path('/etc/nginx/conf.d/asdesk-sogo.conf'),
            'cache.service': Path('/etc/systemd/system/asdesk-sogo-cache.service'),
            'sogod-override.conf': Path('/etc/systemd/system/sogod.service.d/asdesk.conf'),
            'webmail-http.conf': Path('/etc/nginx/conf.d/asdesk-sogo-http.conf'),
            'renew.service': Path('/etc/systemd/system/asdesk-sogo-cert-renew.service'),
            'renew.timer': Path('/etc/systemd/system/asdesk-sogo-cert-renew.timer'),
            'mail-manager.py': AGENT.parent / 'mail_manager.py',
            'community.repo': Path('/etc/yum.repos.d/asdesk-sogo-community.repo'),
        }
        marker = Path('/etc/asdesk-mail/sogo-ready.json')
        if marker.exists() or any(path.exists() for name, path in targets.items() if name not in ('sogo.conf', 'mail-manager.py')):
            raise ValueError('Existing webmail deployment files require review.')
        originals = {}
        for name, path in targets.items():
            agent.trusted_chain(path.parent if path.parent.exists() else path.parent.parent)
            if path.exists():
                agent.root_owned(path)
                originals[path] = (path.read_bytes(), path.stat().st_mode & 0o777, path.stat().st_gid)
                shutil.copy2(path, backup / name)
        worker_source = targets['mail-manager.py'].read_text()
        updated_worker = webmail_worker(worker_source)
        compile(updated_worker, str(targets['mail-manager.py']), 'exec')
        auth_secret, store_secret = (recovery['auth'], recovery['store']) if recovery else (secrets.token_hex(32), secrets.token_hex(32))
        (backup / 'credentials.json').write_text(json.dumps({'auth': auth_secret, 'store': store_secret}))
        service_user = pwd.getpwnam('sogo')
        def publish(path, content, mode=0o644, gid=0):
            if not path.parent.exists():
                path.parent.mkdir(mode=0o755)
            agent.trusted_chain(path.parent)
            temp = path.with_name('.' + path.name + '-' + secrets.token_hex(8))
            try:
                agent.create_file(temp, content, mode)
                os.chmod(temp, mode)
                os.chown(temp, 0, gid)
                os.replace(temp, path)
            finally:
                if temp.exists():
                    temp.unlink()
        changed = False
        nginx_reloaded = False
        try:
            # Recovery never drops, recreates, or rewrites existing SQL resources.
            changed = True
            ipv4 = {value[4][0] for value in socket.getaddrinfo(web_host, 443, socket.AF_INET, socket.SOCK_STREAM)}
            if ipv4 != {options['server_ip']}:
                raise ValueError('Webmail DNS must point only to the foundation server IP: ' + options['server_ip'])
            try:
                ipv6 = socket.getaddrinfo(web_host, 443, socket.AF_INET6, socket.SOCK_STREAM)
            except socket.gaierror as error:
                if error.errno not in (socket.EAI_NONAME, socket.EAI_NODATA):
                    raise
                ipv6 = []
            if ipv6:
                raise ValueError('Webmail has IPv6 DNS; review IPv6 HTTPS routing before this IPv4 deployment.')
            webroot = Path('/var/www/asdesk-webmail-acme')
            agent.trusted_chain(webroot)
            webroot.mkdir(mode=0o755, exist_ok=True)
            os.chmod(webroot, 0o755)
            publish(targets['webmail-http.conf'], f'''# ASDIG webmail certificate validation and HTTPS redirect.
server {{
    listen 80;
    server_name {web_host};
    location ^~ /.well-known/acme-challenge/ {{ root {webroot}; }}
    location / {{ return 301 https://{web_host}$request_uri; }}
}}
''')
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            nginx_reloaded = True
            certificate = 'asdig-webmail'
            cert = Path('/etc/letsencrypt/live') / certificate / 'fullchain.pem'
            certbot = shutil.which('certbot')
            if not certbot or not re.fullmatch(r'/[A-Za-z0-9_./-]+', certbot):
                raise ValueError('Certbot is unavailable or has an unexpected executable path.')
            agent.trusted_chain(Path(certbot).resolve())
            if not cert.exists():
                email = certificate_email(args.certificate_email or options.get('email', ''))
                print('Obtaining the dedicated webmail certificate; mail services remain unchanged.', flush=True)
                run([certbot, 'certonly', '--webroot', '-w', str(webroot),
                     '--cert-name', certificate, '-d', web_host, '--non-interactive',
                     '--agree-tos', '--email', email,
                     '--deploy-hook', '/usr/bin/systemctl reload nginx'], timeout=180)
            match = run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-checkhost', web_host, '-noout'])
            if 'does match certificate' not in match:
                raise ValueError('Existing webmail certificate does not cover ' + web_host)
            run(['/usr/bin/openssl', 'x509', '-in', str(cert), '-checkend', '86400', '-noout'])
            publish(targets['renew.service'], f'''[Unit]
Description=Renew the ASDIG webmail certificate when due
After=network-online.target nginx.service
[Service]
Type=oneshot
ExecStart={certbot} renew --cert-name asdig-webmail --quiet
ExecStartPost=/usr/bin/systemctl reload nginx
''')
            publish(targets['renew.timer'], '''[Unit]
Description=Check ASDIG webmail certificate renewal twice daily
[Timer]
OnCalendar=*-*-* 00,12:00:00
RandomizedDelaySec=3600
Persistent=true
[Install]
WantedBy=timers.target
''')
            # Only the dedicated authentication identity can read mailbox password hashes.
            if recovery is None:
                sql('CREATE DATABASE asdesk_sogo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
                for name, secret in ((AUTH_USER, auth_secret), (STORE_USER, store_secret)):
                    sql("CREATE USER '" + name + "'@'127.0.0.1' IDENTIFIED VIA mysql_native_password USING '" + native_password(secret) + "'")
                sql('CREATE SQL SECURITY DEFINER VIEW asdesk_mail.' + VIEW + ' AS SELECT email AS c_uid,email AS c_name,password AS c_password,email AS c_cn,email AS mail FROM asdesk_mail.dovecot_auth')
                sql("GRANT SELECT ON asdesk_mail." + VIEW + " TO '" + AUTH_USER + "'@'127.0.0.1'")
                sql("GRANT ALL PRIVILEGES ON asdesk_sogo.* TO '" + STORE_USER + "'@'127.0.0.1'")
            publish(targets['sogo.conf'], sogo_config(host, auth_secret, store_secret), 0o640, service_user.pw_gid)
            publish(targets['cache.service'], '''[Unit]
Description=ASDIG private SOGo session cache
[Service]
User=memcached
ExecStart=/usr/bin/memcached -l 127.0.0.1 -p 11212 -U 0 -m 64 -c 512
Restart=on-failure
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
[Install]
WantedBy=multi-user.target
''')
            publish(targets['sogod-override.conf'], '''[Unit]
Requires=asdesk-sogo-cache.service
After=asdesk-sogo-cache.service
[Service]
RuntimeDirectory=sogo
RuntimeDirectoryMode=0750
LogsDirectory=sogo
ExecStart=
ExecStart=/usr/sbin/sogod -WOWorkersCount 2 -WOPidFile /run/sogo/sogo.pid -WOLogFile /var/log/sogo/sogo.log
''')
            run(['/usr/bin/systemctl', 'daemon-reload'])
            run(['/usr/bin/systemctl', 'start', 'asdesk-sogo-cache', 'sogod'])
            for attempt in range(20):
                try:
                    connection = http.client.HTTPConnection('127.0.0.1', 20000, timeout=3)
                    connection.request('GET', '/SOGo/')
                    response = connection.getresponse()
                    content = response.read()
                    connection.close()
                    if response.status == 200 and b'sogo' in content.lower():
                        break
                except (OSError, http.client.HTTPException):
                    pass
                time.sleep(1)
            else:
                raise ValueError('SOGo login page did not become available.')
            # A listener on another interface must not expose the backend or cache.
            listeners = run(['/usr/sbin/ss', '-H', '-ltn'])
            for line in listeners.splitlines():
                fields = line.split()
                if len(fields) > 3 and fields[3].rsplit(':', 1)[-1] in ('20000', '11212') and not fields[3].startswith('127.0.0.1:'):
                    raise ValueError('SOGo backend or cache is exposed outside loopback.')
            publish(targets['nginx.conf'], nginx_config(web_host, certificate))
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            nginx_reloaded = True
            page = run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*',
                        '--location', '--max-redirs', '3', '--proto', '=https', '--proto-redir', '=https',
                        '--retry', '3', '--retry-all-errors', '--retry-delay', '1',
                        '--resolve', web_host + ':443:127.0.0.1', '--max-time', '15', 'https://' + web_host + '/'], timeout=80)
            if 'sogo' not in page.lower():
                raise ValueError('HTTPS did not return the SOGo login page.')
            run(['/usr/local/sbin/asdesk-mail-health'], timeout=90)
            publish(targets['community.repo'], '''[asdesk-sogo-community]
name=ASDIG SOGo official community EL9
baseurl=https://packages.sogo.nu/nightly/5/rhel/9/$basearch/
enabled=1
gpgcheck=1
sslverify=1
gpgkey=https://keys.openpgp.org/vks/v1/by-fingerprint/74FFC6D72B925A34B5D356BDF8A27B36A6E2EAE9
includepkgs=sogo* sope49*
''')
            publish(targets['mail-manager.py'], updated_worker, 0o644)
            run(['/usr/bin/systemctl', 'enable', 'asdesk-sogo-cache', 'sogod'])
            run(['/usr/bin/systemctl', 'enable', '--now', 'asdesk-sogo-cert-renew.timer'])
            # Publish readiness only after the backend, HTTPS and mail foundation pass.
            publish(marker, json.dumps({'url': 'https://' + web_host + '/', 'version': 1}) + '\n', 0o600)
            for name in ('verified-at', 'snapshot-at'):
                stamp = Path('/var/lib/asdesk-agent/mail-manager') / name
                if stamp.exists():
                    agent.root_owned(stamp, True)
                    stamp.unlink()
        except Exception:
            if changed:
                subprocess.run(['/usr/bin/systemctl', 'disable', '--now', 'sogod', 'asdesk-sogo-cache', 'asdesk-sogo-cert-renew.timer', 'asdesk-sogo-cert-renew.service'], capture_output=True)
                marker.unlink(missing_ok=True)
                for path in targets.values():
                    if path in originals:
                        content, mode, gid = originals[path]
                        publish(path, content.decode(), mode, gid)
                    elif path.exists():
                        path.unlink()
                subprocess.run(['/usr/bin/systemctl', 'daemon-reload'], capture_output=True)
                if nginx_reloaded:
                    subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], capture_output=True)
                print('Webmail stopped and deployment files restored. Any SOGo SQL resources and issued certificate retained for review; mail data preserved.', flush=True)
            raise
        print('SOGo login page and HTTPS verified: https://' + web_host + '/', flush=True)
        print('Sign in with a full existing mailbox address and its mailbox password. Browser login and sending/receiving still require testing.', flush=True)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        raise SystemExit('STOP: ' + str(error)) from None
