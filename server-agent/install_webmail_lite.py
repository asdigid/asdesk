#!/usr/bin/env python3
"""Install the reviewed AfterLogic release at a dedicated HTTPS website root."""
import argparse
from contextlib import nullcontext
import hashlib
import importlib.util
import ipaddress
import json
import os
from pathlib import Path, PurePosixPath
import pwd
import re
import secrets
import shutil
import stat
import subprocess
import sys
import time
import zipfile

PACKAGE_URL = 'https://afterlogic.org/download/webmail_php.zip'
PACKAGE_SHA256 = '9f66e71c0e2cab04bd828be26f40b3f4699e3b7d4b8e06f9e8bb5761cf34cee9'
VERSION = '9.8.8.build8-build-o3'
APP = Path('/opt/asdesk/webmail-lite')
WEBMAIL_HOME = Path('/var/lib/asdesk-webmail')
DATA = WEBMAIL_HOME / 'data'
USER = 'asdeskwebmail'
DB = 'asdesk_webmail'
DB_LOGIN = 'asdesk_webmail'
PHP = '/opt/remi/php84/root/usr/bin/php'
FPM = '/opt/remi/php84/root/usr/sbin/php-fpm'
SOCKET = '/var/opt/remi/php84/run/php-fpm/asdesk-webmail.sock'
SQL = ['/usr/bin/mariadb', '--no-defaults', '--protocol=socket', '--socket=/var/lib/mysql/mysql.sock',
       '--user=root', '--batch', '--raw', '--skip-column-names']


def archive_members(archive):
    infos = archive.infolist()
    names = set()
    total = 0
    if len(infos) > 52000:
        raise ValueError('Package contains too many entries.')
    for info in infos:
        path = PurePosixPath(info.filename)
        if (not info.filename or '\\' in info.filename or path.is_absolute() or
                '..' in path.parts or str(path) != info.filename.rstrip('/') or
                info.filename in names or stat.S_ISLNK(info.external_attr >> 16)):
            raise ValueError('Unsafe or duplicate package entry.')
        names.add(info.filename)
        total += info.file_size
        if total > 512 * 1024 * 1024 or info.flag_bits & 1:
            raise ValueError('Package exceeds size limit or contains encrypted entries.')
    required = {'index.php', 'system/autoload.php', 'vendor/autoload.php', 'data/settings/config.json', 'VERSION'}
    if not required.issubset(names) or archive.read('VERSION').decode().strip() != VERSION:
        raise ValueError('Unexpected WebMail Lite package layout or version.')
    return infos


def configure_settings(settings, secret):
    if not re.fullmatch(r'[a-f0-9]{64}', secret):
        raise ValueError('Invalid private service secret.')
    changes = {'DBType': 'MySQL', 'DBHost': '127.0.0.1', 'DBName': DB,
               'DBLogin': DB_LOGIN, 'DBPassword': secret, 'AdminLogin': '',
               'AdminPassword': '', 'SocketVerifySsl': True, 'RedirectToHttps': True,
               'EnableLogging': False, 'EnableEventLogging': False, 'LogPostView': False,
               'PasswordMinLength': 12}
    for key, value in changes.items():
        if key not in settings or not isinstance(settings[key], list) or len(settings[key]) < 2:
            raise ValueError('Unexpected application setting: ' + key)
        settings[key][0] = value
    return settings


def pool_config():
    return f'''[asdig_webmail_lite]
user = {USER}
group = {USER}
listen = {SOCKET}
listen.owner = nginx
listen.group = nginx
listen.mode = 0660
pm = ondemand
pm.max_children = 2
pm.process_idle_timeout = 15s
pm.max_requests = 500
clear_env = yes
security.limit_extensions = .php
request_terminate_timeout = 120s
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_flag[session.cookie_secure] = on
php_admin_flag[session.cookie_httponly] = on
php_admin_value[session.cookie_samesite] = Lax
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 25M
php_admin_value[post_max_size] = 30M
php_admin_value[error_reporting] = 22527
php_admin_value[error_log] = {WEBMAIL_HOME}/php-error.log
php_admin_value[upload_tmp_dir] = {WEBMAIL_HOME}/tmp
php_admin_value[sys_temp_dir] = {WEBMAIL_HOME}/tmp
php_admin_value[session.save_path] = {WEBMAIL_HOME}/sessions
php_admin_value[open_basedir] = {APP}:{WEBMAIL_HOME}:/etc/pki/tls:/etc/pki/ca-trust:/usr/share/zoneinfo
php_admin_value[cgi.fix_pathinfo] = 0
'''


def https_config(host):
    if not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}', host):
        raise ValueError('Invalid webmail hostname.')
    return rf'''server {{
    listen 443 ssl;
    server_name {host};
    root {APP};
    index index.php;
    ssl_certificate /etc/letsencrypt/live/asdig-webmail-lite/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/asdig-webmail-lite/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 30m;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    location / {{ try_files $uri $uri/ /index.php?$query_string; }}
    location ^~ /data {{ return 404; }}
    location ^~ /system/ {{ return 404; }}
    location ^~ /vendor/ {{ return 404; }}
    location ^~ /dev/ {{ return 404; }}
    location ^~ /adminpanel {{ return 404; }}
    location ~ /\. {{ return 404; }}
    location ~* /(?:[^/]*config[^/]*\.json|composer\.(?:json|lock)|package(?:-lock)?\.json)$ {{ return 404; }}
    location = /index.php {{
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param HTTPS on;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 120s;
        fastcgi_pass unix:{SOCKET};
    }}
    location ~ \.php(?:/|$) {{ return 404; }}
}}
'''


def initialize_php(mail_host):
    if not re.fullmatch(r'(?:[a-z0-9-]+\.)+[a-z]{2,63}', mail_host):
        raise ValueError('Invalid transport hostname.')
    return r'''<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
umask(0077);
chdir('/opt/asdesk/webmail-lite');
require 'system/autoload.php';
\Aurora\System\Api::Init(true);
\Aurora\System\Api::skipCheckUserRole(true);
// Initialization diagnostics stay in the private data directory, not the browser.
\Aurora\System\Api::GetSettings()->EnableLogging = true;
if (!\Aurora\System\Api::GetModule('Core')->CreateTables()) {
    throw new \RuntimeException('Webmail schema initialization failed; inspect private application logs.');
}
$count = \Aurora\Modules\Mail\Models\Server::query()->count();
if ($count === 0) {
    $id = \Aurora\System\Api::GetModule('Mail')->CreateServer(
        'ASDIG mail', '__MAIL_HOST__', 993, true,
        '__MAIL_HOST__', 465, true,
        \Aurora\Modules\Mail\Enums\SmtpAuthType::UseUserCredentials,
        '*', true, false, 4190, '', '', true
    );
    if (!$id) { throw new \RuntimeException('Webmail mail-server creation failed.'); }
} elseif ($count === 1) {
    $server = \Aurora\Modules\Mail\Models\Server::query()->first();
    if ($server->IncomingServer !== '__MAIL_HOST__' || $server->OutgoingServer !== '__MAIL_HOST__'
        || (int) $server->IncomingPort !== 993 || (int) $server->OutgoingPort !== 465
        || !$server->IncomingUseSsl || !$server->OutgoingUseSsl
        || $server->SmtpAuthType !== \Aurora\Modules\Mail\Enums\SmtpAuthType::UseUserCredentials
        || trim($server->Domains) !== '*' || !$server->UseFullEmailAddressAsLogin) {
        throw new \RuntimeException('Existing webmail mail-server settings differ; no changes applied.');
    }
} else { throw new \RuntimeException('Unexpected webmail mail-server records.'); }
echo "Webmail schema and authenticated TLS mail-server settings verified.\n";
'''.replace('__MAIL_HOST__', mail_host)


def main(argv=None, *, queue_locked=False):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', required=True, action='store_true')
    parser.add_argument('--hostname', required=True)
    parser.add_argument('--email', required=True)
    parser.add_argument('--package', type=Path)
    args = parser.parse_args(argv)
    if os.geteuid() != 0:
        raise ValueError('Run as root.')
    stage = Path(__file__).absolute().parent
    def trusted(path):
        for part in (path, *path.parents):
            info = part.lstat()
            if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError('Untrusted root installation path: ' + str(part))
    def load(name, path):
        trusted(path)
        spec = importlib.util.spec_from_file_location(name, path)
        module = importlib.util.module_from_spec(spec)
        sys.modules[name] = module
        spec.loader.exec_module(module)
        return module
    trusted(Path(__file__).absolute())
    common = load('asdig_webmail_installer_common', stage / 'configure_sogo.py')
    agent = load('asdig_webmail_installer_agent', Path('/usr/local/libexec/asdesk-agent/agent.py'))
    interface = load('asdig_webmail_installer_ui', stage / 'update_webmail_lite_ui.py')
    for asset in interface.SOURCES:
        trusted(stage / asset)
    host = common.hostname(args.hostname)
    email = common.certificate_email(args.email)
    with (nullcontext(True) if queue_locked else agent.queue_lock('WebMail Lite installation', foreground=True, timeout=60)) as acquired:
        if not acquired:
            raise ValueError('Another server operation is busy.')
        backup = Path('/root') / ('asdig-webmail-lite-before-' + time.strftime('%Y%m%d-%H%M%S') + '-' + secrets.token_hex(4))
        backup.mkdir(mode=0o700)
        print('Private deployment log: ' + str(backup), flush=True)
        def run(command, input=None, timeout=90):
            result = subprocess.run(command, input=input, text=True, capture_output=True, timeout=timeout)
            with (backup / 'commands.log').open('a') as log:
                log.write(result.stdout + result.stderr)
            if result.returncode:
                detail = (' ' + result.stderr.strip()[:1000]) if command[0] == '/usr/bin/curl' else ''
                raise ValueError('Command failed: ' + command[0] + '; inspect private commands.log.' + detail)
            return result.stdout.strip()
        def sql(query):
            return run(SQL, query + ';\n')
        def publish(path, content, mode=0o644, uid=0, gid=0):
            temp = path.with_name('.' + path.name + '-' + secrets.token_hex(8))
            try:
                agent.create_file(temp, content, mode)
                os.chmod(temp, mode)
                os.chown(temp, uid, gid)
                os.replace(temp, path)
            finally:
                temp.unlink(missing_ok=True)
        run(['/usr/local/sbin/asdesk-mail-health'])
        foundation_file = Path('/etc/asdesk-mail/foundation.json')
        agent.root_owned(foundation_file, True)
        foundation = json.loads(foundation_file.read_text())
        transport = common.hostname(foundation['hostname'])
        addresses = run(['/usr/bin/dig', '@1.1.1.1', host, 'A', '+short']).splitlines()
        detected = set()
        for address in addresses:
            try:
                detected.add(str(ipaddress.IPv4Address(address)))
            except ValueError:
                pass
        if detected != {foundation['server_ip']}:
            raise ValueError('Public DNS for ' + host + ' must point only to ' + foundation['server_ip'] + '. No DNS records were changed.')
        ipv6 = run(['/usr/bin/dig', '@1.1.1.1', host, 'AAAA', '+short'])
        if ':' in ipv6:
            raise ValueError('Review webmail IPv6 HTTPS routing before this IPv4 installation.')
        run(['/usr/sbin/nginx', '-t'])
        nginx = run(['/usr/sbin/nginx', '-T'])
        if common.conflicting_host(nginx, host, 80) or common.conflicting_host(nginx, host):
            raise ValueError('An existing website uses this hostname; it will not be overwritten.')
        required = ['curl', 'dom', 'fileinfo', 'iconv', 'intl', 'json', 'mbstring', 'mysqli', 'mysqlnd', 'openssl', 'pdo_mysql', 'session', 'xml', 'zip', 'gd']
        modules = {name.lower() for name in run([PHP, '-m']).splitlines()}
        missing = sorted(set(required) - modules)
        if missing:
            packages = {'curl': 'common', 'dom': 'xml', 'xml': 'xml', 'intl': 'intl', 'mbstring': 'mbstring', 'mysqli': 'mysqlnd', 'mysqlnd': 'mysqlnd', 'pdo_mysql': 'mysqlnd', 'zip': 'pecl-zip', 'gd': 'gd'}
            if any(name not in packages for name in missing):
                raise ValueError('Missing required PHP extensions: ' + ', '.join(missing))
            run(['/usr/bin/dnf', '-y', 'install'] + sorted({'php84-php-' + packages[name] for name in missing}), timeout=300)
            modules = {name.lower() for name in run([PHP, '-m']).splitlines()}
            if set(required) - modules:
                raise ValueError('Required PHP extensions are still unavailable; no application deployed.')
        run([FPM, '-t'])
        agent.trusted_chain(APP.parent)
        if shutil.disk_usage(APP.parent).free < 700 * 1024 * 1024 or shutil.disk_usage('/var/lib').free < 300 * 1024 * 1024:
            raise ValueError('Insufficient free space for the release and private application data.')
        receipt_file = agent.STATE / 'webmail-lite-install.json'
        receipt = None
        if receipt_file.exists():
            agent.root_owned(receipt_file, True)
            receipt = json.loads(receipt_file.read_text())
            if receipt.get('status') != 'failed' or receipt.get('host') != host or receipt.get('package') != PACKAGE_SHA256:
                raise ValueError('Existing WebMail Lite installation requires review.')
        targets = [Path('/etc/nginx/conf.d/asdesk-webmail-lite.conf'),
                   Path('/etc/opt/remi/php84/php-fpm.d/asdesk-webmail-lite.conf'),
                   Path('/etc/systemd/system/asdig-webmail-lite-renew.service'),
                   Path('/etc/systemd/system/asdig-webmail-lite-renew.timer')]
        for path in targets:
            trusted(path.parent)
            if path.exists() or path.is_symlink():
                raise ValueError('Existing deployment file requires review: ' + str(path))
        if receipt is None:
            if APP.exists() or WEBMAIL_HOME.exists():
                raise ValueError('An existing application or private data directory will not be adopted.')
            try:
                pwd.getpwnam(USER)
            except KeyError:
                pass
            else:
                raise ValueError('An existing Unix account will not be adopted.')
            if sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='asdesk_webmail'") != '0' or sql("SELECT COUNT(*) FROM mysql.user WHERE BINARY User=BINARY 'asdesk_webmail'") != '0':
                raise ValueError('Existing WebMail Lite SQL resources will not be adopted.')
        else:
            identity = pwd.getpwnam(USER)
            if identity.pw_uid != receipt['uid'] or identity.pw_dir != str(WEBMAIL_HOME) or identity.pw_shell != '/sbin/nologin':
                raise ValueError('Recovery Unix identity differs from the installer receipt.')
            rows = sql("SELECT Host,plugin,authentication_string FROM mysql.user WHERE BINARY User=BINARY 'asdesk_webmail'").splitlines()
            if rows != ['127.0.0.1\tmysql_native_password\t' + common.native_password(receipt['secret'])]:
                raise ValueError('Recovery SQL identity differs from the installer receipt.')
            grants = sql("SHOW GRANTS FOR 'asdesk_webmail'@'127.0.0.1'").lower().replace('`', '').splitlines()
            if any('with grant option' in line for line in grants) or {line.split(' to ', 1)[0] for line in grants} != {'grant usage on *.*', 'grant all privileges on asdesk_webmail.*'}:
                raise ValueError('Recovery SQL privileges differ.')
            actual = {}
            for path in APP.rglob('*'):
                trusted(path)
                if path.is_file():
                    actual[str(path.relative_to(APP))] = hashlib.sha256(path.read_bytes()).hexdigest()
            if actual != receipt.get('code_hashes'):
                raise ValueError('Application code changed after the failed deployment; no files overwritten.')
        package = args.package
        if receipt is None:
            if package:
                trusted(package.absolute())
            else:
                package = backup / 'webmail-lite.zip'
                print('Downloading the pinned official WebMail Lite release.', flush=True)
                run(['/usr/bin/curl', '--fail', '--location', '--proto', '=https', '--proto-redir', '=https', '--max-time', '300', PACKAGE_URL, '-o', str(package)], timeout=310)
            if hashlib.sha256(package.read_bytes()).hexdigest() != PACKAGE_SHA256:
                raise ValueError('Package checksum differs from the reviewed release; nothing extracted.')
            with zipfile.ZipFile(package) as archive:
                archive_members(archive)
        webroot = Path('/var/www/asdesk-webmail-lite-acme')
        agent.trusted_chain(webroot)
        webroot.mkdir(mode=0o755, exist_ok=True)
        os.chmod(webroot, 0o755)
        http = f'''server {{
    listen 80;
    server_name {host};
    location ^~ /.well-known/acme-challenge/ {{ root {webroot}; }}
    location / {{ return 301 https://{host}$request_uri; }}
}}
'''
        changed = False
        try:
            changed = True
            publish(targets[0], http)
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            certbot = shutil.which('certbot')
            if not certbot or not re.fullmatch(r'/[A-Za-z0-9_./-]+', certbot):
                raise ValueError('Certbot executable is unavailable.')
            trusted(Path(certbot).resolve())
            certificate = Path('/etc/letsencrypt/live/asdig-webmail-lite/fullchain.pem')
            if not certificate.exists():
                print(f'Obtaining the HTTPS certificate for {host}.', flush=True)
                run([certbot, 'certonly', '--webroot', '-w', str(webroot), '--cert-name', 'asdig-webmail-lite',
                     '-d', host, '--non-interactive', '--agree-tos', '--email', email,
                     '--deploy-hook', '/usr/bin/systemctl reload nginx'], timeout=180)
            match = run(['/usr/bin/openssl', 'x509', '-in', str(certificate), '-checkhost', host, '-noout'])
            if 'does match certificate' not in match:
                raise ValueError('Existing certificate does not cover the requested webmail host.')
            run(['/usr/bin/openssl', 'x509', '-in', str(certificate), '-checkend', '86400', '-noout'])
            if receipt is None:
                run(['/usr/sbin/useradd', '--system', '--user-group', '--no-create-home', '--home-dir', str(WEBMAIL_HOME), '--shell', '/sbin/nologin', USER])
                identity = pwd.getpwnam(USER)
                APP.mkdir(mode=0o755)
                WEBMAIL_HOME.mkdir(mode=0o700)
                with zipfile.ZipFile(package) as archive:
                    for entry in archive_members(archive):
                        relative = PurePosixPath(entry.filename)
                        dest = (WEBMAIL_HOME / relative) if relative.parts[0] == 'data' else (APP / relative)
                        if entry.is_dir():
                            dest.mkdir(mode=0o755, parents=True, exist_ok=True)
                        else:
                            dest.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
                            with archive.open(entry) as source, dest.open('xb') as output:
                                shutil.copyfileobj(source, output)
                            dest.chmod(0o644)
                for path in [APP, *APP.rglob('*')]:
                    os.chmod(path, 0o755 if path.is_dir() else 0o644)
                for name in ('tmp', 'sessions'):
                    (WEBMAIL_HOME / name).mkdir(mode=0o700)
                secret = secrets.token_hex(32)
                settings_file = DATA / 'settings/config.json'
                settings = configure_settings(json.loads(settings_file.read_text()), secret)
                settings_file.write_text(json.dumps(settings, indent=2))
                for module in ('AdminAuth', 'AdminPanelWebclient', 'TenantAdminPanelWebclient', 'LogsViewerWebclient', 'MailMasterPassword', 'ChangePasswordWebclient', 'OfficeDocumentViewer'):
                    file = DATA / 'settings/modules' / (module + '.config.json')
                    if file.exists():
                        module_settings = json.loads(file.read_text())
                        module_settings['Disabled'][0] = True
                        file.write_text(json.dumps(module_settings, indent=2))
                publish(APP / 'inc_settings_path.php', "<?php\n$dataPath = '/var/lib/asdesk-webmail/data';\n")
                publish(APP / 'asdesk-initialize.php', initialize_php(transport))
                for path in [WEBMAIL_HOME, *WEBMAIL_HOME.rglob('*')]:
                    os.chown(path, identity.pw_uid, identity.pw_gid)
                    os.chmod(path, 0o700 if path.is_dir() else 0o600)
                sql('CREATE DATABASE asdesk_webmail CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
                sql("CREATE USER 'asdesk_webmail'@'127.0.0.1' IDENTIFIED VIA mysql_native_password USING '" + common.native_password(secret) + "'")
                sql("GRANT ALL PRIVILEGES ON asdesk_webmail.* TO 'asdesk_webmail'@'127.0.0.1'")
                receipt = {'status': 'failed', 'host': host, 'package': PACKAGE_SHA256, 'uid': identity.pw_uid,
                           'secret': secret, 'code_hashes': {str(path.relative_to(APP)): hashlib.sha256(path.read_bytes()).hexdigest() for path in APP.rglob('*') if path.is_file()}}
                publish(receipt_file, json.dumps(receipt), 0o600)
            run(['/usr/sbin/runuser', '-u', USER, '--', PHP, '-d', 'display_errors=0', '-d', 'error_reporting=22527', str(APP / 'asdesk-initialize.php')], timeout=180)
            publish(targets[1], pool_config())
            run([FPM, '-t'])
            run(['/usr/bin/systemctl', 'reload', 'php84-php-fpm'])
            publish(targets[0], http + https_config(host))
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            curl = ['/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--resolve', host + ':443:127.0.0.1',
                    '--retry', '3', '--retry-all-errors', '--retry-delay', '1', '--max-time', '15']
            page = run(curl + ['--fail', 'https://' + host + '/'], timeout=80)
            if 'afterlogic' not in page.lower() or '<html' not in page.lower():
                raise ValueError('HTTPS did not return the WebMail Lite login page.')
            for path in ('/data/settings/config.json', '/system/Api.php', '/vendor/autoload.php', '/adminpanel/', '/asdesk-initialize.php', '/inc_settings_path.php'):
                code = run(curl + ['-o', '/dev/null', '-w', '%{http_code}', 'https://' + host + path], timeout=80)
                if code != '404':
                    raise ValueError('A private application path was not blocked: ' + path)
            publish(targets[2], f'''[Unit]
Description=Renew the WebMail Lite certificate when due
After=network-online.target nginx.service
[Service]
Type=oneshot
ExecStart={certbot} renew --cert-name asdig-webmail-lite --quiet
ExecStartPost=/usr/bin/systemctl reload nginx
''')
            publish(targets[3], '''[Unit]
Description=Check WebMail Lite certificate renewal twice daily
[Timer]
OnCalendar=*-*-* 00,12:00:00
RandomizedDelaySec=3600
Persistent=true
[Install]
WantedBy=timers.target
''')
            run(['/usr/bin/systemctl', 'daemon-reload'])
            run(['/usr/bin/systemctl', 'enable', '--now', 'asdig-webmail-lite-renew.timer'])
            run(['/usr/local/sbin/asdesk-mail-health'])
            receipt = interface.apply_ui(agent, stage, host, run, allow_pending=True)
            receipt['status'] = 'ready'
            publish(receipt_file, json.dumps(receipt), 0o600)
        except Exception:
            if changed:
                subprocess.run(['/usr/bin/systemctl', 'disable', '--now', 'asdig-webmail-lite-renew.timer'], capture_output=True)
                for path in targets:
                    path.unlink(missing_ok=True)
                subprocess.run(['/usr/bin/systemctl', 'daemon-reload'], capture_output=True)
                subprocess.run([FPM, '-t'], capture_output=True)
                subprocess.run(['/usr/bin/systemctl', 'reload', 'php84-php-fpm'], capture_output=True)
                subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], capture_output=True)
                print('New webmail deployment withdrawn; its private data, SQL resources and certificate retained. Existing mail services and SOGo were preserved.', flush=True)
            raise
        print('WebMail Lite ' + VERSION + ' deployed at https://' + host + '/', flush=True)
        print('Sign in with an existing full mailbox address and mailbox password. Browser login, sending and receiving still need verification.', flush=True)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        raise SystemExit('STOP: ' + str(error)) from None
