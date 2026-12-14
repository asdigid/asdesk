"""Privileged operations for the Server Settings maintenance pages."""
import base64
import fcntl
import hashlib
import hmac
import ipaddress
import json
import os
from pathlib import Path
import pwd
import re
import subprocess
import tempfile
import time
import uuid

import agent
import mongodb_manager
import network_settings
from sql_manager import ADMIN as MARIADB_ADMIN

SYSTEMCTL = '/usr/bin/systemctl'
SYSTEMD_RUN = '/usr/bin/systemd-run'
CRONTAB = '/usr/bin/crontab'
DNF = '/usr/bin/dnf'
DNF_UNIT = 'asdig-dnf-maintenance.service'
DNF_TIMERS = {
    'notify': 'dnf-automatic-notifyonly.timer',
    'download': 'dnf-automatic-download.timer',
    'install': 'dnf-automatic-install.timer',
    'configured': 'dnf-automatic.timer',
}
DATABASE_ENGINES = {
    'install-postgresql': ('postgresql-server', 'postgresql.service', 'appstream'),
    'install-mongodb': ('mongodb-org', 'mongod.service', 'asdesk-mongodb-org-8.0'),
}
MONGODB_REPO = Path('/etc/yum.repos.d/asdesk-mongodb-org-8.0.repo')
MONGODB_REPO_CONFIG = """[asdesk-mongodb-org-8.0]
name=MongoDB Community 8.0
baseurl=https://repo.mongodb.org/yum/redhat/9/mongodb-org/8.0/x86_64/
enabled=1
gpgcheck=1
gpgkey=https://pgp.mongodb.com/server-8.0.asc
sslverify=1
includepkgs=mongodb-org*,mongodb-mongosh*,mongodb-database-tools*
priority=1
"""
REBOOT_TIMER = 'asdig-reboot.timer'
MAX_CRON = 65536


def run(*args, input_data=None):
    return subprocess.run(args, input=input_data, capture_output=True, timeout=8,
                          env={**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C'})


def require(*args, input_data=None):
    result = run(*args, input_data=input_data)
    if result.returncode != 0:
        raise ValueError('The operating system refused the request. Review the service journal.')
    return result.stdout


def cron_user(page, value):
    if page == 'root-crontab':
        return 'root'
    if type(value) is not int or not 1 <= value < 10**18:
        raise ValueError('Choose a hosting account.')
    name = agent.sql("SELECT username FROM hosting_accounts WHERE id=" + str(value)
                     + " AND status IN ('active','ssl_pending')")
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', name) or name in agent.RESERVED:
        raise ValueError('Choose an active hosting account.')
    user = pwd.getpwnam(name)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != '/home/' + name:
        raise ValueError('The Linux hosting account could not be verified.')
    return name


def read_cron(name):
    result = run(CRONTAB, '-u', name, '-l')
    if result.returncode != 0:
        if result.returncode == 1 and result.stderr.strip() == ('no crontab for ' + name).encode():
            return b''
        raise ValueError('The current crontab could not be read.')
    if len(result.stdout) > MAX_CRON:
        raise ValueError('This crontab is larger than 64 KiB.')
    return result.stdout


def revision(data):
    return hashlib.sha256(data).hexdigest()


def crontab(page, request):
    name = cron_user(page, request.get('account'))
    current = read_cron(name)
    if request['operation'] == 'read':
        return {'crontab': current.decode('utf-8'), 'revision': revision(current)}
    if request['operation'] != 'save':
        raise ValueError('Unknown crontab operation.')
    if request.get('revision') != revision(current):
        raise ValueError('The crontab changed. Reload before saving.')
    value = request.get('crontab')
    if value is None:
        value = ''
    if not isinstance(value, str) or '\0' in value:
        raise ValueError('The crontab must contain text.')
    data = value.replace('\r\n', '\n').encode('utf-8')
    if b'\r' in data or len(data) > MAX_CRON:
        raise ValueError('Enter a valid crontab of at most 64 KiB.')
    if data and not data.endswith(b'\n'):
        data += b'\n'
    if data == current:
        return {'message': 'The crontab is unchanged.'}
    with tempfile.NamedTemporaryFile(prefix='asdig-crontab-', dir='/run') as source:
        source.write(data)
        source.flush()
        if run(CRONTAB, '-u', name, '-T', source.name).returncode != 0:
            raise ValueError('Cronie rejected the syntax. Review the schedules and commands.')
        if read_cron(name) != current:
            raise ValueError('The crontab changed. Reload before saving.')
        require(CRONTAB, '-u', name, source.name)
    return {'message': 'Crontab saved.'}


def network():
    addresses = json.loads(require('/usr/bin/ip', '-j', 'address', 'show'))
    routes = json.loads(require('/usr/bin/ip', '-j', 'route', 'show', 'default'))
    routes += json.loads(require('/usr/bin/ip', '-j', '-6', 'route', 'show', 'default'))
    nameservers = []
    for line in Path('/etc/resolv.conf').read_text().splitlines():
        fields = line.split()
        if len(fields) >= 2 and fields[0] == 'nameserver':
            nameservers.append(str(ipaddress.ip_address(fields[1])))
    return {
        'interfaces': [{
            'name': entry['ifname'], 'state': entry['operstate'],
            'addresses': [f"{item['local']}/{item['prefixlen']}" for item in entry.get('addr_info', [])][:64],
        } for entry in addresses[:128]],
        'routes': [{
            'interface': route.get('dev', ''), 'gateway': route.get('gateway', ''),
            'metric': route.get('metric'),
        } for route in routes[:64]],
        'nameservers': nameservers[:16],
        **network_settings.view(require),
    }


def unit_status(unit):
    properties = ('LoadState', 'ActiveState', 'SubState', 'UnitFileState', 'NextElapseUSecRealtime',
                  'Result', 'ExecMainStatus', 'InvocationID', 'Description')
    result = run(SYSTEMCTL, 'show', unit, *(f'--property={item}' for item in properties))
    status = dict(line.split('=', 1) for line in result.stdout.decode().splitlines() if '=' in line)
    if result.returncode != 0 and status.get('LoadState') != 'not-found':
        if result.stderr.strip() == ('Unit ' + unit + ' could not be found.').encode():
            return {'LoadState': 'not-found', 'ActiveState': 'inactive'}
        raise ValueError('The systemd maintenance status is unavailable.')
    return status


def reboot_pending():
    return unit_status(REBOOT_TIMER).get('ActiveState') in {'active', 'activating', 'reloading'}


def dnf_busy(status):
    return status.get('ActiveState') in {'activating', 'deactivating', 'reloading'} or status.get('SubState') == 'running'


def dnf_update_rows(output):
    rows = []
    for line in output.splitlines():
        if line.strip() == 'Obsoleting Packages':
            break
        match = re.fullmatch(r'\s*([A-Za-z0-9][A-Za-z0-9+_.-]*)\.([a-z0-9_]+)\s+([0-9][^\s]*)\s+([^\s]+)\s*', line)
        if match:
            rows.append(dict(zip(('name', 'arch', 'version', 'repository'), match.groups())))
    return rows


def dnf_read_view(result, request):
    view = request.get('view')
    if view == 'installed':
        listing = require('/usr/bin/rpm', '-qa', '--queryformat', '%{NAME}\t%{ARCH}\t%{VERSION}\t%{RELEASE}\n')
        lines = listing.decode('utf-8', errors='replace').splitlines()
        result['installed'] = [dict(zip(('name', 'arch', 'version', 'release'), row))
                               for line in sorted(lines) if len(row := line.split('\t')) == 4][:4000]
        result['installed_limited'] = len(lines) > 4000
    elif view == 'repositories':
        output = require(DNF, '-C', '-q', 'repolist', '--all').decode('utf-8', errors='replace')
        result['repositories'] = [
            {'id': match[1], 'name': match[2], 'status': match[3]}
            for line in output.splitlines()
            if (match := re.fullmatch(r'(\S+)\s+(.+?)\s+(enabled|disabled)', line.strip()))
        ][:1000]
    elif view == 'history':
        if type(history_id := request.get('history_id')) is int and 1 <= history_id <= 2147483647:
            result['history_detail'] = require(DNF, '-C', 'history', 'info', str(history_id))[-32768:].decode('utf-8', errors='replace')
        output = require(DNF, '-C', 'history', 'list').decode('utf-8', errors='replace')
        result['history'] = []
        for line in output.splitlines():
            fields = line.split('|', 1)
            if len(fields) != 2 or not re.fullmatch(r'\d+', fields[0].strip()):
                continue
            columns = fields[1].rsplit('|', 3)
            if len(columns) == 4:
                result['history'].append([fields[0].strip(), *(field.strip() for field in columns)])
            if len(result['history']) == 100:
                break
    elif view == 'log':
        path = Path('/var/log/dnf.log')
        if path.is_file():
            agent.trusted_chain(path)
            result['dnf_log'] = require('/usr/bin/tail', '-c', '32768', '--', str(path)).decode('utf-8', errors='replace')
    elif view == 'automatic':
        result['timers'] = {key: unit_status(unit) for key, unit in DNF_TIMERS.items()}


def dnf_automatic(request):
    action = request['operation']
    enable = action == 'automatic-enable'
    mode = request.get('timer')
    if not isinstance(mode, str) or mode not in DNF_TIMERS or request.get('confirmation') != ('ENABLE' if enable else 'DISABLE'):
        raise ValueError('Confirm the selected automatic update timer change.')
    unit = DNF_TIMERS[mode]
    current = unit_status(unit)
    if current.get('LoadState') != 'loaded':
        raise ValueError('This DNF Automatic timer is unavailable on the server.')
    if enable:
        for other in DNF_TIMERS.values():
            if other == unit:
                continue
            state = unit_status(other)
            if state.get('ActiveState') in {'active', 'activating', 'reloading'} or state.get('UnitFileState') in {'enabled', 'enabled-runtime'}:
                raise ValueError('Disable the other enabled DNF Automatic timer before switching modes.')
    require(SYSTEMCTL, 'enable' if enable else 'disable', '--now', unit)
    return {'message': 'Automatic update timer enabled.' if enable else 'Automatic update timer disabled.'}


def kernel_status():
    running = os.uname().release
    default = None
    try:
        result = run('/usr/sbin/grubby', '--default-kernel')
        match = re.fullmatch(rb'/boot/vmlinuz-([A-Za-z0-9._+-]+)', result.stdout.strip())
        if result.returncode == 0 and match:
            default = match[1].decode('ascii')
    except (OSError, subprocess.TimeoutExpired):
        pass

    installed = None
    try:
        result = run('/usr/bin/rpm', '-q', '--last', 'kernel-core')
        first = result.stdout.splitlines()[:1]
        match = re.match(rb'kernel-core-([A-Za-z0-9._+~-]+)\s', first[0]) if first else None
        if result.returncode == 0 and match:
            installed = match[1].decode('ascii')
    except (OSError, subprocess.TimeoutExpired):
        pass

    return {'running': running, 'installed': installed, 'default': default}


def configure_mongodb_repo():
    release = Path('/etc/os-release').read_text()
    if not re.search(r'^ID="?almalinux"?$', release, re.M) or not re.search(r'^VERSION_ID="?9(?:\.[0-9]+)?"?$', release, re.M) or os.uname().machine != 'x86_64':
        raise ValueError('The MongoDB installer supports AlmaLinux 9 on x86_64.')
    if not re.search(r'^flags\s*:.*\bavx\b', Path('/proc/cpuinfo').read_text(), re.M):
        raise ValueError('MongoDB requires AVX support from the server CPU.')
    agent.trusted_chain(MONGODB_REPO.parent)
    if MONGODB_REPO.exists() or MONGODB_REPO.is_symlink():
        agent.root_owned(MONGODB_REPO)
        if MONGODB_REPO.read_text() != MONGODB_REPO_CONFIG:
            raise ValueError('The ASDIG MongoDB repository has been modified. Review it on the server.')
        return
    with tempfile.NamedTemporaryFile(mode='w', dir=MONGODB_REPO.parent, delete=False) as output:
        path = Path(output.name)
        try:
            output.write(MONGODB_REPO_CONFIG)
            output.flush()
            os.fchmod(output.fileno(), 0o644)
            os.link(path, MONGODB_REPO)
        finally:
            path.unlink(missing_ok=True)


def postgresql_query(sql, *, database='postgres', **variables):
    output = require('/usr/sbin/runuser', '-u', 'postgres', '--', '/usr/bin/psql',
                     '-X', '--no-password', '--quiet', '--no-align', '--tuples-only',
                     '--host=/var/run/postgresql', f'--dbname={database}', '--username=postgres',
                     '--set=ON_ERROR_STOP=1', *(f'--set={key}={value}' for key, value in variables.items()),
                     input_data=(sql + '\n').encode())
    return output.decode('utf-8')


def postgresql_scram_verifier(password):
    salt = os.urandom(16)
    salted = hashlib.pbkdf2_hmac('sha256', password.encode('ascii'), salt, 4096)
    client = hmac.digest(salted, b'Client Key', 'sha256')
    stored = hashlib.sha256(client).digest()
    server = hmac.digest(salted, b'Server Key', 'sha256')
    encoded_salt, encoded_stored, encoded_server = (base64.b64encode(value).decode('ascii')
                                                    for value in (salt, stored, server))
    return f'SCRAM-SHA-256$4096:{encoded_salt}${encoded_stored}:{encoded_server}'


POSTGRESQL_UNPRIVILEGED_LOGIN = """rolcanlogin
    AND NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls)
    AND NOT EXISTS (SELECT 1 FROM pg_auth_members WHERE member = pg_roles.oid)"""


def edit_postgresql_loopback_auth(name, enable):
    hba_path = postgresql_query('SHOW hba_file;').strip()
    command = ('/usr/sbin/runuser', '-u', 'postgres', '--', '/usr/bin/python3', '-I',
               '-c', Path(__file__).with_name('postgresql_hba.py').read_text(encoding='utf-8'))
    action = 'enable' if enable else 'disable'
    edit = run(*command, action, hba_path, name)
    if edit.returncode:
        raise ValueError('Could not edit the ASDIG rules in pg_hba.conf. Review the file on the server.')
    backup = json.loads(edit.stdout)
    if not backup and not enable:
        return None
    try:
        if postgresql_query('SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL;').strip() != '0':
            raise ValueError('PostgreSQL reported errors in pg_hba.conf.')
        previous = postgresql_query('SELECT pg_conf_load_time();').strip()
        if postgresql_query('SELECT pg_reload_conf();').strip() != 't':
            raise ValueError('PostgreSQL could not reload its authentication configuration.')
        for _ in range(12):
            if postgresql_query('SELECT pg_conf_load_time();').strip() != previous:
                break
            time.sleep(0.1)
        else:
            raise ValueError('PostgreSQL did not confirm the configuration reload.')
        if enable:
            probe = run('/usr/bin/env', 'PGPASSFILE=/dev/null', '/usr/bin/psql', '-X', '--no-password',
                        '--host=127.0.0.1', '--dbname=postgres', f'--username={name}', '-c', 'SELECT 1;')
            if probe.returncode == 0 or b'no password supplied' not in probe.stderr:
                raise ValueError('PostgreSQL did not request a password over localhost TCP.')
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        if backup:
            try:
                require(*command, 'restore', hba_path, backup)
                postgresql_query('SELECT pg_reload_conf();')
            except (OSError, ValueError, subprocess.SubprocessError):
                raise ValueError(f'Could not restore PostgreSQL authentication rules. Backup: {backup}.') from None
        raise ValueError(str(error)) from None
    return backup


def change_postgresql_loopback_auth(name, account_marker, enable):
    check = postgresql_query(f"""SELECT CASE WHEN (SELECT a.rolpassword FROM pg_authid a WHERE a.oid = pg_roles.oid)
        LIKE 'SCRAM-SHA-256$%' THEN 'scram' ELSE 'other' END
        FROM pg_roles WHERE rolname = '{name}' AND shobj_description(oid, 'pg_authid') = '{account_marker}'
            AND {POSTGRESQL_UNPRIVILEGED_LOGIN};""").strip()
    if not check:
        raise ValueError('Choose an eligible PostgreSQL login managed by this hosting account.')
    if enable and check != 'scram':
        raise ValueError('Change this SQL user’s password in ASDIG before enabling localhost password login.')
    edit_postgresql_loopback_auth(name, enable)
    return {'message': f'Localhost password login {"enabled" if enable else "disabled"} for {name}.'}


def postgresql_password_verifier(request):
    password = request.get('password')
    if not isinstance(password, str) or not re.fullmatch(r'[!-~]{12,128}', password):
        raise ValueError('Use 12–128 printable ASCII characters without spaces for the password.')
    return postgresql_scram_verifier(password)


def transfer_postgresql_ownership(database, role, current_owner, account_marker):
    if (not isinstance(current_owner, str) or not 1 <= len(current_owner) <= 63
            or '\x00' in current_owner or current_owner == role):
        raise ValueError('Choose a different owner for the PostgreSQL database.')
    postgresql_query(f"""BEGIN;
        SET LOCAL lock_timeout = '5s';
        SELECT set_config('asdig.expected_database_owner', :'current_owner', true);
        DO $asdig$
        DECLARE
            database_owner text;
        BEGIN
            SELECT pg_get_userbyid(d.datdba) INTO database_owner
                FROM pg_database d
                WHERE d.datname = '{database}' AND NOT d.datistemplate
                    AND shobj_description(d.oid, 'pg_database') = '{account_marker}';
            IF database_owner IS NULL THEN
                RAISE EXCEPTION 'The database is not managed by this hosting account.';
            END IF;
            IF database_owner <> current_setting('asdig.expected_database_owner') THEN
                RAISE EXCEPTION 'The database owner has changed. Reload the page and try again.';
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{role}'
                AND shobj_description(oid, 'pg_authid') = '{account_marker}'
                AND {POSTGRESQL_UNPRIVILEGED_LOGIN}) THEN
                RAISE EXCEPTION 'Choose an eligible PostgreSQL login from the same hosting account.';
            END IF;
            ALTER DATABASE "{database}" OWNER TO "{role}";
            IF NOT EXISTS (SELECT 1 FROM pg_database d JOIN pg_roles r ON r.oid = d.datdba
                WHERE d.datname = '{database}' AND r.rolname = '{role}') THEN
                RAISE EXCEPTION 'The new database owner could not be verified.';
            END IF;
        END;
        $asdig$;
        COMMIT;""", current_owner=current_owner)
    return {'message': f'PostgreSQL database {database} is now owned by {role}.'}


def delete_postgresql_user(name, account_marker):
    role_filter = f"""rolname = '{name}'
        AND shobj_description(oid, 'pg_authid') = '{account_marker}'
        AND {POSTGRESQL_UNPRIVILEGED_LOGIN}"""
    role_oid = postgresql_query(f'SELECT oid FROM pg_roles WHERE {role_filter};').strip()
    if not role_oid.isdigit():
        raise ValueError('Choose an eligible PostgreSQL login managed by this hosting account.')
    dependencies = postgresql_query(f"""
        WITH dependencies AS (
            SELECT CASE WHEN s.dbid = 0
                THEN pg_describe_object(s.classid, s.objid, s.objsubid)
                ELSE 'database ' || COALESCE(quote_ident(d.datname), s.dbid::text) END AS location,
                s.deptype
            FROM pg_shdepend s LEFT JOIN pg_database d ON d.oid = s.dbid
            WHERE s.refclassid = 'pg_authid'::regclass AND s.refobjid = {role_oid}
        )
        SELECT location || ': ' || count(*) || ' ' || CASE deptype
                WHEN 'o' THEN 'ownership dependencies'
                WHEN 'a' THEN 'grants'
                WHEN 'i' THEN 'initial privilege dependencies'
                WHEN 'r' THEN 'policy dependencies'
                ELSE 'role dependencies' END
        FROM dependencies
        GROUP BY location, deptype
        ORDER BY 1 LIMIT 11;
    """).strip().splitlines()
    if dependencies:
        summary = '; '.join(dependencies[:10]) + ('; more dependencies exist' if len(dependencies) > 10 else '')
        raise ValueError('Resolve the PostgreSQL login dependencies before deleting it: ' + summary + '.')
    if postgresql_query(f'SELECT 1 FROM pg_stat_activity WHERE usesysid = {role_oid} LIMIT 1;').strip():
        raise ValueError('Close the active sessions for this PostgreSQL login before deleting it.')
    postgresql_query(f"""DO $asdig$
        BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE oid = {role_oid} AND {role_filter}) THEN
                RAISE EXCEPTION 'The login changed after review.';
            END IF;
            IF EXISTS (SELECT 1 FROM pg_stat_activity WHERE usesysid = {role_oid}) THEN
                RAISE EXCEPTION 'Close the active login sessions before deleting the login.';
            END IF;
            DROP ROLE "{name}";
        END;
        $asdig$;""")
    try:
        edit_postgresql_loopback_auth(name, False)
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        return {'message': f'PostgreSQL login {name} deleted. Its authentication rules need review. {error}'}
    return {'message': f'PostgreSQL login {name} deleted.'}


def sync_postgresql_backup_directory(directory):
    fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def backup_postgresql_database(name, archive):
    environment = {**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C'}
    partial = archive.with_suffix('.partial')
    with partial.open('xb') as output:
        os.fchmod(output.fileno(), 0o600)
        subprocess.run([
            '/usr/sbin/runuser', '-u', 'postgres', '--', '/usr/bin/pg_dump',
            '--no-password', '--host=/var/run/postgresql', '--username=postgres',
            '--format=custom', '--dbname=' + name,
        ], stdout=output, stderr=subprocess.PIPE, check=True, timeout=8, env=environment)
        output.flush()
        os.fsync(output.fileno())
    if partial.stat().st_size == 0:
        raise ValueError('The PostgreSQL backup is empty.')
    with partial.open('rb') as backup:
        subprocess.run(['/usr/sbin/runuser', '-u', 'postgres', '--', '/usr/bin/pg_restore',
                        '--create', '--exit-on-error', '--file=/dev/null'],
                       stdin=backup, capture_output=True, check=True, timeout=6, env=environment)
    partial.rename(archive)
    sync_postgresql_backup_directory(archive.parent)


def save_postgresql_database_backup(name, account_marker):
    def managed_database_oid():
        return postgresql_query("""SELECT oid FROM pg_database
            WHERE datname = :'name' AND NOT datistemplate
            AND shobj_description(oid, 'pg_database') = :'marker';""",
                                name=name, marker=account_marker).strip()

    oid = managed_database_oid()
    if not re.fullmatch(r'\d+', oid):
        raise ValueError('Choose a PostgreSQL database managed by this hosting account.')
    backup_root = agent.STATE / 'postgresql-deletions'
    backup_root.mkdir(mode=0o700, exist_ok=True)
    agent.trusted_chain(backup_root)
    agent.root_owned(backup_root, True)

    # The restore picker only lists published directories with a matching backup name.
    staged = Path(tempfile.mkdtemp(prefix='.' + name + '-', dir=backup_root))
    published = staged.with_name(staged.name[1:])
    archive = staged / 'database.dump'
    try:
        backup_postgresql_database(name, archive)
        if managed_database_oid() != oid:
            raise ValueError('The managed database changed during backup.')
        staged.rename(published)
        sync_postgresql_backup_directory(backup_root)
        sync_postgresql_backup_directory(backup_root.parent)
    except (OSError, ValueError, subprocess.SubprocessError):
        raise ValueError('PostgreSQL backup creation or archive verification could not be confirmed.') from None
    finally:
        if staged.exists():
            archive.unlink(missing_ok=True)
            archive.with_suffix('.partial').unlink(missing_ok=True)
            staged.rmdir()
    return {'message': f'PostgreSQL backup verified. {published / "database.dump"}'}


def delete_postgresql_database(name, account_marker):
    database_filter = f"""datname = '{name}' AND NOT datistemplate
        AND shobj_description(oid, 'pg_database') = '{account_marker}'"""
    row = postgresql_query(f'SELECT oid, datconnlimit FROM pg_database WHERE {database_filter};').strip()
    if not re.fullmatch(r'\d+\|-?\d+', row):
        raise ValueError('Choose a PostgreSQL database managed by this hosting account.')
    database_oid, original_limit = row.split('|')
    backup_root = agent.STATE / 'postgresql-deletions'
    backup_root.mkdir(mode=0o700, exist_ok=True)
    agent.trusted_chain(backup_root)
    agent.root_owned(backup_root, True)
    same_database = f'oid = {database_oid} AND {database_filter}'
    archive = Path(tempfile.mkdtemp(prefix=name + '-', dir=backup_root)) / 'database.dump'
    metadata_path = archive.parent / 'database.json'
    with metadata_path.open('x') as metadata:
        os.fchmod(metadata.fileno(), 0o600)
        json.dump({'database': name, 'oid': int(database_oid), 'connection_limit': int(original_limit)}, metadata)
        metadata.flush()
        os.fsync(metadata.fileno())
    for directory in (archive.parent, backup_root, backup_root.parent):
        sync_postgresql_backup_directory(directory)

    # PostgreSQL administrators can still connect to take the dump at a connection limit of zero.
    dropped = False
    try:
        postgresql_query(f"""DO $asdig$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_database WHERE {same_database} AND datconnlimit = {original_limit}) THEN
                    RAISE EXCEPTION 'The database changed before backup.';
                END IF;
                ALTER DATABASE "{name}" CONNECTION LIMIT 0;
            END;
            $asdig$;""")
        if postgresql_query(f'SELECT 1 FROM pg_stat_activity WHERE datid = {database_oid} LIMIT 1;').strip():
            raise ValueError('Close all connections to this PostgreSQL database and try again.')
        try:
            backup_postgresql_database(name, archive)
        except (OSError, ValueError, subprocess.SubprocessError):
            archive.unlink(missing_ok=True)
            archive.with_suffix('.partial').unlink(missing_ok=True)
            raise ValueError('PostgreSQL backup creation or archive verification failed. The database was kept.') from None
        try:
            postgresql_query(fr"""SELECT EXISTS (SELECT 1 FROM pg_database
                WHERE {same_database} AND datconnlimit = 0) AS safe_to_drop \gset
                \if :safe_to_drop
                    DROP DATABASE "{name}";
                \endif
                """)
            dropped = not postgresql_query(f'SELECT 1 FROM pg_database WHERE oid = {database_oid};').strip()
        except (OSError, ValueError, subprocess.SubprocessError):
            raise ValueError(f'PostgreSQL did not confirm deletion. Review active sessions and database dependencies. Verified backup: {archive}.') from None
        if not dropped:
            raise ValueError(f'PostgreSQL database settings changed during backup. Verified backup: {archive}.')
    finally:
        if not dropped:
            try:
                postgresql_query(f"""DO $asdig$
                    BEGIN
                        IF EXISTS (SELECT 1 FROM pg_database
                            WHERE oid = {database_oid} AND datname = '{name}' AND datconnlimit = 0) THEN
                            ALTER DATABASE "{name}" CONNECTION LIMIT {original_limit};
                        END IF;
                    END;
                    $asdig$;""")
            except (OSError, ValueError, subprocess.SubprocessError):
                raise ValueError(f'Could not restore the PostgreSQL connection limit. Review {metadata_path}.') from None
        if not archive.exists():
            metadata_path.unlink()
            archive.parent.rmdir()
    return {'message': f'PostgreSQL database {name} deleted. Verified backup: {archive}.'}


def postgresql_schema_access(request, database, role, account_marker):
    preview = request['operation'] == 'preview-postgresql-schema-access'
    schema = request.get('schema') or ''
    if not isinstance(schema, str) or len(schema.encode()) > 63 or '\x00' in schema:
        raise ValueError('Choose a valid PostgreSQL schema.')
    profile = request.get('access_profile')
    token = request.get('preview_token')
    if not preview and (not schema or profile not in ('read_only', 'read_write')
                        or not isinstance(token, str) or not re.fullmatch(r'[a-f0-9]{32}', token)):
        raise ValueError('Review the schema preview and choose an access profile.')

    schemas = """SELECT oid, nspname, nspowner FROM pg_namespace
        WHERE left(nspname, 3) <> 'pg_' AND nspname <> 'information_schema'"""
    objects = """SELECT c.oid, c.relname, c.relkind, c.relowner FROM pg_class c
        WHERE c.relnamespace = namespace_id AND (
            c.relkind IN ('r', 'p') OR (c.relkind = 'S' AND EXISTS (
                SELECT 1 FROM pg_depend d JOIN pg_class t ON t.oid = d.refobjid
                WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid
                    AND d.refclassid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
                    AND t.relnamespace = namespace_id AND t.relkind IN ('r', 'p')
            ))
        )"""
    action = ''
    if not preview:
        table_access = ("GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE %I.%I TO %I"
                        if profile == 'read_write' else "GRANT SELECT ON TABLE %I.%I TO %I")
        sequence_access = ("GRANT USAGE ON SEQUENCE %I.%I TO %I" if profile == 'read_write'
                           else "REVOKE USAGE ON SEQUENCE %I.%I FROM %I")
        action = f"""
            IF current_setting('asdig.preview_token') <> preview_token THEN
                PERFORM set_config('asdig.preview', '{{"error":"Schema objects changed. Preview the schema again."}}', true);
                RETURN;
            END IF;
            EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), target_role);
            EXECUTE format('GRANT USAGE ON SCHEMA %I TO %I', target_schema, target_role);
            FOR object IN SELECT * FROM jsonb_to_recordset(inventory)
                AS entry(relname text, relkind text)
            LOOP
                IF object.relkind = 'S' THEN
                    EXECUTE format('{sequence_access}', target_schema, object.relname, target_role);
                ELSE
                    IF '{profile}' = 'read_only' THEN
                        EXECUTE format('REVOKE INSERT, UPDATE, DELETE ON TABLE %I.%I FROM %I',
                            target_schema, object.relname, target_role);
                    END IF;
                    EXECUTE format('{table_access}', target_schema, object.relname, target_role);
                END IF;
            END LOOP;
        """

    output = postgresql_query(f"""BEGIN;
        SET LOCAL lock_timeout = '3s';
        SELECT set_config('asdig.schema', :'schema', true) IS NOT NULL,
            set_config('asdig.preview_token', :'token', true) IS NOT NULL;
        DO $asdig$
        DECLARE
            target_schema text := current_setting('asdig.schema');
            target_role text := '{role}';
            role_id oid;
            namespace_id oid;
            schema_owner oid;
            inventory jsonb;
            preview_token text;
            object record;
        BEGIN
            SELECT oid INTO role_id FROM pg_roles
                WHERE rolname = target_role
                    AND shobj_description(oid, 'pg_authid') = '{account_marker}'
                    AND {POSTGRESQL_UNPRIVILEGED_LOGIN};
            IF role_id IS NULL OR NOT EXISTS (SELECT 1 FROM pg_database
                WHERE datname = current_database() AND NOT datistemplate AND datdba <> role_id
                    AND shobj_description(oid, 'pg_database') = '{account_marker}') THEN
                RAISE EXCEPTION 'The database and login are not eligible.';
            END IF;
            IF target_schema = '' THEN
                PERFORM set_config('asdig.preview', jsonb_build_object('schemas', COALESCE(
                    (SELECT jsonb_agg(nspname ORDER BY nspname) FROM ({schemas}) s WHERE nspowner <> role_id),
                    '[]'::jsonb))::text, true);
                RETURN;
            END IF;
            SELECT oid, nspowner INTO namespace_id, schema_owner FROM ({schemas}) s WHERE nspname = target_schema;
            IF namespace_id IS NULL OR schema_owner = role_id THEN
                RAISE EXCEPTION 'Choose an eligible schema.';
            END IF;
            SELECT COALESCE(jsonb_agg(to_jsonb(resource) ORDER BY oid), '[]'::jsonb)
                INTO inventory FROM ({objects}) resource;
            IF EXISTS (SELECT 1 FROM jsonb_to_recordset(inventory) AS entry(relowner oid)
                WHERE relowner = role_id) THEN
                RAISE EXCEPTION 'The selected login owns objects in the schema.';
            END IF;
            preview_token := md5(jsonb_build_array(current_database(), role_id, namespace_id, inventory)::text);
            {action}
            PERFORM set_config('asdig.preview', jsonb_build_object(
                'preview_token', preview_token,
                'tables', COALESCE((SELECT jsonb_agg(relname ORDER BY relname) FROM (
                    SELECT relname FROM jsonb_to_recordset(inventory) AS entry(relname text, relkind text)
                    WHERE relkind <> 'S' ORDER BY relname LIMIT 200
                ) sample), '[]'::jsonb),
                'table_privileges', COALESCE((SELECT jsonb_agg(jsonb_build_object(
                    'name', relname,
                    'read', has_table_privilege(role_id, oid, 'SELECT'),
                    'insert', has_table_privilege(role_id, oid, 'INSERT'),
                    'update', has_table_privilege(role_id, oid, 'UPDATE'),
                    'delete', has_table_privilege(role_id, oid, 'DELETE')
                ) ORDER BY relname) FROM (
                    SELECT oid, relname FROM jsonb_to_recordset(inventory)
                        AS entry(oid oid, relname text, relkind text)
                    WHERE relkind <> 'S' ORDER BY relname LIMIT 200
                ) sample), '[]'::jsonb),
                'table_count', (SELECT count(*) FROM jsonb_to_recordset(inventory) AS entry(relkind text) WHERE relkind <> 'S'),
                'sequence_count', (SELECT count(*) FROM jsonb_to_recordset(inventory) AS entry(relkind text) WHERE relkind = 'S')
            )::text, true);
        END;
        $asdig$;
        SELECT current_setting('asdig.preview');
        COMMIT;""", database=database, schema=schema, token=token or '')
    result = json.loads(output.strip().splitlines()[-1])
    if 'error' in result:
        raise ValueError(result['error'])
    if preview:
        return result
    return {'message': f'PostgreSQL access updated for {role} in {schema}.',
            'table_privileges': result['table_privileges'], 'table_count': result['table_count']}


def create_postgresql_resource(request):
    if unit_status('postgresql.service').get('ActiveState') != 'active':
        raise ValueError('Start PostgreSQL before managing databases or users.')
    account_id = request.get('hosting_account_id')
    if type(account_id) is not int or not 1 <= account_id < 10**18:
        raise ValueError('Choose a hosting account.')
    username = agent.sql("SELECT username FROM hosting_accounts WHERE id=" + str(account_id)
                         + " AND status IN ('active','ssl_pending')")
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username) or username in agent.RESERVED:
        raise ValueError('Choose an active hosting account.')
    suffix = request.get('suffix')
    if not isinstance(suffix, str) or not re.fullmatch(r'[a-z][a-z0-9_]{0,31}', suffix):
        raise ValueError('Enter a valid name suffix.')
    name = f'{username}_{suffix}'
    identifier = r'(?!pg_)[a-z][a-z0-9_]{0,62}'
    if not re.fullmatch(identifier, name):
        raise ValueError('The account prefix is reserved by PostgreSQL.')

    account_marker = f'ASDIG hosting account {account_id}'
    operation = request['operation']
    if operation in ('enable-postgresql-loopback-auth', 'disable-postgresql-loopback-auth'):
        return change_postgresql_loopback_auth(name, account_marker, operation == 'enable-postgresql-loopback-auth')
    if operation == 'backup-postgresql-database':
        return save_postgresql_database_backup(name, account_marker)
    if operation in ('delete-postgresql-database', 'delete-postgresql-user'):
        if request.get('confirmation') != 'DELETE':
            raise ValueError('Type DELETE to confirm deletion.')
        if operation == 'delete-postgresql-database':
            return delete_postgresql_database(name, account_marker)
        return delete_postgresql_user(name, account_marker)
    if operation in ('grant-postgresql-connect', 'revoke-postgresql-connect', 'transfer-postgresql-ownership',
                     'preview-postgresql-schema-access', 'change-postgresql-schema-access'):
        role = request.get('sql_user')
        if not isinstance(role, str) or not re.fullmatch(identifier, role) or not role.startswith(username + '_'):
            raise ValueError('Choose a PostgreSQL login from the same hosting account.')
        if operation == 'transfer-postgresql-ownership':
            return transfer_postgresql_ownership(name, role, request.get('current_owner'), account_marker)
        if operation in ('preview-postgresql-schema-access', 'change-postgresql-schema-access'):
            return postgresql_schema_access(request, name, role, account_marker)
        grant = operation == 'grant-postgresql-connect'
        statement = f'GRANT CONNECT ON DATABASE "{name}" TO "{role}"' if grant else (
            f'REVOKE CONNECT ON DATABASE "{name}" FROM "{role}" RESTRICT')
        expected = 'true' if grant else 'false'
        postgresql_query(f"""DO $asdig$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_database d CROSS JOIN pg_roles
                    WHERE d.datname = '{name}' AND NOT d.datistemplate
                    AND d.datdba <> pg_roles.oid
                    AND shobj_description(d.oid, 'pg_database') = '{account_marker}'
                    AND rolname = '{role}'
                    AND shobj_description(pg_roles.oid, 'pg_authid') = '{account_marker}'
                    AND {POSTGRESQL_UNPRIVILEGED_LOGIN}) THEN
                    RAISE EXCEPTION 'The database and login are not eligible for panel access changes.';
                END IF;
                {statement};
                IF (EXISTS (SELECT 1 FROM pg_database d
                    CROSS JOIN LATERAL aclexplode(d.datacl) acl
                    JOIN pg_roles r ON r.oid = acl.grantee
                    WHERE d.datname = '{name}' AND r.rolname = '{role}'
                    AND acl.privilege_type = 'CONNECT')) <> {expected} THEN
                    RAISE EXCEPTION 'The requested direct CONNECT state could not be verified.';
                END IF;
            END;
            $asdig$;""")
        return {'message': 'Direct PostgreSQL CONNECT granted.' if grant else 'Direct PostgreSQL CONNECT revoked.'}

    if request['operation'] == 'change-postgresql-password':
        verifier = postgresql_password_verifier(request)
        postgresql_query(f"""DO $asdig$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{name}'
                    AND shobj_description(oid, 'pg_authid') = '{account_marker}'
                    AND {POSTGRESQL_UNPRIVILEGED_LOGIN}) THEN
                    RAISE EXCEPTION 'The PostgreSQL login is not eligible for panel password changes.';
                END IF;
                ALTER ROLE "{name}" PASSWORD '{verifier}';
            END;
            $asdig$;""")
        return {'message': 'PostgreSQL password changed.'}

    user_only = request['operation'] == 'create-postgresql-user'
    mode = request.get('creation_mode')
    if not user_only and mode not in ('with_user', 'database_only'):
        raise ValueError('Choose a database creation mode.')
    create_role = user_only or mode == 'with_user'
    role_sql = ''
    owner = 'postgres'
    if create_role:
        if postgresql_query("SELECT 1 FROM pg_roles WHERE rolname = :'name';", name=name).strip():
            raise ValueError('A PostgreSQL role with this name already exists.')
        verifier = postgresql_password_verifier(request)
        role_sql = (f'CREATE ROLE "{name}" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE '
                    f"NOREPLICATION NOBYPASSRLS PASSWORD '{verifier}'; "
                    f"""COMMENT ON ROLE "{name}" IS '{account_marker}'; """)
        owner = name
    elif request.get('existing_sql_user'):
        owner = request['existing_sql_user']
        if not isinstance(owner, str) or not re.fullmatch(identifier, owner) or not owner.startswith(username + '_'):
            raise ValueError('Choose a PostgreSQL user created for this hosting account.')
        if not postgresql_query("""SELECT 1 FROM pg_roles WHERE rolname = :'owner'
            AND shobj_description(oid, 'pg_authid') = :'marker'
            AND rolcanlogin AND NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls);""",
                                owner=owner, marker=account_marker).strip():
            raise ValueError('Choose a PostgreSQL user created for this hosting account.')

    if user_only:
        postgresql_query(f'BEGIN; {role_sql} COMMIT;')
        return {'message': 'PostgreSQL user created.'}

    if postgresql_query("SELECT 1 FROM pg_database WHERE datname = :'name';", name=name).strip():
        raise ValueError('A PostgreSQL database with this name already exists.')
    postgresql_query(f'CREATE DATABASE "{name}" TEMPLATE template0 ALLOW_CONNECTIONS false;')
    try:
        postgresql_query(f'BEGIN; {role_sql} REVOKE ALL ON DATABASE "{name}" FROM PUBLIC; '
                         f"""COMMENT ON DATABASE "{name}" IS '{account_marker}'; """
                         f'ALTER DATABASE "{name}" OWNER TO "{owner}"; '
                         f'ALTER DATABASE "{name}" ALLOW_CONNECTIONS true; COMMIT;')
    except (OSError, ValueError, subprocess.SubprocessError):
        raise ValueError('The database was created with connections disabled. Review its privileges in PostgreSQL before opening it.') from None
    return {'message': 'PostgreSQL database and user created.' if create_role else 'PostgreSQL database created.'}


def database_inventory(request):
    engine = request.get('engine')
    tab = request.get('tab')
    search = request.get('search', '')
    services = {'postgresql': 'postgresql.service', 'mongodb': 'mongod.service'}
    if engine not in services or tab not in {'databases', 'users'} or not isinstance(search, str) or len(search) > 253 or '\x00' in search:
        raise ValueError('Invalid database inventory request.')
    status = unit_status(services[engine])
    result = {'service': status.get('ActiveState'), 'installed': status.get('LoadState') == 'loaded'}
    if result['service'] != 'active':
        return result
    if engine == 'mongodb':
        return result | mongodb_manager.inventory(request)

    queries = {
        'databases': """SELECT datname::text AS name, pg_get_userbyid(datdba) AS owner,
            pg_database_size(oid) AS bytes_used, pg_size_pretty(pg_database_size(oid)) AS size,
            substring(shobj_description(oid, 'pg_database') from '^ASDIG hosting account ([0-9]+)$') AS account_id,
            datallowconn AS accepts_connections,
            ARRAY(SELECT DISTINCT CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END
                FROM aclexplode(COALESCE(datacl, acldefault('d', datdba))) a
                WHERE a.privilege_type = 'CONNECT' ORDER BY 1) AS access
            FROM pg_database WHERE NOT datistemplate AND position(lower(:'search') in lower(datname)) > 0""",
        'users': f"""SELECT rolname::text AS name, rolsuper AS administrator,
            ({POSTGRESQL_UNPRIVILEGED_LOGIN}) AS password_eligible,
            substring(shobj_description(oid, 'pg_authid') from '^ASDIG hosting account ([0-9]+)$') AS account_id,
            (SELECT count(*) FROM pg_stat_activity WHERE usesysid = pg_roles.oid AND backend_type = 'client backend') AS connections,
            ARRAY(SELECT datname FROM pg_database d WHERE NOT datistemplate AND
                (d.datdba = pg_roles.oid OR EXISTS (SELECT 1 FROM aclexplode(d.datacl) a
                    WHERE a.grantee = pg_roles.oid AND a.privilege_type = 'CONNECT'))
                ORDER BY datname) AS access
            FROM pg_roles WHERE rolcanlogin AND position(lower(:'search') in lower(rolname)) > 0""",
    }
    filters = request.get('filters', {})
    if not isinstance(filters, dict):
        raise ValueError('Invalid PostgreSQL inventory filters.')
    account = filters.get('account') or ''
    state = filters.get('state') or ''
    sort = filters.get('sort') or 'name'
    direction = 'DESC' if filters.get('direction') == 'desc' else 'ASC'
    columns = {'name': 'name', 'owner': 'account_id', 'availability': 'account_id IS NOT NULL',
               'access': 'cardinality(access)'}
    columns.update({'bytes_used': 'bytes_used'} if tab == 'databases' else {'connections': 'connections'})
    order_by = columns.get(sort, 'name')
    try:
        raw = postgresql_query(f"""SELECT row_to_json(resource) FROM ({queries[tab]}) resource
            WHERE (:'account' = '' OR resource.account_id = :'account')
            AND CASE :'state'
                WHEN 'managed' THEN resource.account_id IS NOT NULL
                WHEN 'observed' THEN resource.account_id IS NULL
                WHEN 'missing' THEN false
                ELSE true END
            ORDER BY {order_by} {direction} NULLS LAST, name ASC LIMIT 201;""",
                               search=search, account=account, state=state)
        rows = [json.loads(line) for line in raw.splitlines() if line]
        result.update(rows=rows[:200], limited=len(rows) > 200)
        role_choices = postgresql_query(f"""SELECT json_build_object('name', rolname,
            'account_id', substring(shobj_description(oid, 'pg_authid') from '^ASDIG hosting account ([0-9]+)$'),
            'connect_eligible', ({POSTGRESQL_UNPRIVILEGED_LOGIN}))
            FROM pg_roles WHERE rolcanlogin AND NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls)
            AND shobj_description(oid, 'pg_authid') ~ '^ASDIG hosting account [0-9]+$'
            ORDER BY rolname;""")
        result['role_choices'] = [json.loads(line) for line in role_choices.splitlines() if line]
    except (OSError, ValueError, subprocess.SubprocessError):
        result['read_error'] = 'Could not read PostgreSQL inventory through its local socket.'
    return result


def database_server(request):
    operation = request['operation']
    if operation.startswith('mongodb-'):
        return mongodb_manager.dispatch(request, lambda account: cron_user('user-crontabs', account))
    if operation in {'create-postgresql-database', 'create-postgresql-user', 'change-postgresql-password',
                     'grant-postgresql-connect', 'revoke-postgresql-connect', 'transfer-postgresql-ownership',
                     'backup-postgresql-database', 'delete-postgresql-database', 'delete-postgresql-user',
                     'preview-postgresql-schema-access', 'change-postgresql-schema-access',
                     'enable-postgresql-loopback-auth', 'disable-postgresql-loopback-auth'}:
        return create_postgresql_resource(request)
    if operation in {'setup-postgresql', 'setup-mongodb'}:
        return queue_database_setup(request)
    if operation in DATABASE_ENGINES:
        return package_operation(request, database_install=True)
    uninstall = re.fullmatch(r'(preview-)?uninstall-(postgresql|mongodb)', operation)
    if uninstall:
        return uninstall_database_engine(request, uninstall[2], preview=bool(uninstall[1]))
    if operation != 'read':
        raise ValueError('Unknown database server operation.')

    view = request.get('view', 'processes')
    if view == 'inventory':
        return database_inventory(request)
    result = {'mariadb_status': unit_status('mariadb.service').get('ActiveState')}
    if view == 'engines':
        result['engines'] = {}
        for action, (package, unit, _) in DATABASE_ENGINES.items():
            installed = run('/usr/bin/rpm', '-q', '--qf', '%{VERSION}-%{RELEASE}.%{ARCH}', package)
            service = unit_status(unit)
            result['engines'][action] = {
                'version': installed.stdout.decode(errors='replace') if installed.returncode == 0 else None,
                'status': service.get('ActiveState'),
                'enabled': service.get('UnitFileState') == 'enabled',
            }
        job = package_operation({'operation': 'read'})
        if (re.fullmatch(r'ASDIG DNF (?:install|uninstall)-(?:postgresql|mongodb)(?: [0-9a-f]{32})?', job['transaction'])
                or re.fullmatch(r'ASDIG database setup-(?:postgresql|mongodb) [0-9a-f]{32}', job['transaction'])):
            result['job'] = job
        result['package_busy'] = job['running']
        return result

    queries = {
        'processes': """SELECT JSON_OBJECT('id', ID, 'user', USER, 'host', HOST, 'database', DB,
            'command', COMMAND, 'seconds', TIME, 'state', STATE)
            FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()
            ORDER BY (COMMAND = 'Sleep'), TIME DESC, ID LIMIT 100""",
        'configuration': """SELECT JSON_OBJECT('name', VARIABLE_NAME, 'value', GLOBAL_VALUE)
            FROM information_schema.SYSTEM_VARIABLES WHERE VARIABLE_NAME IN
            ('VERSION', 'MAX_CONNECTIONS', 'INNODB_BUFFER_POOL_SIZE', 'WAIT_TIMEOUT',
             'SLOW_QUERY_LOG', 'LONG_QUERY_TIME', 'MAX_ALLOWED_PACKET', 'THREAD_CACHE_SIZE')
            ORDER BY VARIABLE_NAME""",
        'remote': """SELECT JSON_OBJECT('name', VARIABLE_NAME, 'value', GLOBAL_VALUE)
            FROM information_schema.SYSTEM_VARIABLES WHERE VARIABLE_NAME IN
            ('BIND_ADDRESS', 'PORT', 'SKIP_NETWORKING', 'HAVE_SSL', 'REQUIRE_SECURE_TRANSPORT')
            ORDER BY VARIABLE_NAME""",
    }
    if not isinstance(view, str) or view not in queries:
        raise ValueError('Unknown database server view.')
    try:
        raw = require(*MARIADB_ADMIN, input_data=(queries[view] + ';\n').encode())
        result['rows'] = [json.loads(line) for line in raw.splitlines()]
    except (OSError, ValueError, subprocess.SubprocessError):
        result['read_error'] = 'MariaDB diagnostics are unavailable. Check the local MariaDB service.'
    return result


def queue_database_setup(request):
    operation = request['operation']
    mongo = operation == 'setup-mongodb'
    label, unit, filename = (
        ('MongoDB', 'mongod.service', 'mongodb_setup.py') if mongo
        else ('PostgreSQL', 'postgresql.service', 'database_engine_setup.py')
    )
    status = unit_status(DNF_UNIT)
    if dnf_busy(status) or reboot_pending() or network_settings.pending(require):
        raise ValueError('Wait for pending server maintenance before finishing database setup.')
    service = unit_status(unit)
    if service.get('LoadState') != 'loaded':
        raise ValueError(f'Install {label} before finishing setup.')
    if mongo and service.get('ActiveState') not in {'active', 'inactive', 'failed'}:
        raise ValueError('Wait for the MongoDB service to reach a stable state before finishing setup.')
    helper = Path(__file__).with_name(filename)
    agent.trusted_chain(helper)
    if not helper.is_file():
        raise ValueError('The database setup helper is unavailable.')
    if status.get('LoadState') == 'loaded':
        require(SYSTEMCTL, 'stop', DNF_UNIT)
        run(SYSTEMCTL, 'reset-failed', DNF_UNIT)
    token = uuid.uuid4().hex
    description = 'ASDIG database ' + operation + ' ' + token
    args = []
    path = None
    try:
        if mongo:
            username, password = request.get('mongodb_username'), request.get('password')
            if (not isinstance(username, str) or not re.fullmatch(r'[A-Za-z][A-Za-z0-9_.-]{0,63}', username)
                    or not isinstance(password, str) or not 12 <= len(password) <= 128
                    or re.search(r'[\x00-\x1f\x7f]', password)):
                raise ValueError('Enter a valid MongoDB administrator username and password.')
            directory = Path('/run/asdig-mongodb-setup')
            directory.mkdir(mode=0o700, exist_ok=True)
            agent.trusted_chain(directory)
            agent.root_owned(directory, True)
            path = directory / (token + '.json')
            agent.create_file(path, json.dumps({'username': username, 'password': password}), mode=0o600)
            args.append(str(path))
        require(SYSTEMD_RUN, '--unit=' + DNF_UNIT, '--remain-after-exit', '--no-block',
                '--property=RuntimeMaxSec=300', '--setenv=LC_ALL=C', '--description=' + description,
                '--', '/usr/bin/python3', str(helper), *args)
    except Exception:
        if path is not None:
            path.unlink(missing_ok=True)
        raise
    return {'message': f'{label} setup queued.', 'transaction': description}


def uninstall_database_engine(request, engine, preview):
    status = unit_status(DNF_UNIT)
    if dnf_busy(status) or reboot_pending() or network_settings.pending(require):
        raise ValueError('Wait for pending server maintenance before uninstalling.')
    helper = Path(__file__).with_name('database_engine_uninstall.py')
    agent.trusted_chain(helper)
    command = ['/usr/bin/python3', str(helper), engine]
    if preview:
        result = run(*command)
        if result.returncode != 0:
            raise ValueError(result.stderr.decode(errors='replace').strip()[-1000:]
                             or 'The uninstall preview could not be prepared.')
        return json.loads(result.stdout)

    fingerprint = request.get('uninstall_preview')
    if (request.get('confirmation') != 'UNINSTALL' or not isinstance(fingerprint, str)
            or not re.fullmatch(r'[0-9a-f]{64}', fingerprint)):
        raise ValueError('Review the package list and type UNINSTALL to confirm.')
    if status.get('LoadState') == 'loaded':
        require(SYSTEMCTL, 'stop', DNF_UNIT)
        run(SYSTEMCTL, 'reset-failed', DNF_UNIT)
    description = 'ASDIG DNF uninstall-' + engine + ' ' + uuid.uuid4().hex
    require(SYSTEMD_RUN, '--unit=' + DNF_UNIT, '--remain-after-exit', '--no-block',
            '--setenv=LC_ALL=C', '--setenv=PYTHONUNBUFFERED=1', '--description=' + description,
            '--', *command, fingerprint)
    return {'message': 'Database engine uninstall queued.', 'transaction': description}


def package_operation(request, database_install=False):
    status = unit_status(DNF_UNIT)
    operation = request['operation']
    if operation == 'read':
        invocation = status.get('InvocationID', '')
        output = b''
        has_updates = status.get('ExecMainStatus') == '100' and not dnf_busy(status)
        if re.fullmatch(r'[0-9a-f]{32}', invocation) and invocation != '0' * 32:
            output = require('/usr/bin/journalctl', '--no-pager', '--output=cat', '--lines=4000' if has_updates else '--lines=80',
                             '_SYSTEMD_INVOCATION_ID=' + invocation)
        updates = dnf_update_rows(output[-262144:].decode('utf-8', errors='replace')) if has_updates else []
        result = {'status': status.get('ActiveState'), 'running': dnf_busy(status),
                'result': status.get('Result'), 'exit_code': status.get('ExecMainStatus'),
                'output': output[-32768:].decode('utf-8', errors='replace'),
                'checked': status.get('Description') == 'ASDIG DNF check' or has_updates,
                'updates': updates[:2000], 'updates_limited': len(updates) > 2000 or len(output) > 262144
                    or (has_updates and output.count(b'\n') >= 4000),
                'transaction': status.get('Description', '')}
        if request.get('include_kernel') is True:
            result['kernel'] = kernel_status()
        try:
            dnf_read_view(result, request)
        except (OSError, ValueError, subprocess.TimeoutExpired, agent.Refused):
            result['view_error'] = 'Could not load this DNF view. Refresh status to try again.'
        return result
    allowed = DATABASE_ENGINES if database_install else {
        'check', 'upgrade', 'lookup', 'preview-install', 'preview-remove', 'install', 'remove',
        'automatic-enable', 'automatic-disable',
    }
    if operation not in allowed:
        raise ValueError('Unknown DNF operation.')
    if dnf_busy(status) or reboot_pending() or network_settings.pending(require):
        raise ValueError('Wait for the running package operation or cancel the scheduled reboot.')
    if operation in {'automatic-enable', 'automatic-disable'}:
        return dnf_automatic(request)
    if not os.access(DNF, os.X_OK):
        raise ValueError('DNF is unavailable on this server.')
    package = DATABASE_ENGINES[operation][0] if database_install else request.get('package')
    if operation not in {'check', 'upgrade'} and (
        not isinstance(package, str) or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9+_.-]{0,127}', package)
        or package.lower().endswith('.rpm')
    ):
        raise ValueError('Enter one package name from the configured repositories.')
    if operation in {'upgrade', 'install', 'remove'} and request.get('confirmation') != operation.upper():
        raise ValueError(f'Type {operation.upper()} to confirm the package transaction.')
    if database_install:
        if request.get('confirmation') != 'INSTALL':
            raise ValueError('Type INSTALL to confirm the database engine installation.')
        if operation == 'install-mongodb':
            configure_mongodb_repo()
    transaction = request.get('transaction')
    if transaction is not None:
        if (not isinstance(transaction, str) or not re.fullmatch(r'[0-9a-f-]{36}', transaction)
                or package != 'nginx-mod-modsecurity' or operation not in {'preview-install', 'install'}):
            raise ValueError('Invalid ModSecurity package transaction.')
        if operation == 'install':
            if status.get('Description') != 'ASDIG ModSecurity preview-install ' + transaction:
                raise ValueError('The package preview changed. Run Preview install again.')
            preview = package_operation({'operation': 'read'})
            if 'Transaction Summary' not in preview['output'] or 'Operation aborted.' not in preview['output']:
                raise ValueError('DNF did not return a reviewable install preview.')
    if status.get('LoadState') == 'loaded':
        require(SYSTEMCTL, 'stop', DNF_UNIT)
        run(SYSTEMCTL, 'reset-failed', DNF_UNIT)
    if database_install:
        repository = DATABASE_ENGINES[operation][2]
        dnf_args = ['-y', '--setopt=gpgcheck=1', f'--setopt={repository}.gpgcheck=1',
                    'repository-packages', repository, 'install', package]
    elif operation == 'check':
        dnf_args = ['--refresh', 'check-update']
    elif operation == 'upgrade':
        dnf_args = ['--refresh', '-y', 'upgrade']
    elif operation == 'lookup':
        dnf_args = ['list', '--', package]
    else:
        action = operation.removeprefix('preview-')
        dnf_args = ['--assumeno' if operation.startswith('preview-') else '-y']
        if action == 'remove':
            dnf_args.append('--setopt=clean_requirements_on_remove=False')
        dnf_args.extend([action, '--', package])
    args = ['--property=SuccessExitStatus=100'] if operation == 'check' else []
    description = 'ASDIG DNF ' + operation
    if transaction is not None:
        description = 'ASDIG ModSecurity ' + operation + ' ' + transaction
    if database_install:
        description += ' ' + uuid.uuid4().hex
    require(SYSTEMD_RUN, '--unit=' + DNF_UNIT, '--remain-after-exit', '--no-block', '--setenv=LC_ALL=C',
            '--setenv=PYTHONUNBUFFERED=1', *args, '--description=' + description, '--', DNF, *dnf_args)
    return {'message': 'DNF operation queued. Refresh this page for the result.', 'transaction': description}


def reboot(request):
    pending = reboot_pending()
    operation = request['operation']
    if operation == 'read':
        return {'pending': pending}
    if operation == 'cancel':
        if pending:
            require(SYSTEMCTL, 'stop', REBOOT_TIMER)
        return {'message': 'No ASDIG reboot is scheduled.'}
    if operation != 'schedule' or request.get('confirmation') != 'REBOOT':
        raise ValueError('Type REBOOT to schedule a reboot.')
    if pending or dnf_busy(unit_status(DNF_UNIT)) or network_settings.pending(require):
        raise ValueError('A reboot or package operation is already in progress.')
    require(SYSTEMD_RUN, '--unit=asdig-reboot', '--on-active=1min', '--timer-property=AccuracySec=1s',
            '--timer-property=RemainAfterElapse=no', '--', SYSTEMCTL, 'reboot')
    return {'message': 'Reboot scheduled in one minute.'}


def dispatch(request):
    actor = request.get('actor')
    if (type(actor) is not int or not 1 <= actor < 10**18
            or agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(actor)
                         + ' AND is_admin=1 AND is_active=1') != '1'):
        raise ValueError('Server maintenance requires an active administrator.')
    page = request.get('page')
    operation = request.get('operation')
    if not isinstance(operation, str):
        raise ValueError('Invalid maintenance operation.')
    try:
        if page == 'native-account-recovery':
            import native_account_recovery
            if operation == 'status':
                return native_account_recovery.status(request)
            return native_account_recovery.queue(request)
        if page == 'cpanel-migration':
            import cpanel_migration_panel
            if operation == 'status':
                return cpanel_migration_panel.status(request)
            if operation == 'run':
                return {'run': cpanel_migration_panel.run_status(request.get('run'), request.get('diff'))}
            return cpanel_migration_panel.queue(request)
        if page == 'asdig-server-migration' and operation in ('preflight', 'stage', 'status'):
            import asdesk_server_migration
            if operation == 'status':
                return asdesk_server_migration.status(request)
            return asdesk_server_migration.queue(request, operation)
        if page == 'database-server' and operation in ('database-restore-list', 'database-restore-queue', 'database-restore-status'):
            import database_restore
            if operation == 'database-restore-list':
                return database_restore.choices(request.get('engine'))
            if operation == 'database-restore-status':
                return database_restore.status(request)
            return database_restore.queue(request)
        if page == 'database-server' and operation == 'read':
            return database_server(request)
        if page == 'database-server' and operation == 'mongodb-job':
            return mongodb_manager.job_status(request.get('job'))
        fd = os.open('/run/asdesk-server-tools.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
        with os.fdopen(fd, 'r+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if page == 'network-configuration':
                if operation == 'read':
                    return network()
                if operation == 'network-trial' and (reboot_pending() or dnf_busy(unit_status(DNF_UNIT))):
                    raise ValueError('Wait for server maintenance to finish before starting a network trial.')
                return {'message': network_settings.change(require, request)}
            if page in {'root-crontab', 'user-crontabs'}:
                return crontab(page, request)
            if page == 'dnf-packages':
                return package_operation(request)
            if page == 'database-server':
                return database_server(request)
            if page == 'reboot-server':
                return reboot(request)
    except BlockingIOError:
        raise ValueError('Another maintenance request is being processed. Try again.') from None
    except (OSError, KeyError, UnicodeError, subprocess.SubprocessError):
        raise ValueError('The maintenance service could not complete the request.') from None
    raise ValueError('Unknown maintenance operation.')
