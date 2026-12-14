"""Install and verify optional local database engines for the ASDesk settings worker."""

import fcntl
import json
import os
from pathlib import Path
import re
import secrets
import stat
import subprocess
import tempfile
import time

import agent
import database_engine_setup
import mongodb_manager
import mongodb_setup
import server_tools

SYSTEMCTL = '/usr/bin/systemctl'
NGINX = '/usr/sbin/nginx'
PODMAN = '/usr/bin/podman'
PGADMIN_UNIT = 'asdesk-pgadmin.service'
PGADMIN_IMAGE = 'docker.io/dpage/pgadmin4:9.20'
PGADMIN_DIR = Path('/etc/asdesk/pgadmin')
PGADMIN_LOCATIONS = Path('/etc/nginx/asdesk-database-pgadmin.locations')
DATABASES = {'mongodb': 'MongoDB', 'postgresql': 'PostgreSQL and pgAdmin'}


def run(*args, timeout=30, **kwargs):
    return subprocess.run(args, check=True, timeout=timeout, env=agent.ENV, **kwargs)


def present(*args):
    return subprocess.run(args, env=agent.ENV, stdout=subprocess.DEVNULL,
                          stderr=subprocess.DEVNULL, timeout=10).returncode == 0


def package(name):
    if not present('/usr/bin/rpm', '-q', name):
        run('/usr/bin/dnf', '-y', 'install', name, timeout=900)


def stable_file(path, content, mode):
    agent.trusted_chain(path)
    if path.exists():
        if path.read_text() != content:
            raise ValueError(f'Existing configuration requires review: {path.name}.')
    else:
        agent.create_file(path, content, mode)
    path.chmod(mode)


def mongo(progress):
    if not present('/usr/bin/rpm', '-q', 'mongodb-org-server'):
        server_tools.configure_mongodb_repo()
        package('mongodb-org')
    progress('verification', 'Verifying local MongoDB authentication and ASDesk access…')
    mongodb_manager.private_directory(mongodb_manager.STATE)

    if mongodb_manager.CREDENTIALS.exists():
        run(SYSTEMCTL, 'start', 'mongod.service')
        mongodb_manager.shell('verify', mongodb_manager.read_json(mongodb_manager.CREDENTIALS))
        run(SYSTEMCTL, 'enable', 'mongod.service')
    else:
        saved = Path('/root/asdesk/mongodb-administrator.json')
        agent.trusted_chain(saved)
        if not saved.exists():
            agent.create_file(saved, json.dumps({
                'username': 'asdesk_database_admin',
                'password': secrets.token_urlsafe(36),
            }), 0o600)
        credentials = mongodb_manager.read_json(saved)
        mongodb_setup.setup(credentials)
        mongodb_manager.connect(credentials)

    listeners = run('/usr/sbin/ss', '-H', '-ltn', 'sport = :27017', capture_output=True, text=True).stdout.splitlines()
    if not listeners or any(line.split()[-2] != '127.0.0.1:27017' for line in listeners):
        raise ValueError('MongoDB is not listening exclusively on IPv4 loopback.')


def mongonaut(hostname, progress):
    if hostname == 'jkt.asdesk.web.id':
        progress('install', 'Setting up Mongonaut…')
        package('podman')
        tools = Path(__file__).with_name('client-tools')
        for script, timeout in (('build-mongonaut.sh', 1200), ('install-admin-mongonaut.sh', 180)):
            path = tools / script
            agent.trusted_chain(path)
            run('/usr/bin/bash', str(path), timeout=timeout)
        host = 'manage.asdesk.web.id'
    else:
        host = 'manage.xkar.web.id'
    progress('verification', 'Verifying the Mongonaut HTTPS gateway…')
    run(SYSTEMCTL, 'is-active', '--quiet', 'asdesk-mongoadmin-admin.service')
    for _ in range(8):
        if tool_http_status(f'https://{host}:2087/mongoadmin/', loopback_host=host) in ('401', '403', '302'):
            return
        time.sleep(1)
    raise ValueError('The Mongonaut HTTPS gateway did not require sign-in.')

def tool_http_status(url, headers=None, loopback_host=None):
    arguments = ['/usr/bin/curl', '-q', '--noproxy', '*', '--max-time', '5',
                 '--silent', '--show-error', '--output', '/dev/null', '--write-out', '%{http_code}']
    if loopback_host:
        arguments += ['--resolve', f'{loopback_host}:2087:127.0.0.1']
    if headers is not None:
        arguments += ['--header', '@/dev/stdin']
    response = run(*arguments, url, input=headers, capture_output=True, text=True)
    return response.stdout


def pgadmin_verify(host, secret_path):
    agent.root_owned(secret_path, True)
    secret = secret_path.read_text().strip()
    headers = f'AsdigPgadminUser: asdig-admin-1@{host}\nAsdigPgadminSecret: {secret}\n'
    for _ in range(30):
        try:
            if (tool_http_status('http://127.0.0.1:15050/_asdig_identity_check', headers) == '204'
                    and tool_http_status('http://127.0.0.1:15050/_asdig_identity_check') == '403'):
                return
        except subprocess.SubprocessError:
            pass
        time.sleep(2)
    raise ValueError('pgAdmin did not pass the local identity and anonymous-access checks.')


def pgadmin_gateway(host, site, secret):
    agent.trusted_chain(site)
    current = site.read_text()
    include = f'    include {PGADMIN_LOCATIONS};\n'
    if include in current:
        return
    marker = f'    server_name {host};\n'
    matches = list(re.finditer(r'(?ms)^server \{\n[^{}]*?^[ \t]*listen[^\n]*\b2087\s+ssl[^\n]*;[^{}]*?' + re.escape(marker), current))
    if len(matches) != 1:
        raise ValueError('Could not locate the panel HTTPS listener for pgAdmin.')
    position = matches[0].end()
    candidate = current[:position] + include + current[position:]
    info = site.stat()

    def publish(text):
        with tempfile.NamedTemporaryFile(mode='w', dir=site.parent, delete=False) as output:
            path = Path(output.name)
            try:
                output.write(text)
                output.flush()
                os.fchown(output.fileno(), info.st_uid, info.st_gid)
                os.fchmod(output.fileno(), stat.S_IMODE(info.st_mode))
                path.replace(site)
            finally:
                path.unlink(missing_ok=True)
        run('/usr/sbin/restorecon', str(site))

    medina = host == 'manage.xkar.web.id'
    panel = '/opt/asdig/desk' if medina else '/opt/asdesk/panel'
    php_socket = 'asdesk.sock' if medina else 'asdesk-panel.sock'
    stable_file(PGADMIN_LOCATIONS, f'''location = /pgadmin {{ return 308 /pgadmin/; }}
location ^~ /pgadmin/ {{
    auth_request /_asdesk_pgadmin_admin_auth;
    auth_request_set $pgadmin_admin_id $upstream_http_x_asdig_pma_admin;
    proxy_pass http://127.0.0.1:15050/;
    proxy_redirect off;
    proxy_set_header Host $http_host;
    proxy_set_header X-Script-Name /pgadmin;
    proxy_set_header X-Scheme https;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header X-Forwarded-Host $http_host;
    proxy_set_header X-Forwarded-Port $server_port;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header Authorization "";
    proxy_set_header AsdigPgadminUser "asdig-admin-$pgadmin_admin_id@{host}";
    proxy_set_header AsdigPgadminSecret "{secret}";
    proxy_set_header Cookie "asdig_pga4_session=$cookie_asdig_pga4_session";
    proxy_cookie_path ~^/$ /pgadmin/;
}}
location = /_asdesk_pgadmin_admin_auth {{
    internal;
    include fastcgi_params;
    fastcgi_pass unix:/var/opt/remi/php84/run/php-fpm/{php_socket};
    fastcgi_pass_request_body off;
    fastcgi_param CONTENT_LENGTH "";
    fastcgi_param SCRIPT_FILENAME {panel}/public/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param REQUEST_URI /admin/phpmyadmin/authorize;
    fastcgi_param QUERY_STRING "";
    fastcgi_param REQUEST_METHOD GET;
    fastcgi_param HTTP_HOST $http_host;
    fastcgi_param HTTP_COOKIE $http_cookie;
    fastcgi_param HTTPS on;
}}
''', 0o600)
    run('/usr/sbin/restorecon', str(PGADMIN_LOCATIONS))
    try:
        publish(candidate)
        run(NGINX, '-t')
        run(SYSTEMCTL, 'reload', 'nginx.service')
        verify_pgadmin_gateway(host)
    except Exception:
        publish(current)
        run(NGINX, '-t')
        run(SYSTEMCTL, 'reload', 'nginx.service')
        raise


def verify_pgadmin_gateway(host):
    for _ in range(8):
        if tool_http_status(f'https://{host}:2087/pgadmin/', loopback_host=host) in ('401', '403'):
            return
        time.sleep(1)
    raise ValueError('The pgAdmin HTTPS gateway did not reject an unauthenticated request.')


def pgadmin(hostname, progress):
    if hostname == 'medina.xkar.web.id':
        host = 'manage.xkar.web.id'
        site = Path('/etc/nginx/conf.d/asdesk-manage-panel.conf')
        existing_key = Path('/etc/asdesk-pgadmin-sso.key')
        if existing_key.is_file():
            run(SYSTEMCTL, 'start', PGADMIN_UNIT)
            progress('verification', 'Verifying pgAdmin and its HTTPS gateway…')
            pgadmin_verify(host, existing_key)
            verify_pgadmin_gateway(host)
            return
    else:
        host = 'manage.asdesk.web.id'
        site = Path('/etc/nginx/conf.d/asdesk-panel-hostnames.conf')
    agent.root_owned(site)
    unit = Path('/etc/systemd/system') / PGADMIN_UNIT
    config = PGADMIN_DIR / 'config_local.py'
    proxy_secret = PGADMIN_DIR / 'proxy-secret'
    password = PGADMIN_DIR / 'bootstrap-password'
    if unit.exists() and not proxy_secret.is_file():
        raise ValueError('Existing pgAdmin service is not managed by this installer.')

    package('podman')
    if not present(PODMAN, 'image', 'exists', PGADMIN_IMAGE):
        run(PODMAN, 'pull', PGADMIN_IMAGE, timeout=600)
    agent.trusted_chain(PGADMIN_DIR)
    PGADMIN_DIR.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(PGADMIN_DIR, True)
    for path in (proxy_secret, password):
        if not path.exists():
            agent.create_file(path, secrets.token_hex(32) + '\n', 0o600)
        agent.root_owned(path, True)
    for name, path in (('asdesk-pgadmin-proxy', proxy_secret), ('asdesk-pgadmin-bootstrap', password)):
        if not present(PODMAN, 'secret', 'exists', name):
            run(PODMAN, 'secret', 'create', name, str(path))
    template = Path(__file__).with_name('pgadmin_admin_config.py.in')
    agent.root_owned(template)
    config_text = template.read_text()
    agent.trusted_chain(config)
    upgrade_config = config.is_file() and config.read_text() == config_text.replace('MASTER_PASSWORD_REQUIRED = False\n', '')
    if upgrade_config:
        with tempfile.NamedTemporaryFile(mode='w', dir=config.parent, delete=False) as pending:
            candidate = Path(pending.name)
            try:
                pending.write(config_text)
                pending.flush()
                os.fchmod(pending.fileno(), 0o644)
                candidate.replace(config)
            finally:
                candidate.unlink(missing_ok=True)
        run('/usr/sbin/restorecon', str(config))
    else:
        stable_file(config, config_text, 0o644)
    stable_file(unit, f'''[Unit]
Description=ASDesk administrator pgAdmin
After=postgresql.service
Requires=postgresql.service

[Service]
Restart=on-failure
RestartSec=5
ExecStart={PODMAN} run --rm --pull=never --name asdesk-pgadmin --network host --user 5050:5050 --security-opt=no-new-privileges --cap-drop=all --secret asdesk-pgadmin-proxy,uid=5050,gid=5050,mode=0400 --secret asdesk-pgadmin-bootstrap,uid=5050,gid=5050,mode=0400 -e PGADMIN_DEFAULT_EMAIL=asdig-bootstrap@{host} -e PGADMIN_DEFAULT_PASSWORD_FILE=/run/secrets/asdesk-pgadmin-bootstrap -e PGADMIN_DISABLE_POSTFIX=1 -e PGADMIN_LISTEN_ADDRESS=127.0.0.1 -e PGADMIN_LISTEN_PORT=15050 -v {config}:/pgadmin4/config_local.py:ro,Z -v asdesk-pgadmin-data:/var/lib/pgadmin:U {PGADMIN_IMAGE}
ExecStop={PODMAN} stop --ignore --time 10 asdesk-pgadmin

[Install]
WantedBy=multi-user.target
''', 0o644)
    run(SYSTEMCTL, 'daemon-reload')
    run(SYSTEMCTL, 'restart' if upgrade_config else 'start', PGADMIN_UNIT)
    progress('verification', 'Verifying pgAdmin and its HTTPS gateway…')
    pgadmin_verify(host, proxy_secret)
    pgadmin_gateway(host, site, proxy_secret.read_text().strip())
    verify_pgadmin_gateway(host)
    run(SYSTEMCTL, 'enable', PGADMIN_UNIT)


def activate(worker, engine, actor):
    sql = worker.a.sql
    quote = worker.a.sql_text
    sql("START TRANSACTION; SELECT id FROM server_settings_states WHERE id=1 FOR UPDATE;"
        "INSERT INTO asdig_general_settings_revisions (administrator_email,database_engines,saved_by,created_at) "
        "SELECT (SELECT administrator_email FROM asdig_general_settings_revisions ORDER BY id DESC LIMIT 1), "
        "JSON_ARRAY_APPEND(engines,'$'," + quote(engine) + "), " + str(actor) + ",UTC_TIMESTAMP() "
        "FROM (SELECT COALESCE((SELECT database_engines FROM asdig_general_settings_revisions "
        "WHERE database_engines IS NOT NULL ORDER BY id DESC LIMIT 1),'[]') AS engines) AS selection "
        "WHERE NOT JSON_CONTAINS(engines,JSON_QUOTE(" + quote(engine) + ")); COMMIT;")


def apply(worker, payload, actor):
    engines = payload.get('engines') if isinstance(payload, dict) else None
    if not isinstance(engines, list) or not 1 <= len(engines) <= 2 or any(
            not isinstance(engine, str) or engine not in DATABASES for engine in engines) or len(set(engines)) != len(engines):
        raise ValueError('Invalid optional database engine selection.')
    hostname = os.uname().nodename
    if hostname not in ('jkt.asdesk.web.id', 'medina.xkar.web.id'):
        raise ValueError('Automatic database setup does not recognize this server.')
    lock_path = '/run/asdesk-server-tools.lock'
    descriptor = os.open(lock_path, os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    with os.fdopen(descriptor, 'r+') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('Another maintenance operation is running. Select the engines and save again afterward.') from None
        if server_tools.dnf_busy(server_tools.unit_status(server_tools.DNF_UNIT)) or server_tools.reboot_pending():
            raise ValueError('Wait for the package transaction or scheduled reboot before retrying.')
        failures = []
        for engine in engines:
            worker.progress('install', f'Setting up {DATABASES[engine]}…')
            try:
                if engine == 'mongodb':
                    mongo(worker.progress)
                    mongonaut(hostname, worker.progress)
                else:
                    package('postgresql-server')
                    database_engine_setup.setup_postgresql()
                    worker.progress('verification', 'Checking the local PostgreSQL connection…')
                    if server_tools.postgresql_query('SELECT 1;').strip() != '1':
                        raise ValueError('PostgreSQL failed its authenticated local query.')
                    worker.progress('install', 'Setting up pgAdmin…')
                    pgadmin(hostname, worker.progress)
                activate(worker, engine, actor)
            except Exception as error:
                print(f'{DATABASES[engine]}: {error}', flush=True)
                failures.append(f'{DATABASES[engine]}: {error}')
    if failures:
        raise ValueError('Setup incomplete. ' + ' '.join(failures) + ' Select the engine and save to retry.')
    return 'Verified and enabled ' + ' and '.join(DATABASES[engine] for engine in engines) + '.'
