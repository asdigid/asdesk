#!/usr/bin/python3
"""Create isolated, on-demand client database tool containers."""
import fcntl
import grp
import json
import os
import pwd
from pathlib import Path
import re
import secrets
import signal
import socket
import subprocess
import sys
import time
from contextlib import contextmanager

import agent
from database_scope import authorized_actor

BASE = Path('/var/lib/asdesk-client-tools')
RUNTIME = Path('/run/asdesk-client-tools')
CONFIG = Path('/etc/asdesk-client-tools')
NAME = re.compile(r'[a-z][a-z0-9_]{2,15}')
RESOURCE = re.compile(r'[a-z][a-z0-9_]{0,62}')
ENGINES = {'postgresql': 'pgadmin', 'mongodb': 'mongonaut'}


def run(command, *, data=None, timeout=30):
    result = subprocess.run(command, input=data, text=True, capture_output=True, timeout=timeout)
    if result.returncode:
        raise RuntimeError('Tool command failed: ' + Path(command[0]).name)
    return result.stdout.strip()


def private(path):
    agent.trusted_chain(path.parent)
    path.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(path)


def write(path, value, mode=0o600, group=0, owner=0):
    temporary = path.with_name(path.name + '.' + secrets.token_hex(8))
    descriptor = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, mode)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(value)
            stream.flush()
            os.fsync(stream.fileno())
        os.chown(temporary, owner, group)
        os.chmod(temporary, mode)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def account(identifier):
    if type(identifier) is not int or not 1 <= identifier < 10**18:
        raise ValueError('Choose a hosting account.')
    username = agent.sql("SELECT username FROM hosting_accounts WHERE id=" + str(identifier)
                         + " AND status IN ('active','ssl_pending')")
    if not NAME.fullmatch(username) or username in agent.RESERVED:
        raise ValueError('This hosting account is unavailable.')
    return username


def enabled(engine):
    if engine not in ENGINES:
        return False
    encoded = agent.sql("SELECT HEX(database_engines) FROM asdig_general_settings_revisions WHERE database_engines IS NOT NULL ORDER BY id DESC LIMIT 1")
    try:
        selected = json.loads(bytes.fromhex(encoded).decode('utf-8'))
        if isinstance(selected, str):
            selected = json.loads(selected)
        return isinstance(selected, list) and engine in selected
    except (TypeError, ValueError, UnicodeError):
        return False


@contextmanager
def locks():
    descriptors = []
    try:
        for path in [Path('/run/asdesk-server-tools.lock'), agent.STATE / 'agent.lock']:
            descriptor = os.open(path, os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
            descriptors.append(descriptor)
            deadline = time.monotonic() + 20
            while True:
                try:
                    fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    break
                except BlockingIOError:
                    if time.monotonic() >= deadline:
                        raise ValueError('Another server operation is running. Retry shortly.') from None
                    time.sleep(0.2)
        yield
    finally:
        for descriptor in reversed(descriptors):
            os.close(descriptor)


def dispatch(request):
    identifier = request.get('hosting_account_id')
    engine = request.get('engine')
    if not authorized_actor(agent, request.get('actor'), identifier, client_only=True):
        raise ValueError('This hosting account is unavailable to your login.')
    account(identifier)
    if not enabled(engine) or agent.sql('SELECT enabled FROM panel_maintenance_settings WHERE id=1') == '1':
        raise ValueError('This database tool is unavailable.')
    instance = ENGINES[engine] + '-' + str(identifier)
    status = subprocess.run(['systemctl', 'is-active', '--quiet', 'asdesk-client-tool@' + instance], capture_output=True)
    ready = RUNTIME / (instance + '.json')
    if status.returncode == 0 and ready.is_file() and time.time() - ready.stat().st_mtime < 20:
        return {'ready': True}
    failed = subprocess.run(['systemctl', 'is-failed', '--quiet', 'asdesk-client-tool@' + instance], capture_output=True)
    if failed.returncode == 0 and request.get('retry') is not True:
        return {'ready': False, 'failed': True, 'message': 'Workspace setup stopped. Your administrator can review the database tool service.'}
    if request.get('retry') is True:
        run(['systemctl', 'reset-failed', 'asdesk-client-tool@' + instance], timeout=5)
    run(['systemctl', 'enable', 'asdesk-client-tool@' + instance], timeout=5)
    run(['systemctl', 'start', '--no-block', 'asdesk-client-tool@' + instance], timeout=5)
    return {'ready': False, 'failed': False}


def postgres(sql, *, database='postgres'):
    return run(['/usr/sbin/runuser', '-u', 'postgres', '--', '/usr/bin/psql', '-X', '-Atq',
                '--no-password', '--host=/var/run/postgresql', '--dbname=' + database,
                '--set=ON_ERROR_STOP=1'], data=sql + '\n')


def pg_scope(identifier, username, state=None):
    if state is not None:
        import pgadmin_account_sso
        return pgadmin_account_sso.sync(postgres, identifier, username, state)
    marker = 'ASDIG hosting account ' + str(identifier)
    rows = json.loads(postgres("""SELECT COALESCE(json_agg(row_to_json(t)), '[]') FROM (
        SELECT d.datname AS database, r.rolname AS role
        FROM pg_database d JOIN pg_roles r ON has_database_privilege(r.oid, d.oid, 'CONNECT')
        WHERE NOT d.datistemplate AND d.datallowconn
        AND shobj_description(d.oid, 'pg_database')='%s'
        AND shobj_description(r.oid, 'pg_authid')='%s'
        AND r.rolcanlogin AND NOT (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolreplication OR r.rolbypassrls)
        ORDER BY d.datname) t;""" % (marker, marker)))
    rows = [row for row in rows if all(isinstance(row.get(key), str) and RESOURCE.fullmatch(row[key])
            and row[key].startswith(username + '_') for key in ['database', 'role'])]
    if not rows:
        raise ValueError('Create a PostgreSQL database with a matching user first.')
    return rows


def pg_file(operation, path, content=''):
    script = '''import json,os,stat,sys,tempfile
from pathlib import Path
item=json.load(sys.stdin)
path=Path(item['path'])
info=path.lstat()
if not path.is_absolute() or not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid():
    raise SystemExit('Unexpected PostgreSQL authentication file')
if item['operation']=='read':
    sys.stdout.write(path.read_text())
else:
    fd,name=tempfile.mkstemp(dir=path.parent)
    try:
        os.fchmod(fd,stat.S_IMODE(info.st_mode))
        with os.fdopen(fd,'w') as output:
            output.write(item['content']);output.flush();os.fsync(output.fileno())
        os.replace(name,path)
    finally:
        if os.path.exists(name):os.unlink(name)
'''
    # Read and edit PostgreSQL-owned files without root filesystem privileges.
    result = subprocess.run(['/usr/sbin/runuser', '-u', 'postgres', '--', '/usr/bin/python3', '-I', '-c', script],
                            input=json.dumps({'operation': operation, 'path': str(path), 'content': content}),
                            text=True, capture_output=True, timeout=15)
    if result.returncode:
        raise RuntimeError('PostgreSQL authentication file could not be updated.')
    return result.stdout


def hba(identifier, rows, tool_role=None):
    path = Path(postgres('SHOW hba_file;'))
    source = pg_file('read', path)
    begin = '# BEGIN ASDIG CLIENT TOOL ' + str(identifier)
    end = '# END ASDIG CLIENT TOOL ' + str(identifier)
    pattern = re.escape(begin) + r'\n.*?' + re.escape(end) + r'\n?'
    clean = re.sub(pattern, '', source, flags=re.S)
    block = begin + '\n' + ''.join('local ' + row['database'] + ' ' + row['role'] + ' scram-sha-256\n' for row in rows)
    if tool_role:
        if not RESOURCE.fullmatch(tool_role):
            raise ValueError('Invalid PostgreSQL SSO role.')
        block += ('local all ' + tool_role + ' reject\n'
                  + 'host all ' + tool_role + ' 0.0.0.0/0 reject\n'
                  + 'host all ' + tool_role + ' ::/0 reject\n')
    block += end + '\n'
    updated = re.sub(pattern, lambda match: block, source, flags=re.S) if begin in source else block + clean
    if source == updated:
        return
    pg_file('write', path, updated)
    try:
        if postgres('SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL;') != '0':
            raise RuntimeError('PostgreSQL authentication configuration needs review.')
        postgres('SELECT pg_reload_conf();')
    except Exception:
        pg_file('write', path, source)
        postgres('SELECT pg_reload_conf();')
        raise


def pg_servers(rows):
    if not rows:
        return {'Servers': {}}
    row = rows[0]
    return {'Servers': {'1': {
        'Name': 'My PostgreSQL databases', 'Group': 'My PostgreSQL databases', 'Host': '/run/asdig-postgresql',
        'Port': 5432, 'MaintenanceDB': row['database'], 'Username': row['role'],
        'SharedUsername': row['role'], 'Shared': True, 'SSLMode': 'disable',
        'DBRestriction': ' '.join(item['database'] for item in rows),
        'PasswordExecCommand': 'asdig_account', 'PasswordExecExpiration': 60,
    }}}


def pg_credentials(directory, identifier, state, rows):
    import pgadmin_account_sso
    configuration = pgadmin_account_sso.credential_config(identifier, state, rows)
    write(directory / 'config/account.json', json.dumps(configuration), 0o400, 0, state['host_uid'])


def mongo_call(script, payload):
    import mongodb_manager
    credentials = mongodb_manager.read_json(mongodb_manager.CREDENTIALS)
    body = 'const input = ' + json.dumps({'credentials': credentials, **payload}) + ';\n' + script
    result = run(['/usr/bin/mongosh', '--nodb', '--quiet', '--norc', '--file', '/dev/stdin'], data=body, timeout=25)
    for line in reversed(result.splitlines()):
        if line.startswith('ASDIG:'):
            return json.loads(line[6:])
    raise RuntimeError('MongoDB tool scope could not be verified.')


MONGO_SCOPE = r"""
const a = new Mongo('mongodb://127.0.0.1:27017/?directConnection=true').getDB('admin');
if (!a.auth(input.credentials.username, input.credentials.password)) throw Error('authentication');
const rows = a.getSiblingDB('asdig_management').managed_databases.find({account: input.id}).toArray();
const names = [];
for (const row of rows) {
    if (typeof row._id !== 'string' || !row._id.startsWith(input.prefix) || !/^[a-z][a-z0-9_]{0,62}$/.test(row._id)) continue;
    const info = a.getSiblingDB(row._id).runCommand({listCollections:1, filter:{name:'asdig_database_marker'}, nameOnly:false});
    if (info.ok !== 1) throw Error('marker read');
    const uuid = info.cursor.firstBatch[0]?.info?.uuid;
    if (!uuid) continue;
    const b = EJSON.serialize(uuid).$binary;
    if (b?.subType !== '04') continue;
    const hex = Buffer.from(b.base64, 'base64').toString('hex');
    const marker = hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
    if (row.marker === marker) names.push(row._id);
}
const roles = names.map(db => ({role:'readWrite', db}));
const current = a.getUser(input.user);
if (current && current.customData?.asdigClientTool !== input.id) throw Error('identity collision');
if (current) a.updateUser(input.user, {roles});
else if (names.length) a.createUser({user:input.user, pwd:input.password, roles, customData:{asdigClientTool:input.id}});
print('ASDIG:' + JSON.stringify({databases:names.sort()}));
"""


def mongo_scope(identifier, username, state):
    result = mongo_call(MONGO_SCOPE, {'id': identifier, 'prefix': username + '_',
                                    'user': state['mongo_user'], 'password': state['mongo_password']})
    if not result['databases']:
        raise ValueError('Create a managed MongoDB database first.')
    return result['databases']


def readiness(instance, state, engine, identifier):
    value = {'account': identifier, 'engine': engine,
             'upstream': 'http://unix:' + str(RUNTIME / instance / 'http.sock') + ':',
             'key': state['key'], 'updated': int(time.time())}
    write(RUNTIME / (instance + '.json'), json.dumps(value), 0o640, grp.getgrnam('asdesk').gr_gid)


def inspect_image(engine):
    settings = json.loads((CONFIG / 'images.json').read_text())
    return settings[engine]


def private_uid():
    allocated = set()
    for path in BASE.glob('pgadmin-*/state.json'):
        agent.root_owned(path, True)
        value = json.loads(path.read_text()).get('host_uid')
        if type(value) is int:
            allocated.add(value)
    ranges = []
    subordinate = Path('/etc/subuid')
    if subordinate.exists():
        for line in subordinate.read_text().splitlines():
            parts = line.split(':')
            if len(parts) == 3 and parts[1].isdigit() and parts[2].isdigit():
                ranges.append((int(parts[1]), int(parts[1]) + int(parts[2])))
    for _ in range(100):
        identifier = 1000000000 + secrets.randbelow(1000000000)
        if identifier in allocated or any(start <= identifier < end for start, end in ranges):
            continue
        try:
            pwd.getpwuid(identifier)
        except KeyError:
            return identifier
    raise RuntimeError('A private pgAdmin process identity could not be allocated.')


def prepare(instance, engine, identifier, username):
    directory = BASE / instance
    private(directory)
    state_path = directory / 'state.json'
    if state_path.exists():
        agent.root_owned(state_path, True)
        state = json.loads(state_path.read_text())
    else:
        state = {'key': secrets.token_hex(32), 'bootstrap': secrets.token_urlsafe(36),
                 'mongo_user': 'asg_tool_' + str(identifier) + '_' + secrets.token_hex(8),
                 'mongo_password': secrets.token_urlsafe(36)}
        write(state_path, json.dumps(state))
    runtime = RUNTIME / instance
    runtime.mkdir(mode=0o755, exist_ok=True)
    os.chmod(runtime, 0o755)
    (runtime / 'http.sock').unlink(missing_ok=True)
    image = inspect_image(engine)
    name = 'asdig-tool-' + instance
    common = ['/usr/bin/podman', 'run', '--rm', '--pull=never', '--name', name,
              '--security-opt=no-new-privileges', '--no-healthcheck', '--cap-drop=all', '--pids-limit=512']
    if engine == 'postgresql':
        import pgadmin_account_sso
        if postgres("SELECT count(*) FROM pg_hba_file_rules WHERE type='local' AND auth_method='trust' AND error IS NULL;") != '0':
            raise ValueError('Review PostgreSQL local trust authentication before enabling client database tools.')
        if 'host_uid' not in state:
            state['host_uid'] = private_uid()
            write(state_path, json.dumps(state))
        host_uid = state['host_uid']
        if type(host_uid) is not int or not 1000000000 <= host_uid < 2000000000:
            raise RuntimeError('Invalid private pgAdmin process identity.')
        if pgadmin_account_sso.initialize(state, identifier):
            write(state_path, json.dumps(state))
        rows = pg_scope(identifier, username, state)
        hba(identifier, rows + state.get('_pg_legacy_hba', []), state['pg_role'])
        if not rows:
            raise ValueError('Create a managed PostgreSQL database first.')
        # Only the configuration/database directories are accessible to the container UID.
        os.chmod(directory, 0o711)
        for child in ['data']:
            target = directory / child
            target.mkdir(mode=0o700, exist_ok=True)
            os.chown(target, host_uid, 5050)
        os.chown(runtime, host_uid, grp.getgrnam('nginx').gr_gid)
        os.chmod(runtime, 0o2770)
        configuration = directory / 'config'
        configuration.mkdir(mode=0o750, exist_ok=True)
        os.chown(configuration, 0, 0)
        os.chmod(configuration, 0o755)
        pg_credentials(directory, identifier, state, rows)
        write(configuration / 'password.py', (CONFIG / 'pgadmin_account_password.py').read_text(), 0o444)
        write(directory / 'bootstrap', state['bootstrap'] + '\n', 0o440, 0, host_uid)
        write(configuration / 'servers.json', json.dumps(pg_servers(rows)), 0o440, 0, host_uid)
        script = (CONFIG / 'gunicorn.py').read_text()
        script = re.sub(r"_asdig_expected_token = '[a-f0-9]{64}'", '_asdig_expected_token = ' + repr(state['key']), script)
        script = re.sub(r"_asdig_account = '[^']+'", '_asdig_account = ' + repr('account-' + str(identifier) + '@manage.asdesk.web.id'), script)
        script += "\n# ASDIG isolated socket permissions\numask = 0o007\n"
        script += "\n# ASDIG pgAdmin socket group\nimport os as _asdig_os\n\ndef when_ready(server):\n    _asdig_os.chown('/run/pgadmin/pgadmin.sock', -1, " + str(grp.getgrnam('nginx').gr_gid) + ")\n    _asdig_os.chmod('/run/pgadmin/pgadmin.sock', 0o660)\n"
        write(directory / 'gunicorn.py', script, 0o440, 0, host_uid)
        env = {
            'PGADMIN_CONFIG_AUTHENTICATION_SOURCES': "['webserver']",
            'PGADMIN_CONFIG_WEBSERVER_REMOTE_USER': "'REMOTE_USER'",
            'PGADMIN_CONFIG_WEBSERVER_AUTO_CREATE_USER': 'True',
            'PGADMIN_CONFIG_WEBSERVER_REMOTE_USER_FROM_HEADER': 'False',
            'PGADMIN_CONFIG_ENHANCED_COOKIE_PROTECTION': 'False',
            'PGADMIN_CONFIG_MASTER_PASSWORD_REQUIRED': 'False',
            'PGADMIN_CONFIG_ALLOW_SAVE_PASSWORD': 'False',
            'PGADMIN_CONFIG_SERVER_PASSEXEC_COMMANDS': "{'asdig_account': ['/venv/bin/python3', '/asdig-config/password.py']}",
            'PGADMIN_CONFIG_SESSION_COOKIE_NAME': "'asdig_pga4_client_session'",
            'PGADMIN_CONFIG_SESSION_COOKIE_PATH': repr('/client/pgadmin/' + str(identifier) + '/'),
            'PGADMIN_DEFAULT_EMAIL': 'bootstrap-' + str(identifier) + '@manage.asdesk.web.id',
            'PGADMIN_DEFAULT_PASSWORD_FILE': '/run/asdig-bootstrap',
            'PGADMIN_SERVER_JSON_FILE': '/asdig-config/servers.json',
            'PGADMIN_REPLACE_SERVERS_ON_STARTUP': 'True',
            'PGADMIN_ENABLE_SOCK': '1', 'PGADMIN_DISABLE_POSTFIX': '1',
            'SCRIPT_NAME': '/client/pgadmin/' + str(identifier),
        }
        # The image listens on /run/pgadmin/pgadmin.sock; rename through a host symlink is not needed.
        # Distinct host UIDs prevent reuse of the pilot's PostgreSQL peer/ident login.
        command = common + ['--network=none', '--uidmap=0:0:5050', '--uidmap=5050:' + str(host_uid) + ':1',
                            '--uidmap=5051:5051:60485', '--gidmap=0:0:65536',
                            '--group-add=' + str(grp.getgrnam('nginx').gr_gid)]
        for key, value in env.items():
            command += ['-e', key + '=' + value]
        for source, destination in [
            (directory / 'bootstrap', '/run/asdig-bootstrap:ro'),
            (configuration, '/asdig-config:ro'),
            (directory / 'gunicorn.py', '/pgadmin4/gunicorn_config.py:ro'),
            (directory / 'data', '/var/lib/pgadmin'),
            (runtime, '/run/pgadmin'),
            (Path('/var/run/postgresql'), '/run/asdig-postgresql:ro'),
        ]:
            command += ['-v', str(source) + ':' + destination]
        command += [image]
        return command, state, rows, directory, name
    databases = mongo_scope(identifier, username, state)
    gateway = (CONFIG / 'gateway.cjs').read_text()
    gateway = gateway.replace("proxy.listen(8082, '0.0.0.0');", "proxy.listen('/asdig-run/http.sock', () => require('node:fs').chmodSync('/asdig-run/http.sock', 0o666));")
    write(directory / 'gateway.cjs', gateway, 0o444)
    os.chmod(directory, 0o711)
    settings = json.loads((CONFIG / 'images.json').read_text())
    env = {
        **settings['mongo_environment'],
        'ASDIG_MONGOADMIN_KEY': state['key'],
        'MONGONAUT_READONLY': 'false', 'MONGONAUT_ALLOW_SERVER_JS': 'false',
        'MONGONAUT_UPDATE_CHECK': 'false', 'MONGONAUT_TRUSTED_PROXY_HOPS': '1',
        'MONGONAUT_EXTERNAL_URL': 'https://manage.asdesk.web.id:2083/client/mongonaut/' + str(identifier),
        'MONGO_CONNECTION_URL': 'mongodb://' + state['mongo_user'] + ':' + state['mongo_password']
                                + '@10.0.2.2:27017/?authSource=admin&directConnection=true',
        'NODE_ENV': 'production', 'NEXT_TELEMETRY_DISABLED': '1',
    }
    write(directory / 'container.env', ''.join(key + '=' + value + '\n' for key, value in env.items()))
    command = common + ['--network=slirp4netns:allow_host_loopback=true', '--user=0:0',
                       '--env-file=' + str(directory / 'container.env'),
                       '-v', str(directory / 'gateway.cjs') + ':/asdig-gateway.cjs:ro',
                       '-v', str(runtime) + ':/asdig-run', '--entrypoint=node', image, '/asdig-gateway.cjs']
    return command, state, databases, directory, name


def probe(path, engine, key, identifier):
    prefix = '/client/pgadmin/' + str(identifier)
    route = prefix + '/' if engine == 'postgresql' else '/mongoadmin/api/ready'
    header = 'X-Asdig-PgAdmin-Assertion' if engine == 'postgresql' else 'X-Asdig-Mongoadmin-Key'
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as connection:
        connection.settimeout(5)
        connection.connect(str(path))
        connection.sendall(('GET ' + route + ' HTTP/1.0\r\nHost: manage.asdesk.web.id:2083\r\n'
                            + header + ': ' + key + '\r\nX-Script-Name: ' + prefix + '\r\n\r\n').encode())
        response = connection.recv(1024)
    return bool(re.match(rb'HTTP/1\.[01] (200|30[12378])\b', response))


def serve(instance):
    match = re.fullmatch(r'(pgadmin|mongonaut)-([1-9][0-9]{0,17})', instance)
    if not match:
        raise ValueError('Invalid workspace instance.')
    engine = 'postgresql' if match[1] == 'pgadmin' else 'mongodb'
    identifier = int(match[2])
    ready = RUNTIME / (instance + '.json')
    ready.unlink(missing_ok=True)
    username = account(identifier)
    if not enabled(engine):
        raise ValueError('The database engine is disabled.')
    with locks():
        command, state, scope, directory, name = prepare(instance, engine, identifier, username)
    log = directory / 'container.log'
    descriptor = os.open(log, os.O_CREAT | os.O_APPEND | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    with os.fdopen(descriptor, 'w') as output:
        agent.root_owned(log, True)
        process = subprocess.Popen(command, stdout=output, stderr=output)
    path = RUNTIME / instance / ('pgadmin.sock' if engine == 'postgresql' else 'http.sock')
    last_sync = 0
    healthy = False
    deadline = time.monotonic() + (300 if engine == 'postgresql' else 180)
    sso_verified = False
    try:
        while process.poll() is None:
            if path.exists():
                try:
                    healthy = probe(path, engine, state['key'], identifier)
                except (OSError, ValueError):
                    healthy = False
            if healthy:
                if time.monotonic() - last_sync > 60:
                    with locks():
                        if account(identifier) != username or not enabled(engine):
                            raise ValueError('Workspace authorization changed.')
                        if engine == 'mongodb':
                            scope = mongo_scope(identifier, username, state)
                        else:
                            updated = pg_scope(identifier, username, state)
                            hba(identifier, updated + state.get('_pg_legacy_hba', []), state['pg_role'])
                            pg_credentials(directory, identifier, state, updated)
                            if not updated:
                                raise ValueError('No managed PostgreSQL databases remain in this account.')
                            if scope != updated:
                                write(directory / 'config/servers.json', json.dumps(pg_servers(updated)), 0o440, 0, state['host_uid'])
                                run(['/usr/bin/podman', 'exec', name, '/venv/bin/python3', '/pgadmin4/setup.py',
                                     'load-servers', '/asdig-config/servers.json', '--user',
                                     'bootstrap-' + str(identifier) + '@manage.asdesk.web.id', '--replace'], timeout=60)
                                scope = updated
                            if not sso_verified:
                                import pgadmin_account_sso
                                run(['/usr/bin/podman', 'exec', name, '/venv/bin/python3', '-c',
                                     pgadmin_account_sso.connection_probe()], timeout=45)
                                print('pgAdmin account SSO verified; foreign database access rejected.', flush=True)
                                sso_verified = True
                    last_sync = time.monotonic()
                readiness(instance, state, engine, identifier)
                if engine == 'postgresql':
                    value = json.loads(ready.read_text())
                    value['upstream'] = 'http://unix:' + str(path) + ':'
                    write(ready, json.dumps(value), 0o640, grp.getgrnam('asdesk').gr_gid)
            else:
                ready.unlink(missing_ok=True)
                if time.monotonic() > deadline:
                    raise RuntimeError('Database tool readiness check failed.')
            time.sleep(5)
        raise RuntimeError('Database tool container exited.')
    finally:
        ready.unlink(missing_ok=True)
        try:
            subprocess.run(['/usr/bin/podman', 'stop', '-t', '10', name], capture_output=True, timeout=20)
            try:
                process.wait(timeout=15)
            except subprocess.TimeoutExpired:
                process.kill()
        finally:
            if engine == 'postgresql':
                try:
                    import pgadmin_account_sso
                    pgadmin_account_sso.deactivate(postgres, identifier, state)
                except Exception as error:
                    print('pgAdmin SSO cleanup requires review: ' + type(error).__name__, file=sys.stderr)


if __name__ == '__main__':
    def stop_workspace(signum, frame):
        raise SystemExit(0)
    signal.signal(signal.SIGTERM, stop_workspace)
    try:
        serve(sys.argv[1])
    except Exception as error:
        import traceback
        locations = ', '.join(Path(frame.filename).name + ':' + str(frame.lineno)
                              for frame in traceback.extract_tb(error.__traceback__)[-4:])
        print('Client tool setup stopped: ' + type(error).__name__ + ' at ' + locations, file=sys.stderr)
        sys.exit(1)
