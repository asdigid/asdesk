#!/usr/bin/env python3
"""Root-only ASDIG website provisioning. Never execute application code as root."""
import argparse
import base64
from contextlib import contextmanager
import dataclasses
import fcntl
import grp
import hashlib
import html
import ipaddress
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import socket
import stat
import subprocess
import sys
import time
from typing import Optional

CONFIG = Path('/etc/asdesk-agent/config.json')
STATE = Path('/var/lib/asdesk-agent')
NGINX_SITES = Path('/etc/nginx/conf.d')
DB_CONFIG = Path('/root/asdesk/database.cnf')
ACME = Path('/var/www/asdesk-acme')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'}
RESERVED = set('root asdesk nginx apache mysql named postfix dovecot vmail mail daemon bin sys sync shutdown halt nobody dbus polkitd rpc sshd chrony systemd ftp operator ntp'.split())


class Refused(Exception):
    pass


class HealthIdentityError(Refused):
    pass


def run(args, timeout=60):
    result = subprocess.run(args, capture_output=True, text=True, timeout=timeout, env=ENV, check=False)
    if result.returncode:
        raise Refused('Command failed: '+args[0]+' '+(args[1] if len(args) > 1 else '')+'; '+(result.stderr or result.stdout)[-600:])
    return result.stdout


def sql_text(value):
    """Give text literals an explicit collation instead of inheriting server defaults."""
    encoded = str(value).encode('utf-8').hex()
    return "(CONVERT(X'" + encoded + "' USING utf8mb4) COLLATE utf8mb4_unicode_ci)"


def sql(query):
    args = ['/usr/bin/mariadb', '--defaults-extra-file='+str(DB_CONFIG), '--batch',
            '--binary-mode', '--raw', '--skip-column-names', 'asdesk_panel']
    result = subprocess.run(args, input=query+'\n', capture_output=True, text=True,
                            timeout=30, env=ENV, check=False)
    if result.returncode:
        raise Refused('MariaDB query failed: '+(result.stderr or result.stdout)[-600:])
    return result.stdout.strip()


def root_owned(path, private=False):
    info = path.lstat()
    if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise Refused('Not a root-owned, non-writable trusted path: '+str(path))
    if private and info.st_mode & 0o077:
        raise Refused('Private file/directory permissions required: '+str(path))


def trusted_chain(path):
    """All existing ancestors must be root-controlled and not symlinks."""
    for component in reversed([path]+list(path.parents)):
        if component.exists() or component.is_symlink():
            root_owned(component)


def create_file(path, text, mode=0o640):
    descriptor = os.open(str(path), os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode)
    with os.fdopen(descriptor, 'w') as stream:
        stream.write(text)


WORKER_LABELS = {'worker.py': 'account worker', 'domains.py': 'domain worker', 'dns_manager.py': 'DNS worker',
                 'sql_manager.py': 'database worker', 'mail_manager.py': 'mail worker',
                 'server_settings.py': 'server settings worker', 'service_ssl.py': 'certificate renewal worker', 'agent.py': 'manual provisioning worker'}


def process_identity(pid):
    try:
        return Path('/proc/sys/kernel/random/boot_id').read_text().strip() + ':' + Path('/proc/' + str(pid) + '/stat').read_text().rsplit(') ', 1)[1].split()[19]
    except (OSError, IndexError):
        return None


def queue_waiters():
    directory = STATE / 'queue-waiters'
    directory.mkdir(mode=0o700, exist_ok=True)
    trusted_chain(directory)
    root_owned(directory, True)
    live = []
    for path in directory.iterdir():
        if not re.fullmatch(r'[0-9]+-[0-9]+\.json', path.name):
            continue
        try:
            root_owned(path, True)
            data = json.loads(path.read_text())
            identity = process_identity(int(data['pid']))
            if not identity or identity != data['identity']:
                path.unlink(missing_ok=True)
            else:
                live.append(path)
        except FileNotFoundError:
            continue
        except (ValueError, KeyError, TypeError):
            path.unlink(missing_ok=True)
    return sorted(live, key=lambda path: (int(path.name.split('-')[0]), path.name))


def foreground_waiting():
    return bool(queue_waiters())


def blocking_worker():
    """Report a live kernel lock holder; never trust leftover lock-file contents."""
    try:
        info = (STATE / 'agent.lock').stat()
        device = '%02x:%02x:%s' % (os.major(info.st_dev), os.minor(info.st_dev), info.st_ino)
        pid = None
        for line in Path('/proc/locks').read_text().splitlines():
            fields = line.split()
            if len(fields) > 5 and fields[1] == 'FLOCK' and fields[5] == device:
                pid = int(fields[4])
                break
        if not pid:
            return 'an earlier queued operation'
        owner = STATE / 'agent-lock-owner.json'
        if owner.exists():
            root_owned(owner, True)
            data = json.loads(owner.read_text())
            if data.get('pid') == pid and data.get('identity') == process_identity(pid):
                return str(data['worker'])
        args = Path('/proc/' + str(pid) + '/cmdline').read_bytes().decode(errors='replace').split('\0')
        return next((WORKER_LABELS[Path(arg).name] for arg in args if Path(arg).name in WORKER_LABELS), 'another server operation')
    except (OSError, ValueError, KeyError):
        return 'another server operation'


@contextmanager
def queue_lock(worker, foreground=False, on_wait=None, timeout=300):
    """Keep mutations exclusive, give waiting requests priority over maintenance."""
    trusted_chain(STATE)
    waiter = None
    lock = None
    acquired = False
    token = {'pid': os.getpid(), 'identity': process_identity(os.getpid()), 'worker': worker}
    owner = STATE / 'agent-lock-owner.json'
    start = time.monotonic()
    last_notice = -1
    try:
        if foreground:
            queue_waiters()
            waiter = STATE / 'queue-waiters' / (str(time.monotonic_ns()) + '-' + str(os.getpid()) + '.json')
            unpublished = waiter.with_name('.ticket-' + secrets.token_hex(8))
            create_file(unpublished, json.dumps(token), 0o600)
            os.replace(unpublished, waiter)
        descriptor = os.open(str(STATE / 'agent.lock'), os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        lock = os.fdopen(descriptor, 'w')
        while True:
            waiting = queue_waiters()
            turn = not waiting or (waiter is not None and waiting[0] == waiter)
            if turn:
                try:
                    fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
                    acquired = True
                    break
                except BlockingIOError:
                    pass
            if not foreground:
                yield False
                return
            elapsed = time.monotonic() - start
            if elapsed >= timeout:
                print(worker + ': lock wait reached its bound; the request remains queued.', flush=True)
                yield False
                return
            if int(elapsed) != last_notice:
                last_notice = int(elapsed)
                blocker = blocking_worker()
                if on_wait:
                    try:
                        on_wait('Waiting for ' + blocker + ' to finish. This request remains queued.')
                    except Exception:
                        print(worker + ': queue status update unavailable while waiting.', flush=True)
            time.sleep(0.1)
        temporary = STATE / ('.lock-owner-' + secrets.token_hex(8))
        create_file(temporary, json.dumps(token), 0o600)
        os.replace(temporary, owner)
        if waiter is not None:
            waiter.unlink(missing_ok=True)
            waiter = None
        waited = time.monotonic() - start
        if waited >= 0.2:
            print(worker + ': acquired shared lock after %.2fs.' % waited, flush=True)
        yield True
    finally:
        if acquired:
            try:
                if json.loads(owner.read_text()).get('pid') == os.getpid():
                    owner.unlink(missing_ok=True)
            except (OSError, ValueError):
                pass
        if lock is not None:
            if acquired:
                fcntl.flock(lock.fileno(), fcntl.LOCK_UN)
            lock.close()
        if waiter is not None:
            waiter.unlink(missing_ok=True)


def queue_notice(queue, message):
    targets = {'accounts': [('account_operations', 'message', 'queued'), ('hosting_accounts', 'provisioning_error', 'pending')],
               'domains': [('domain_operations', 'message', 'queued'), ('hosting_domains', 'message', 'queued')],
               'dns': [('dns_operations', 'message', 'queued')], 'sql': [('sql_operations', 'message', 'queued')],
               'mail': [('mail_operations', 'message', 'queued')]}
    for table, column, status in targets[queue]:
        sql('UPDATE ' + table + ' SET ' + column + '=' + sql_text(message) + ',updated_at=UTC_TIMESTAMP() WHERE status=' + sql_text(status))


def queued_requests():
    """Foreground intent used only to defer background maintenance, not authorization."""
    query = "SELECT 1 FROM (SELECT id FROM server_settings_operations WHERE status='queued' UNION ALL SELECT id FROM account_operations WHERE status='queued' UNION ALL SELECT id FROM domain_operations WHERE status='queued' UNION ALL SELECT id FROM dns_operations WHERE status='queued' UNION ALL SELECT id FROM sql_operations WHERE status='queued' UNION ALL SELECT id FROM mail_operations WHERE status='queued' UNION ALL SELECT id FROM hosting_accounts WHERE status='pending' UNION ALL SELECT id FROM hosting_domains WHERE status='queued' AND kind IN ('addon','subdomain','alias')) AS pending LIMIT 1"
    return bool(sql(query))


PROGRESS_STAGES = {'queued', 'dns', 'linux_user', 'php', 'nginx', 'verification', 'ssl', 'complete'}


def publish_progress(account_id, stage):
    if type(account_id) is not int or account_id < 1 or stage not in PROGRESS_STAGES:
        raise Refused('Invalid public provisioning progress.')
    record_setup_stage(sql, sql_text, 'hosting_accounts', account_id, stage=stage)
    sql('UPDATE hosting_accounts SET provisioning_stage='+sql_text(stage)+',updated_at=UTC_TIMESTAMP() WHERE id='+str(account_id)+';')


def save_state(account_id, data):
    temporary = STATE / ('.'+str(account_id)+'-'+secrets.token_hex(8))
    create_file(temporary, json.dumps(data, indent=2)+'\n', 0o600)
    os.replace(str(temporary), str(STATE / (str(account_id)+'.json')))
    public_stage = {
        'starting': 'linux_user',
        'creating Linux user': 'linux_user',
        'configuring PHP pool': 'php',
        'configuring Nginx website': 'nginx',
        'checking website and PHP': 'verification',
        'recovering website and PHP': 'verification',
        'http_ready': 'ssl' if data.get('spec', {}).get('ssl_requested') else 'complete',
        'ssl_pending': 'ssl',
        'active': 'complete',
    }.get(data.get('stage'))
    if public_stage:
        publish_progress(account_id, public_stage)


def account_site_file(account_id, username):
    if type(account_id) is not int or account_id < 1 or not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username):
        raise Refused('Invalid website configuration identity.')
    journal = STATE / f'{account_id}.json'
    try:
        root_owned(journal, True)
    except FileNotFoundError:
        return NGINX_SITES / f'{username}.conf'
    state = json.loads(journal.read_text())
    saved = state.get('spec') or {}
    if saved.get('account_id') != account_id or saved.get('username') != username:
        raise Refused('Website configuration identity differs from its journal.')
    naming = state.get('nginx_site_naming', 'legacy')
    if naming == 'legacy':
        return NGINX_SITES / f'asdesk-account-{username}.conf'
    if naming == 'short':
        return NGINX_SITES / f'{username}.conf'
    raise Refused('Unknown website filename pattern in account journal.')


DOMAIN_VHOST_HOSTNAME = r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9]{0,61}[a-z0-9]'


def hostname_site_file(hostname):
    if not isinstance(hostname, str) or len(hostname) > 250 or not re.fullmatch(DOMAIN_VHOST_HOSTNAME, hostname):
        raise Refused('Invalid hostname for a virtual host filename.')
    return NGINX_SITES / (hostname + '.conf')


def domain_site_file(domain_id):
    if type(domain_id) is not int or domain_id < 1:
        raise Refused('Invalid domain configuration identity.')
    journal = STATE / 'domains' / f'{domain_id}.json'
    legacy = NGINX_SITES / f'asdesk-domain-{domain_id}.conf'
    try:
        trusted_chain(journal.parent)
        root_owned(journal, True)
    except FileNotFoundError:
        return legacy
    data = json.loads(journal.read_text())
    spec = data.get('spec', {})
    if spec.get('id') != domain_id:
        raise Refused('Domain configuration identity differs from its journal.')
    naming = data.get('nginx_site_naming', 'legacy')
    if naming == 'hostname':
        return hostname_site_file(spec.get('name'))
    if naming == 'legacy':
        return legacy
    raise Refused('Unknown domain filename pattern in the provisioning journal.')


@dataclasses.dataclass(frozen=True)
class Spec:
    account_id: int
    username: str
    domain: str
    php: str
    document_root: str
    ssl_requested: bool
    email: str
    php_max_children: int = 3
    request_timeout: int = 120
    open_files: Optional[int] = None
    ssh_enabled: bool = False
    php_ini: Optional[dict] = None

    @property
    def home(self):
        return Path('/home') / self.username

    @property
    def scope(self):
        return Path('/'.join(self.document_root.split('/')[:3 if self.document_root.startswith('/home/') else 4]))

    @property
    def socket(self):
        return '/var/opt/remi/php'+self.php.replace('.', '')+'/run/php-fpm/asdesk-'+self.username+'.sock'

    @property
    def pool_file(self):
        return Path('/etc/opt/remi/php'+self.php.replace('.', '')+'/php-fpm.d/asdesk-account-'+self.username+'.conf')

    @property
    def site_file(self):
        return account_site_file(self.account_id, self.username)


def validate_php_ini(value):
    if value is None:
        return None
    if isinstance(value, str):
        value = json.loads(value)
    bounds = {'memory_limit': (64, 2048), 'post_max_size': (1, 1024), 'upload_max_filesize': (1, 1024)}
    if not isinstance(value, dict) or set(value) != set(bounds):
        raise Refused('Invalid account PHP override fields.')
    for key, (low, high) in bounds.items():
        if type(value[key]) is not int or not low <= value[key] <= high:
            raise Refused('Account PHP override outside allowed bounds: '+key)
    if value['memory_limit'] < value['post_max_size'] or value['post_max_size'] < value['upload_max_filesize']:
        raise Refused('Memory must cover POST size and POST must cover upload size.')
    return value


def verify_php_ini(spec, result):
    if spec.php_ini is not None:
        expected = {key: str(value)+'M' for key, value in spec.php_ini.items()}
        if result.get('php_ini') != expected:
            raise Refused('Waiting for verified account PHP limits after reload.')


def spec_matches(saved, spec):
    # Existing private journals predate account overrides. Only the absent default is compatible.
    if isinstance(saved, dict) and 'php_ini' not in saved:
        saved = dict(saved, php_ini=None)
    return saved == dataclasses.asdict(spec)


def validate_spec(row, configuration):
    username = row.get('username')
    if not isinstance(username, str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username) or username in RESERVED:
        raise Refused('Invalid or reserved Linux username.')
    domain = row.get('primary_domain')
    domain_pattern = r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]'
    if not isinstance(domain, str) or len(domain) > 253 or not re.fullmatch(domain_pattern, domain):
        raise Refused('Invalid domain name.')
    if domain in configuration['protected_domains'] or domain.endswith(('.localhost', '.local', '.internal', '.test', '.invalid')):
        raise Refused('Protected or non-public domain name.')
    version = row.get('php_version')
    if version not in ('8.2', '8.3', '8.4', '8.5'):
        raise Refused('PHP version is not allowed.')
    path = row.get('document_root')
    if path is None or path == '':
        path = '/home/'+username+'/public_html'
    segment = r'[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*'
    pattern = r'(?:/home|/srv/www|/var/www)/'+re.escape(username)+'/'+segment+'(?:/'+segment+')*'
    if not isinstance(path, str) or len(path) > 512 or not re.fullmatch(pattern, path):
        raise Refused('Document root must be inside this account\'s allowed directory, with no dot segments.')
    email = row.get('contact_email')
    if not isinstance(email, str) or len(email) > 254 or not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', email):
        raise Refused('Invalid contact email.')
    ssl = row.get('ssl_requested')
    if type(ssl) not in (int, bool) or ssl not in (0, 1):
        raise Refused('Invalid SSL preference.')
    account_id = row.get('id')
    if type(account_id) is not int or account_id < 1:
        raise Refused('Invalid account ID.')
    limits = []
    for key, default, minimum, maximum in (('php_max_children', 3, 1, 16), ('request_timeout', 120, 10, 600), ('open_files', None, 256, 65536)):
        value = row.get(key)
        if value is None:
            value = default
        if value is not None and (type(value) is not int or not minimum <= value <= maximum):
            raise Refused('Invalid or unsafe account runtime limit: '+key)
        limits.append(value)
    ssh = row.get('ssh_enabled', False)
    if type(ssh) not in (bool, int) or ssh not in (0, 1):
        raise Refused('Invalid SSH preference.')
    return Spec(account_id, username, domain, version, path, bool(ssl), email, *limits, bool(ssh), validate_php_ini(row.get('php_ini')))


def fetch(account_id):
    fields = ('id', 'username', 'primary_domain', 'php_version', 'document_root', 'ssl_requested', 'contact_email', 'status', 'php_max_children', 'request_timeout', 'open_files', 'ssh_enabled', 'php_ini')
    pairs = ','.join("'"+name+"',"+name for name in fields)
    result = sql('SELECT JSON_OBJECT('+pairs+') FROM hosting_accounts WHERE id='+str(account_id)+';')
    if not result:
        raise Refused('Hosting account request not found.')
    return json.loads(result)


def update(account_id, status, ssl_status, error=None, provisioned=False):
    record_setup_stage(sql, sql_text, 'hosting_accounts', account_id, status=status)
    timing = ''
    if status == 'active':
        timing = "setup_finished_at=IF(setup_stage_times IS NOT NULL,COALESCE(setup_finished_at,UTC_TIMESTAMP()),setup_finished_at),setup_stopped_at=NULL,"
    elif status == 'failed':
        timing = "setup_stopped_at=IF(setup_stage_times IS NOT NULL AND setup_finished_at IS NULL,UTC_TIMESTAMP(),setup_stopped_at),"
    elif status in ('pending', 'provisioning'):
        timing = "setup_stopped_at=NULL,"
    query = 'UPDATE hosting_accounts SET '+timing+'status='+sql_text(status)+',ssl_status='+sql_text(ssl_status)
    query += ',provisioning_error='+(sql_text(error) if error else 'NULL')+',updated_at=UTC_TIMESTAMP()'
    if provisioned:
        query += ',provisioned_at=UTC_TIMESTAMP()'
    sql(query+' WHERE id='+str(account_id)+';')


def render_pool(spec):
    roots = ':'.join(dict.fromkeys([str(spec.home), str(spec.scope), '/etc/pki/tls/certs']))
    runtime_directory = spec.home / '.asdesk'
    legacy_runtime_directory = spec.home / '.asdig'
    if legacy_runtime_directory.is_dir() and not legacy_runtime_directory.is_symlink() and not runtime_directory.exists():
        runtime_directory = legacy_runtime_directory
    runtime = '' if spec.open_files is None else 'rlimit_files = '+str(spec.open_files)+'\nrequest_terminate_timeout_track_finished = yes\n'
    custom = validate_php_ini(spec.php_ini)
    memory = str(custom['memory_limit']) if custom else '128'
    overrides = ''.join('php_admin_value['+key+'] = '+str(custom[key])+'M\n' for key in ('post_max_size', 'upload_max_filesize')) if custom else ''
    return f'''[asdig_{spec.username}]
user = {spec.username}
group = {spec.username}
listen = {spec.socket}
listen.owner = nginx
listen.group = nginx
listen.mode = 0660
pm = ondemand
pm.max_children = {spec.php_max_children}
pm.process_idle_timeout = 10s
pm.max_requests = 500
request_terminate_timeout = {spec.request_timeout}s
{runtime}clear_env = yes
security.limit_extensions = .php
catch_workers_output = yes
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = {memory}M
{overrides}php_admin_value[error_log] = {runtime_directory}/php-error.log
php_admin_value[upload_tmp_dir] = {runtime_directory}/tmp
php_admin_value[sys_temp_dir] = {runtime_directory}/tmp
php_admin_value[session.save_path] = {runtime_directory}/sessions
php_admin_value[open_basedir] = {roots}
php_admin_value[cgi.fix_pathinfo] = 0
'''


def ensure_runtime_storage(spec):
    user = pwd.getpwnam(spec.username)
    directory_flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    home = os.open(spec.home, directory_flags)
    try:
        if os.fstat(home).st_uid != user.pw_uid:
            raise Refused('PHP runtime home is not owned by the hosting account.')
        try:
            legacy_info = os.stat('.asdig', dir_fd=home, follow_symlinks=False)
        except FileNotFoundError:
            legacy_info = None
        try:
            os.stat('.asdesk', dir_fd=home, follow_symlinks=False)
            runtime_exists = True
        except FileNotFoundError:
            runtime_exists = False

        if legacy_info is not None and stat.S_ISLNK(legacy_info.st_mode):
            if os.readlink('.asdig', dir_fd=home) != '.asdesk' or not runtime_exists:
                raise Refused('Legacy PHP runtime path is not the expected compatibility link.')
        elif legacy_info is not None:
            if not stat.S_ISDIR(legacy_info.st_mode) or legacy_info.st_uid != user.pw_uid:
                raise Refused('Legacy PHP runtime storage is not an account-owned directory.')
            if runtime_exists:
                raise Refused('Both legacy and current PHP runtime directories exist; administrator review is required.')
            os.rename('.asdig', '.asdesk', src_dir_fd=home, dst_dir_fd=home)
            try:
                os.symlink('.asdesk', '.asdig', dir_fd=home)
            except OSError:
                os.rename('.asdesk', '.asdig', src_dir_fd=home, dst_dir_fd=home)
                raise

        created_runtime = False
        if not runtime_exists:
            try:
                os.mkdir('.asdesk', 0o700, dir_fd=home)
                created_runtime = True
            except FileExistsError:
                pass
        runtime = os.open('.asdesk', directory_flags, dir_fd=home)
        try:
            info = os.fstat(runtime)
            if created_runtime:
                os.fchown(runtime, user.pw_uid, user.pw_gid)
                info = os.fstat(runtime)
            if not stat.S_ISDIR(info.st_mode) or info.st_uid != user.pw_uid:
                raise Refused('PHP runtime storage is not an account-owned directory.')
            os.fchmod(runtime, 0o700)

            for name in ('tmp', 'sessions'):
                created_directory = False
                try:
                    os.mkdir(name, 0o700, dir_fd=runtime)
                    created_directory = True
                except FileExistsError:
                    pass
                directory = os.open(name, directory_flags, dir_fd=runtime)
                try:
                    info = os.fstat(directory)
                    if created_directory:
                        os.fchown(directory, user.pw_uid, user.pw_gid)
                        info = os.fstat(directory)
                    if not stat.S_ISDIR(info.st_mode) or info.st_uid != user.pw_uid:
                        raise Refused('PHP runtime subdirectory is not an account-owned directory: '+name)
                    os.fchmod(directory, 0o700)
                finally:
                    os.close(directory)
        finally:
            os.close(runtime)
    finally:
        os.close(home)

def redirect_file(kind, identifier, domain):
    if kind not in ('account', 'domain') or type(identifier) is not int or identifier < 1:
        raise Refused('Invalid redirect identity.')
    fingerprint = hashlib.sha256(domain.encode('ascii')).hexdigest()
    return Path('/etc/nginx/conf.d') / f'asdesk-{kind}-{identifier}-{fingerprint}.redirects'


def redirect_include(kind, identifier, domain, enabled=None):
    path = redirect_file(kind, identifier, domain)
    if enabled is None:
        try:
            root_owned(path)
        except FileNotFoundError:
            return ''
        if not path.is_file():
            raise Refused('Invalid redirect configuration file.')
    elif not enabled:
        return ''
    return f'    include {path};\n'


MODSEC_SHARED = Path('/etc/nginx/modsecurity.conf')
MODSEC_ENGINE = re.compile(r'(?m)^([ \t]*SecRuleEngine[ \t]+)(On|Off|DetectionOnly)([ \t]*(?:#.*)?)$', re.I)


def modsecurity_site_rules(spec):
    return Path('/etc/nginx/modsec') / f'asdesk-account-{spec.account_id}.conf'


def site_log_paths(kind, identifier, domain):
    if kind not in ('account', 'domain') or type(identifier) is not int or identifier < 1:
        raise Refused('Invalid website log identity.')
    fingerprint = hashlib.sha256(domain.encode('ascii')).hexdigest()
    prefix = Path('/var/log/nginx/asdesk-sites') / f'{kind}-{identifier}-{fingerprint}'
    return {name: prefix.with_suffix(f'.{name}.log') for name in ('access', 'error')}


def site_log_directives(kind, identifier, domain):
    paths = site_log_paths(kind, identifier, domain)
    return f"    access_log {paths['access']};\n    error_log {paths['error']} warn;\n"


def add_site_logs(text, kind, identifier, domain):
    marker = f'    server_name {domain};\n'
    if not 1 <= text.count(marker) <= 2:
        raise Refused('Unexpected managed virtual host layout.')
    return text.replace(marker, marker + site_log_directives(kind, identifier, domain))


def manual_website_certificate(site, hostname):
    """Keep a validated manual TLS pair through managed website edits."""
    try:
        trusted_chain(site)
        text = site.read_text()
    except FileNotFoundError:
        return None
    names = {name for group in re.findall(r'^\s*server_name\s+([^;]+);', text, re.M) for name in group.split()}
    certs = set(re.findall(r'^\s*ssl_certificate\s+([^;\s]+)\s*;', text, re.M))
    keys = set(re.findall(r'^\s*ssl_certificate_key\s+([^;\s]+)\s*;', text, re.M))
    if names != {hostname} or len(certs) != 1 or len(keys) != 1:
        return None
    cert = Path(certs.pop())
    key = Path(keys.pop())
    if (cert.parent.parent != Path('/etc/pki/tls') or cert.parent != key.parent
            or not re.fullmatch(r'asdesk-manual-[1-9][0-9]*', cert.parent.name)
            or cert.name != 'fullchain.pem' or key.name != 'privkey.pem'):
        return None
    for path in (cert, key):
        trusted_chain(path)
        root_owned(path, path == key)
    return cert, key


def dedicated_ipv4(account_id):
    if type(account_id) is not int or account_id < 1:
        raise Refused('Invalid dedicated IP account ID.')
    path = STATE / f'dedicated-ip-{account_id}.json'
    if not path.exists() and not path.is_symlink():
        return None
    trusted_chain(path)
    root_owned(path, True)
    value = json.loads(path.read_text())
    return str(ipaddress.IPv4Address(value)) if value is not None else None


def dedicated_default_sites(address):
    return (f'\n# BEGIN ASDesk dedicated IPv4 defaults\n'
            f'server {{\n    listen {address}:80 default_server;\n    return 421;\n}}\n'
            f'server {{\n    listen {address}:443 ssl default_server;\n    ssl_reject_handshake on;\n    return 421;\n}}\n'
            '# END ASDesk dedicated IPv4 defaults\n')


def dedicated_listeners(configuration, previous=None, target=None):
    if previous:
        previous = str(ipaddress.IPv4Address(previous))
        configuration = configuration.removesuffix(dedicated_default_sites(previous))
        configuration = re.sub(
            rf'(?m)^    listen {re.escape(previous)}:(?:80|443 ssl); # ASDesk dedicated IPv4\n',
            '', configuration,
        )
    if not target:
        return configuration
    target = str(ipaddress.IPv4Address(target))
    updated, count = re.subn(
        r'(?m)^(    listen (80|443 ssl);)$',
        lambda listener: listener[1] + f'\n    listen {target}:{listener[2]}; # ASDesk dedicated IPv4',
        configuration,
    )
    if count not in (1, 2):
        raise Refused('Website listeners require administrator review.')
    return updated + dedicated_default_sites(target)


def render_nginx(spec, tls=False, redirects=None, waf=None, logs=None):
    include = redirect_include('account', spec.account_id, spec.domain, redirects)
    acme = f'''    location ^~ /.well-known/acme-challenge/ {{
        root {ACME};
        default_type text/plain;
        try_files $uri =404;
    }}
'''
    if waf is None:
        rules = modsecurity_site_rules(spec)
        waf = ''
        if tls:
            journal_path = STATE / f'{spec.account_id}.json'
            shared = False
            if journal_path.exists():
                root_owned(journal_path, True)
                shared = json.loads(journal_path.read_text()).get('modsecurity_shared', False)
            if shared:
                rules = MODSEC_SHARED
            if shared or rules.exists() or rules.is_symlink():
                trusted_chain(rules)
                if not rules.is_file():
                    raise Refused('Invalid managed ModSecurity rules file.')
                waf = f'    modsecurity on;\n    modsecurity_rules_file {rules};\n'
    head = ''
    if tls:
        head = f'''server {{
    listen 80;
    server_name {spec.domain};
{acme}    location / {{ return 301 https://{spec.domain}$request_uri; }}
}}
'''
        lineage = Path('/etc/letsencrypt/live') / ('asdig-' + spec.username)
        cert, key = manual_website_certificate(spec.site_file, spec.domain) or (lineage / 'fullchain.pem', lineage / 'privkey.pem')
        listener = f'''    listen 443 ssl;
    ssl_certificate {cert};
    ssl_certificate_key {key};
    ssl_protocols TLSv1.2 TLSv1.3;
'''
    else:
        listener = '    listen 80;\n'
    text = head+f'''server {{
{listener}    server_name {spec.domain};
{waf}{include}    root {spec.document_root};
    index index.php index.html;
    disable_symlinks if_not_owner;
    add_header X-Content-Type-Options nosniff always;
{acme}    location / {{ try_files $uri $uri/ /index.php?$query_string; }}
    location ~ \\.php$ {{
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_hide_header X-Powered-By;
        fastcgi_pass unix:{spec.socket};
    }}
    location ~ /\\. {{ deny all; }}
}}
'''

    if logs is None:
        logs = site_logs_enabled(getattr(spec, 'site_file', None), 'account', spec.account_id, spec.domain)
    if logs:
        text = add_site_logs(text, 'account', spec.account_id, spec.domain)
    return dedicated_listeners(text, target=dedicated_ipv4(spec.account_id))


def site_logs_enabled(path, kind, identifier, domain):
    if path is None or not path.is_file():
        return False
    root_owned(path)
    return site_log_directives(kind, identifier, domain) in path.read_text()


def preflight(spec, configuration, *, reuse_linux_uid=None):
    for lookup in (() if reuse_linux_uid is not None else (pwd.getpwnam, grp.getgrnam)):
        try:
            lookup(spec.username)
        except KeyError:
            pass
        else:
            raise Refused('Linux user or group already exists; existing accounts are never adopted automatically.')
    for path in set([spec.home, spec.scope, spec.pool_file, spec.site_file, NGINX_SITES / f'asdesk-account-{spec.username}.conf', Path(spec.socket), Path('/etc/letsencrypt/live/asdig-'+spec.username)]):
        if path.exists() or path.is_symlink():
            raise Refused('Existing path will not be overwritten: '+str(path))
        trusted_chain(path.parent)
    root_owned(ACME)
    trusted_chain(ACME / '.well-known' / 'acme-challenge')
    if reuse_linux_uid is None and (STATE / (str(spec.account_id)+'.json')).exists():
        raise Refused('A previous provisioning journal exists. Inspect it before retrying.')
    if len(list(STATE.glob('*.json'))) - int(reuse_linux_uid is not None) >= configuration['max_accounts']:
        raise Refused('Managed-account limit reached.')
    dump = run(['/usr/sbin/nginx', '-T'])
    for tokens in re.findall(r'\bserver_name\s+([^;]+);', dump):
        for name in tokens.split():
            if name == spec.domain or (name.startswith('*.') and spec.domain.endswith(name[1:])) or (name.startswith('.') and (spec.domain == name[1:] or spec.domain.endswith(name))):
                raise Refused('Domain already appears in an Nginx server configuration.')
    for command in ('/usr/sbin/useradd', '/usr/bin/setfacl', '/usr/sbin/nginx', '/usr/bin/curl', '/usr/bin/systemctl', '/usr/sbin/restorecon', '/opt/remi/php'+spec.php.replace('.', '')+'/root/usr/sbin/php-fpm'):
        if not Path(command).is_file():
            raise Refused('Required executable missing: '+command)
    return {'account_id': spec.account_id, 'username': spec.username, 'domain': spec.domain, 'home': str(spec.home), 'website_path': spec.document_root, 'php': spec.php, 'php_limits': {'workers': spec.php_max_children, 'request_timeout': spec.request_timeout, 'open_files': spec.open_files}, 'ssl_requested': spec.ssl_requested, 'ssh_enabled': spec.ssh_enabled, 'changes': ['Linux user and private home', 'isolated PHP-FPM pool', 'Nginx website', 'SSL attempt if requested'], 'not_created': ['client panel login', 'database', 'mailbox', 'DNS record']}


def make_root_directory(path, mode=0o755):
    if path.exists() or path.is_symlink():
        root_owned(path)
        return
    make_root_directory(path.parent)
    path.mkdir(mode=mode)


def reload_configs(spec):
    run(['/opt/remi/php'+spec.php.replace('.', '')+'/root/usr/sbin/php-fpm', '-t'])
    run(['/usr/sbin/nginx', '-t'])
    service = 'php'+spec.php.replace('.', '')+'-php-fpm'
    run(['/usr/bin/systemctl', 'enable', '--now', service])
    run(['/usr/bin/systemctl', 'reload', service])
    run(['/usr/bin/systemctl', 'reload', 'nginx'])


def configure_labels(spec):
    mode = run(['/usr/sbin/getenforce']).strip()
    if mode != 'Disabled':
        for scope in set([spec.home, spec.scope]):
            run(['/usr/sbin/semanage', 'fcontext', '-a', '-t', 'httpd_sys_rw_content_t', re.escape(str(scope))+'(/.*)?'])
            run(['/usr/sbin/restorecon', '-R', str(scope)])
    run(['/usr/sbin/restorecon', str(spec.pool_file), str(spec.site_file)])


def verify_php(spec, probe):
    output = run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '3', '--resolve', spec.domain+':80:127.0.0.1', 'http://'+spec.domain+'/'+probe], 5)
    result = json.loads(output)
    if not isinstance(result, dict) or result.get('marker') != probe:
        raise Refused('The new virtual host is not serving the expected health probe yet.')
    if result.get('php') != spec.php or type(result.get('pid')) is not int:
        raise HealthIdentityError('PHP version health check failed.')
    verify_php_ini(spec, result)
    status = Path('/proc/'+str(result['pid'])+'/status').read_text()
    uid = pwd.getpwnam(spec.username).pw_uid
    match = re.search(r'^Uid:\s+(\d+)\s+(\d+)', status, re.M)
    if not match or int(match.group(1)) != uid or int(match.group(2)) != uid:
        raise HealthIdentityError('PHP did not run under the expected Linux user.')
    verify_open_files(result['pid'], spec.open_files)


def verify_open_files(pid, expected):
    if expected is None:
        return
    limits = Path('/proc/'+str(pid)+'/limits').read_text()
    match = re.search(r'^Max open files\s+(\S+)\s+(\S+)', limits, re.M)
    if not match or match.group(1) != str(expected) or match.group(2) != str(expected):
        raise HealthIdentityError('PHP open-file limit was not applied.')


def website_starter_page(domain):
    logo_path = Path(__file__).resolve().with_name('asdesk-logo-color.svg')
    logo = '<span class="brand-name">ASDesk Control Panel</span>'
    if logo_path.exists():
        trusted_chain(logo_path)
        if logo_path.is_file():
            encoded = base64.b64encode(logo_path.read_bytes()).decode('ascii')
            logo = f'<img class="brand-logo" src="data:image/svg+xml;base64,{encoded}" width="443" height="156" alt="ASDesk Control Panel">'
    return """<!doctype html>
<html lang="en" data-language="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>ASDesk Control Panel Landing Page</title>
<style>
  :root { --navy: #1b365d; --ink: #1a2940; --muted: #46566d; --green: #087459; --mint: #2bb98a; --surface: #f2f6fb; --border: #cad7e6; }
  * { box-sizing: border-box; }
  [hidden], html[data-language="en"] [lang="id"], html[data-language="id"] [lang="en"] { display: none; }
  body { margin: 0; background: var(--surface); color: var(--ink); font: 1rem/1.6 system-ui, sans-serif; }
  .shell { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; width: min(960px, calc(100% - 2rem)); margin: 0 auto; }
  header { display: flex; flex-wrap: nowrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .85rem 0; }
  .brand-logo { --logo-width: 12rem; display: block; width: var(--logo-width); min-width: 0; height: auto; margin-inline-start: calc(-24 * var(--logo-width) / 443); }
  .brand-name { color: var(--navy); font-size: 1.15rem; font-weight: 750; }
  .language:not([hidden]) { display: flex; flex: none; gap: .25rem; }
  .language button { padding: .3rem .65rem; border: 1px solid var(--border); border-radius: .4rem; background: #fff; color: var(--navy); font: inherit; font-size: .875rem; cursor: pointer; }
  .language [aria-pressed="true"] { background: var(--navy); border-color: var(--navy); color: #fff; }
  @media (max-width: 760px) {
    .brand-logo { --logo-width: min(10rem, 48vw); }
  }
  main { flex: 1; }
  .hero { padding: clamp(1.75rem, 6vw, 4rem); border-radius: 1.125rem; color: var(--navy); text-align: center; background: radial-gradient(ellipse at top right, #c6eddf, #e7f5ee 82%); }
  .status { display: inline-flex; align-items: center; gap: .5rem; padding: .3rem .75rem; border-radius: 1rem; color: var(--green); background: #0874590d; font-size: .875rem; font-weight: 650; }
  .status::before { content: ""; width: .5rem; height: .5rem; border-radius: 50%; background: var(--green); }
  h1 { margin: .7rem 0 .45rem; font-size: clamp(2rem, 6vw, 3.75rem); line-height: 1.08; letter-spacing: -.035em; overflow-wrap: anywhere; }
  .hero p { margin: 0; color: var(--muted); font-size: clamp(1rem, 2vw, 1.15rem); }
  .owner { padding: clamp(1.75rem, 5vw, 3rem) 0 2rem; }
  h2 { margin: 0 0 .2rem; color: var(--navy); font-size: 1.5rem; }
  .owner p { margin: 0; color: var(--muted); }
  .owner > :is(h2, p) { text-align: center; }
  .steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); gap: 1rem; margin: 1.25rem 0 0; padding: 0; list-style: none; counter-reset: step; }
  .steps li { padding: 1.25rem; border: 1px solid var(--border); border-top: 3px solid var(--mint); border-radius: .75rem; background: #fff; counter-increment: step; }
  .steps li::before { content: counter(step); display: grid; place-items: center; width: 1.65rem; height: 1.65rem; margin-bottom: .65rem; color: var(--navy); background: var(--surface); border-radius: .4rem; font-size: .875rem; font-weight: 750; }
  h3 { margin: 0 0 .35rem; color: var(--navy); font-size: 1.05rem; }
  .steps p { font-size: .95rem; }
  code { padding: .1rem .25rem; border-radius: .25rem; background: var(--surface); overflow-wrap: anywhere; }
  a { color: var(--navy); font-weight: 650; text-decoration: none; }
  a:hover { color: var(--green); }
  :is(a, button):focus-visible { outline: 2px solid var(--green); outline-offset: 3px; }
  .portal-action { display: flex; align-items: center; justify-content: center; gap: clamp(.5rem, 3vw, 1.5rem); margin-top: 2.5rem; }
  .portal-action::before, .portal-action::after { content: ""; flex: 1 1 0; max-width: 10rem; height: 6px; border-radius: 999px; background: var(--mint); }
  .portal-link { display: inline-block; padding: .65rem 1rem; border-radius: .5rem; background: var(--navy); color: #fff; text-align: center; }
  .portal-link:hover { background: var(--green); color: #fff; }
  footer { padding: 1rem 0 1.5rem; border-top: 1px solid var(--border); color: var(--muted); font-size: .875rem; text-align: center; }
  footer p { margin: 0; }
</style>
</head>
<body>
<div class="shell">
  <header>
    @LOGO@
    <div class="language" role="group" aria-label="Language / Bahasa" hidden>
      <button type="button" data-language="en" aria-label="English" aria-pressed="true">EN</button>
      <button type="button" data-language="id" aria-label="Bahasa Indonesia" aria-pressed="false">ID</button>
    </div>
  </header>
  <main>
    <section class="hero" aria-labelledby="site-title">
      <span class="status"><span lang="en">Hosting ready</span><span lang="id">Hosting siap</span></span>
      <h1 id="site-title">@DOMAIN@</h1>
      <p><span lang="en">This website is coming soon.</span><span lang="id">Website ini akan segera hadir.</span></p>
    </section>
    <section class="owner" aria-labelledby="owner-title">
      <h2 id="owner-title"><span lang="en">Own this domain?</span><span lang="id">Pemilik domain ini?</span></h2>
      <p><span lang="en">Publish your website in three steps.</span><span lang="id">Terbitkan website Anda dalam tiga langkah.</span></p>
      <ol class="steps" role="list">
        <li>
          <h3><span lang="en">Upload your files</span><span lang="id">Unggah file Anda</span></h3>
          <p><span lang="en">Open <strong>File Manager</strong> in the Client Portal and upload your files to this domain’s document root.</span><span lang="id">Buka <strong>File Manager</strong> di Client Portal, lalu unggah file Anda ke direktori utama domain ini.</span></p>
        </li>
        <li>
          <h3><span lang="en">Publish your homepage</span><span lang="id">Terbitkan beranda</span></h3>
          <p><span lang="en">Replace <code>index.html</code> with your homepage. If you use <code>index.php</code>, remove the starter file.</span><span lang="id">Ganti <code>index.html</code> dengan beranda Anda. Jika memakai <code>index.php</code>, hapus file awal ini.</span></p>
        </li>
        <li>
          <h3><span lang="en">Check your site</span><span lang="id">Periksa website Anda</span></h3>
          <p><span lang="en">Reload this page to confirm your website is live.</span><span lang="id">Muat ulang halaman ini untuk memastikan website Anda sudah tayang.</span></p>
        </li>
      </ol>
      <div class="portal-action">
        <a class="portal-link" href="https://manage.@DOMAIN@/"><span lang="en">Open Client Portal</span><span lang="id">Buka Client Portal</span></a>
      </div>
    </section>
  </main>
  <footer>
    <p><span lang="en">Powered by</span><span lang="id">Didukung oleh</span> <a href="https://asdesk.web.id/">ASDesk Control Panel</a></p>
    <p><span lang="en">A product of</span><span lang="id">Produk dari</span> <a href="https://asdig.id/">ASDIG</a></p>
  </footer>
</div>
<script>
  const languageMenu = document.querySelector('.language');
  const languageButtons = languageMenu.querySelectorAll('button');
  function setLanguage(language) {
    document.documentElement.lang = language;
    document.documentElement.dataset.language = language;
    for (const button of languageButtons) {
      button.setAttribute('aria-pressed', String(button.dataset.language === language));
    }
  }
  for (const button of languageButtons) {
    button.addEventListener('click', () => setLanguage(button.dataset.language));
  }
  setLanguage(/^id(?:-|$)/i.test(navigator.language) ? 'id' : 'en');
  languageMenu.hidden = false;
</script>
</body>
</html>
""".replace('@DOMAIN@', html.escape(domain)).replace('@LOGO@', logo)


def health_source(probe):
    return '<?php header("Content-Type: application/json"); echo json_encode(["php"=>PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION,"pid"=>getmypid(),"php_ini"=>["memory_limit"=>ini_get("memory_limit"),"post_max_size"=>ini_get("post_max_size"),"upload_max_filesize"=>ini_get("upload_max_filesize")],"marker"=>'+json.dumps(probe)+']);\n'


def wait_for_php(spec, probe, seconds=20):
    print('Waiting for the website and account-specific PHP pool to become ready...', flush=True)
    deadline = time.monotonic()+seconds
    last_error = 'No response received.'
    while True:
        try:
            verify_php(spec, probe)
            return
        except HealthIdentityError:
            raise
        except (Refused, OSError, ValueError, subprocess.SubprocessError) as error:
            last_error = str(error)
        if time.monotonic() >= deadline:
            raise Refused('PHP readiness timed out after '+str(seconds)+' seconds. Last check: '+last_error)
        time.sleep(0.3)


def wait_for_https(spec, seconds=20):
    print('Waiting for the HTTPS virtual host to become ready...', flush=True)
    deadline = time.monotonic()+seconds
    while True:
        try:
            run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '3', '--resolve', spec.domain+':443:127.0.0.1', 'https://'+spec.domain+'/'], 5)
            return
        except (Refused, OSError, subprocess.SubprocessError) as error:
            if time.monotonic() >= deadline:
                raise Refused('HTTPS readiness timed out: '+str(error))
        time.sleep(0.3)


def issue_ssl(spec, configuration):
    addresses = {entry[4][0] for entry in socket.getaddrinfo(spec.domain, 80, type=socket.SOCK_STREAM)}
    allowed = {configuration['server_ip'], dedicated_ipv4(spec.account_id)} - {None}
    if not addresses or not addresses.issubset(allowed):
        raise Refused('Domain A/AAAA records must point only to this server before SSL issuance.')
    run(['/usr/bin/certbot', 'certonly', '--webroot', '-w', str(ACME), '--cert-name', 'asdig-'+spec.username, '-d', spec.domain, '--email', spec.email, '--agree-tos', '--non-interactive', '--keep-until-expiring'], 600)
    old = spec.site_file.read_text()
    temporary = spec.site_file.with_suffix('.new')
    create_file(temporary, render_nginx(spec, True))
    os.replace(str(temporary), str(spec.site_file))
    try:
        run(['/usr/sbin/nginx', '-t'])
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        wait_for_https(spec)
    except Exception:
        rollback = spec.site_file.with_suffix('.rollback')
        create_file(rollback, old)
        os.replace(str(rollback), str(spec.site_file))
        run(['/usr/sbin/nginx', '-t'])
        run(['/usr/bin/systemctl', 'reload', 'nginx'])
        raise


def ssh_policy(account_username=None):
    import importlib.util
    path = Path('/usr/local/libexec/asdesk-agent/ssh_policy.py')
    trusted_chain(path)
    module_spec = importlib.util.spec_from_file_location('asdig_ssh_policy', str(path))
    module = importlib.util.module_from_spec(module_spec)
    module_spec.loader.exec_module(module)
    if account_username is not None:
        module.username(account_username)
    return module.Policy(sys.modules[__name__])


def credentials_module():
    import importlib.util
    path = Path('/usr/local/libexec/asdesk-agent/credentials.py')
    trusted_chain(path)
    loader = importlib.util.spec_from_file_location('asdig_credentials', str(path))
    module = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(module)
    return module


def provision_disk_quota(spec, user):
    import importlib.util
    path = Path('/usr/local/libexec/asdesk-agent/disk_quota.py')
    trusted_chain(path)
    loader = importlib.util.spec_from_file_location('asdig_disk_quota', str(path))
    module = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(module)
    module.provision(sys.modules[__name__], spec, user)


def early_recovery_plan(spec, row, journal, configuration, uid):
    if (row['status'] != 'failed' or journal.get('stage') != 'failed'
            or journal.get('failed_stage') != 'creating Linux user'
            or journal.get('last_error') != 'Unsafe SSH account name.'
            or not spec_matches(journal.get('spec'), spec)):
        raise Refused('Early recovery requires the unchanged request and its SSH-name failure journal.')
    user = pwd.getpwnam(spec.username)
    group = grp.getgrnam(spec.username)
    shell = '/bin/bash' if spec.ssh_enabled else '/sbin/nologin'
    if (uid < 1000 or user.pw_uid != uid or user.pw_gid != uid or group.gr_gid != uid
            or group.gr_mem or os.getgrouplist(spec.username, uid) != [uid]
            or user.pw_dir != str(spec.home) or user.pw_shell != shell):
        raise Refused('Existing Linux identity does not match the verified provisioning user.')
    password_status = run(['/usr/bin/passwd', '-S', spec.username]).split()
    if password_status[:2] not in ([spec.username, 'LK'], [spec.username, 'L']):
        raise Refused('Existing Linux password must still be locked.')
    for path in (spec.pool_file, spec.site_file):
        failed = Path(str(path)+'.failed')
        if failed.exists() or failed.is_symlink():
            raise Refused('Preserved configuration requires review: '+str(failed))
    ssh_policy(spec.username).preflight()
    plan = preflight(spec, configuration, reuse_linux_uid=uid)
    plan['changes'][0] = 'Reuse locked Linux user '+str(uid)+' and create its private home'
    return plan


def provision(spec, configuration, *, reuse_linux_uid=None):
    journal = {'spec': dataclasses.asdict(spec), 'stage': 'starting', 'nginx_site_naming': 'short'}
    if spec.ssl_requested and MODSEC_SHARED.is_file():
        trusted_chain(MODSEC_SHARED)
        journal['modsecurity_shared'] = len(MODSEC_ENGINE.findall(MODSEC_SHARED.read_text())) == 1
    save_state(spec.account_id, journal)
    update(spec.account_id, 'provisioning', 'pending' if spec.ssl_requested else 'not_requested')
    descriptor = None
    probe = 'asdig-health-'+secrets.token_hex(16)+'.php'
    try:
        journal['stage'] = 'creating Linux user'; save_state(spec.account_id, journal)
        ssh = ssh_policy(spec.username)
        ssh.preflight()
        if reuse_linux_uid is None:
            run(['/usr/sbin/useradd', '--no-create-home', '--user-group', '--home-dir', str(spec.home), '--shell', '/bin/bash' if spec.ssh_enabled else '/sbin/nologin', spec.username])
        ssh.apply(spec.username, spec.ssh_enabled)
        user = pwd.getpwnam(spec.username)
        if user.pw_uid < 1000 or user.pw_gid < 1000:
            raise Refused('New account must have an unprivileged UID and GID of at least 1000.')
        make_root_directory(spec.home, 0o700)
        if spec.scope != spec.home:
            make_root_directory(spec.scope, 0o700)
        make_root_directory(Path(spec.document_root), 0o750)
        descriptor = os.open(spec.document_root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        index = website_starter_page(spec.domain)
        create_file(Path(spec.document_root) / 'index.html', index)
        create_file(Path(spec.document_root) / probe, health_source(probe))
        # All account scopes are newly created, private and have no running user processes yet.
        for scope in set([spec.home, spec.scope]):
            for root, directories, names in os.walk(str(scope), followlinks=False):
                os.chown(root, user.pw_uid, user.pw_gid)
                for name in names:
                    os.chown(os.path.join(root, name), user.pw_uid, user.pw_gid, follow_symlinks=False)
        ensure_runtime_storage(spec)
        for path in [spec.home] + list(Path(spec.document_root).parents):
            if path == spec.home or path == spec.scope or str(path).startswith(str(spec.scope)+'/'):
                run(['/usr/bin/setfacl', '-m', 'u:nginx:--x', str(path)])
        run(['/usr/bin/setfacl', '-R', '-m', 'u:nginx:r-X', spec.document_root])
        run(['/usr/bin/setfacl', '-m', 'd:u:nginx:r-x', spec.document_root])
        journal['stage'] = 'configuring PHP pool'; save_state(spec.account_id, journal)
        create_file(spec.pool_file, render_pool(spec))
        journal['stage'] = 'configuring Nginx website'; save_state(spec.account_id, journal)
        create_file(spec.site_file, render_nginx(spec))
        configure_labels(spec)
        journal['stage'] = 'checking website and PHP'; save_state(spec.account_id, journal)
        reload_configs(spec)
        wait_for_php(spec, probe)
        journal['stage'] = 'verifying disk quota'; save_state(spec.account_id, journal)
        provision_disk_quota(spec, user)
        credentials_module().initial_password(sys.modules[__name__], spec)
        os.unlink(probe, dir_fd=descriptor)
        os.close(descriptor); descriptor = None
        journal['stage'] = 'http_ready'; save_state(spec.account_id, journal)
    except Exception as error:
        if descriptor is not None:
            try:
                os.unlink(probe, dir_fd=descriptor)
            except FileNotFoundError:
                pass
            os.close(descriptor)
        # Do not delete users or home directories on failure. Root must inspect the journal.
        for path in (spec.site_file, spec.pool_file):
            if path.exists():
                os.replace(str(path), str(path)+'.failed')
        try:
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            service = 'php'+spec.php.replace('.', '')+'-php-fpm'
            run(['/usr/bin/systemctl', 'reload', service])
        except Exception:
            pass
        update(spec.account_id, 'failed', 'pending' if spec.ssl_requested else 'not_requested', 'Provisioning failed at '+journal['stage']+'. Ask the server administrator to inspect the root-only journal.')
        journal['failed_stage'] = journal['stage']
        journal['last_error'] = str(error)
        journal['stage'] = 'failed'; save_state(spec.account_id, journal)
        raise
    finish(spec, configuration, journal)


def recovery_plan(spec, row, journal):
    if row['status'] != 'failed' or journal.get('stage') != 'failed' or not spec_matches(journal.get('spec'), spec):
        raise Refused('Recovery requires an unchanged failed request and its matching root-owned journal.')
    user = pwd.getpwnam(spec.username)
    group = grp.getgrnam(spec.username)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_gid != group.gr_gid or user.pw_dir != str(spec.home) or user.pw_shell != ('/bin/bash' if spec.ssh_enabled else '/sbin/nologin'):
        raise Refused('Existing Linux account does not match the expected unprivileged account.')
    for path in set([spec.home, spec.scope, Path(spec.document_root)]):
        if path.resolve(strict=True) != path or not path.is_dir() or path.stat().st_uid != user.pw_uid:
            raise Refused('Recovery refuses symlinked or unexpectedly owned account directories: '+str(path))
    for active, expected in [(spec.pool_file, render_pool(spec)), (spec.site_file, render_nginx(spec))]:
        if active.exists() or active.is_symlink():
            raise Refused('Active configuration already exists; refusing to overwrite: '+str(active))
        failed = Path(str(active)+'.failed')
        root_owned(failed)
        legacy_expected = expected.replace(str(spec.home)+'/.asdesk/', str(spec.home)+'/.asdig/')
        if failed.read_text() not in (expected, legacy_expected):
            raise Refused('Preserved configuration differs from the validated template: '+str(failed))
    return {'action': 'recover', 'account_id': spec.account_id, 'username': spec.username, 'domain': spec.domain, 'website_path': spec.document_root, 'changes': ['restore validated PHP-FPM and Nginx configurations', 'wait for readiness and verify PHP identity', 'attempt requested SSL'], 'preserved': ['Linux user', 'home and website files', 'existing account settings']}


def recover(spec, configuration, journal):
    user = pwd.getpwnam(spec.username)
    descriptor = os.open(spec.document_root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    if os.fstat(descriptor).st_uid != user.pw_uid:
        os.close(descriptor)
        raise Refused('Document directory ownership changed during recovery.')
    probe = 'asdig-health-'+secrets.token_hex(16)+'.php'
    probe_created = False
    try:
        file_descriptor = os.open(probe, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640, dir_fd=descriptor)
        probe_created = True
        with os.fdopen(file_descriptor, 'w') as stream:
            stream.write(health_source(probe))
            stream.flush()
            os.fchown(stream.fileno(), user.pw_uid, user.pw_gid)
            os.fchmod(stream.fileno(), 0o640)
            # Address the already-open file, rather than following a user-controlled path again.
            run(['/usr/bin/setfacl', '-m', 'u:nginx:r--', '/proc/'+str(os.getpid())+'/fd/'+str(stream.fileno())])
        update(spec.account_id, 'provisioning', 'pending' if spec.ssl_requested else 'not_requested')
        journal['stage'] = 'recovering website and PHP'; save_state(spec.account_id, journal)
        ensure_runtime_storage(spec)
        create_file(spec.pool_file, render_pool(spec))
        create_file(spec.site_file, render_nginx(spec))
        reload_configs(spec)
        wait_for_php(spec, probe)
        journal['stage'] = 'verifying disk quota'; save_state(spec.account_id, journal)
        provision_disk_quota(spec, user)
        credentials_module().initial_password(sys.modules[__name__], spec)
        journal['stage'] = 'http_ready'
        journal.pop('last_error', None)
        journal.pop('failed_stage', None)
        save_state(spec.account_id, journal)
    except Exception as error:
        for path in (spec.site_file, spec.pool_file):
            if path.exists():
                os.replace(str(path), str(path)+'.failed')
        try:
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            run(['/usr/bin/systemctl', 'reload', 'php'+spec.php.replace('.', '')+'-php-fpm'])
        except Exception:
            pass
        journal['failed_stage'] = journal['stage']
        journal['last_error'] = str(error)
        journal['stage'] = 'failed'; save_state(spec.account_id, journal)
        update(spec.account_id, 'failed', 'pending' if spec.ssl_requested else 'not_requested', 'Recovery failed during website checks. The original error is preserved in the root-only journal.')
        raise
    finally:
        if probe_created:
            try:
                os.unlink(probe, dir_fd=descriptor)
            except FileNotFoundError:
                pass
        os.close(descriptor)
    finish(spec, configuration, journal)


def finish(spec, configuration, journal):
    if spec.ssl_requested:
        print('Website and PHP identity checks passed. Attempting SSL for '+spec.domain+'...', flush=True)
        try:
            issue_ssl(spec, configuration)
        except Exception as error:
            journal['stage'] = 'ssl_pending'; journal['ssl_error'] = str(error)
            save_state(spec.account_id, journal)
            message = 'Website and PHP are ready over HTTP. SSL is pending; check public DNS, port 80 and certificate issuance, then retry SSL.'
            if str(error) == 'Domain A/AAAA records must point only to this server before SSL issuance.':
                message = 'Website and PHP are ready over HTTP. Public DNS for '+spec.domain+' does not point only to this server, so SSL was not issued. Correct its A/AAAA records; SSL will retry automatically.'
            elif isinstance(error, socket.gaierror):
                message = 'Website and PHP are ready over HTTP. Public DNS for '+spec.domain+' is not resolving yet, so SSL was not issued. Correct its DNS records; SSL will retry automatically.'
            update(spec.account_id, 'ssl_pending', 'pending', message, True)
            print('Website and isolated PHP are ready. SSL is pending. Retry with: asdesk-agent ssl --account '+str(spec.account_id)+' --apply')
            return
    journal['stage'] = 'active'; save_state(spec.account_id, journal)
    update(spec.account_id, 'active', 'issued' if spec.ssl_requested else 'not_requested', provisioned=True)
    print('Account active: '+spec.username+' ('+spec.domain+')')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['provision', 'ssl', 'recover'])
    parser.add_argument('--account', type=int, required=True)
    parser.add_argument('--apply', action='store_true', help='Make changes; without this flag only show a plan')
    parser.add_argument('--reuse-linux-uid', type=int, help='Recover a verified, locked Linux user after an early SSH-name failure')
    args = parser.parse_args()
    if args.reuse_linux_uid is not None and args.action != 'recover':
        parser.error('--reuse-linux-uid requires recover')
    if os.geteuid() != 0:
        raise Refused('Only root may invoke the agent; no sudo access is granted to the web application.')
    if args.account < 1:
        raise Refused('Account ID must be positive.')
    root_owned(CONFIG, True); root_owned(STATE, True); root_owned(DB_CONFIG, True)
    configuration = json.loads(CONFIG.read_text())
    ipaddress.IPv4Address(configuration['server_ip'])
    lock = os.open(str(STATE / 'agent.lock'), os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lock, 'w') as stream:
        fcntl.flock(stream.fileno(), fcntl.LOCK_EX)
        row = fetch(args.account)
        spec = validate_spec(row, configuration)
        if args.action == 'provision':
            if row['status'] != 'pending':
                raise Refused('Only pending requests may be provisioned. Existing Linux accounts are never overwritten.')
            plan = preflight(spec, configuration)
            if not args.apply:
                print(json.dumps(plan, indent=2)); return
            provision(spec, configuration)
        elif args.action == 'recover':
            state_file = STATE / (str(spec.account_id)+'.json')
            root_owned(state_file, True)
            journal = json.loads(state_file.read_text())
            if args.reuse_linux_uid is not None:
                plan = early_recovery_plan(spec, row, journal, configuration, args.reuse_linux_uid)
                if not args.apply:
                    print(json.dumps(plan, indent=2)); return
                provision(spec, configuration, reuse_linux_uid=args.reuse_linux_uid)
                return
            plan = recovery_plan(spec, row, journal)
            if not args.apply:
                print(json.dumps(plan, indent=2)); return
            recover(spec, configuration, journal)
        else:
            state_file = STATE / (str(spec.account_id)+'.json')
            root_owned(state_file, True)
            journal = json.loads(state_file.read_text())
            if row['status'] != 'ssl_pending' or journal.get('stage') != 'ssl_pending' or not spec_matches(journal.get('spec'), spec):
                raise Refused('SSL retries require an unchanged, previously provisioned request with SSL pending.')
            if not args.apply:
                print('Plan: retry SSL for '+spec.domain+'; no account directories will be changed.'); return
            root_owned(spec.site_file)
            finish(spec, configuration, journal)


def record_setup_stage(run_sql, quote, table, row_id, stage=None, status=None):
    import json
    import time
    if table not in ('hosting_accounts', 'hosting_domains') or type(row_id) is not int or row_id < 1:
        raise ValueError('Invalid setup timing target.')
    raw = run_sql("SELECT JSON_OBJECT('status',status,'created',UNIX_TIMESTAMP(created_at),'times',setup_stage_times) FROM "+table+' WHERE id='+str(row_id))
    if not raw:
        return
    row = json.loads(raw)
    times = row['times']
    if isinstance(times, str):
        times = json.loads(times)
    now = int(time.time())
    if not times:
        if row['status'] not in ('pending', 'queued'):
            return
        times = {'_current':'queued', '_running':True, 'queued':{'start':int(row['created']), 'elapsed':0}}
    current = times.get('_current')
    target = {'ssl_pending':'ssl', 'dns_pending':'dns', 'ssl_skipped':'ssl'}.get(stage, stage) or current
    terminal = status in ('active', 'failed') or stage == 'complete'
    if target == 'complete':
        target = current
    if target != current or terminal:
        if current and times.get('_running'):
            entry = times[current]
            entry['elapsed'] += max(0, now - entry['start'])
        times['_running'] = False
        if target != current and not terminal:
            entry = times.setdefault(target, {'start':now, 'elapsed':0})
            entry['start'] = now
            times['_current'] = target
            times['_running'] = True
    elif not times.get('_running') and not terminal:
        times[current]['start'] = now
        times['_running'] = True
    run_sql('UPDATE '+table+' SET setup_stage_times='+quote(json.dumps(times,separators=(',',':')))+' WHERE id='+str(row_id))

if __name__ == '__main__':
    try:
        main()
    except (Refused, OSError, ValueError, subprocess.SubprocessError) as error:
        print('STOP: '+str(error), file=sys.stderr)
        sys.exit(1)
