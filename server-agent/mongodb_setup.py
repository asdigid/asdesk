"""Bootstrap a standalone local MongoDB service and verify authenticated access."""
import json
import os
from pathlib import Path
import pwd
import re
import shlex
import shutil
import socket
import stat
import subprocess
import sys
import tempfile
import time

import yaml

CONFIG = Path('/etc/mongod.conf')
UNIT = 'mongod.service'
SYSTEMCTL = '/usr/bin/systemctl'
MONGOD = '/usr/bin/mongod'
MONGOSH = '/usr/bin/mongosh'
CREDENTIALS = Path('/run/asdig-mongodb-setup')


def command(*args, **kwargs):
    return subprocess.run(args, check=True, timeout=kwargs.pop('timeout', 15), **kwargs)


def property_value(name):
    return command(SYSTEMCTL, 'show', '--value', '--property=' + name, UNIT, capture_output=True, text=True).stdout.strip()


def trusted_file(path):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise ValueError(f'Review the ownership and permissions of {path} before continuing.')
    return info


def check_service(states):
    state = property_value('ActiveState')
    if property_value('LoadState') != 'loaded' or state not in states:
        raise ValueError('MongoDB must be installed and in a stable service state before finishing setup.')
    if property_value('DropInPaths') or property_value('FragmentPath') != '/usr/lib/systemd/system/mongod.service':
        raise ValueError('MongoDB uses a custom service unit. Review it on the server before setup.')
    trusted_file(Path('/usr/lib/systemd/system/mongod.service'))
    if property_value('User') != 'mongod' or property_value('Group') != 'mongod':
        raise ValueError('MongoDB uses a custom service account.')
    if not re.search(r'argv\[\]=/usr/bin/mongod (?:\$OPTIONS|(?:-f|--config) /etc/mongod\.conf) ;', property_value('ExecStart')):
        raise ValueError('MongoDB uses a custom startup command.')
    options = [part for part in shlex.split(property_value('Environment')) if part.startswith('OPTIONS=')]
    if options not in ([], ['OPTIONS=-f /etc/mongod.conf']):
        raise ValueError('MongoDB uses custom startup options.')
    environment = property_value('EnvironmentFiles')
    if environment not in ('', '/etc/sysconfig/mongod (ignore_errors=yes)'):
        raise ValueError('MongoDB uses a custom service environment file.')
    envfile = Path('/etc/sysconfig/mongod')
    if environment and (envfile.exists() or envfile.is_symlink()):
        trusted_file(envfile)
        for line in envfile.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith('#'):
                continue
            if shlex.split(line) != ['OPTIONS=-f /etc/mongod.conf']:
                raise ValueError('MongoDB uses custom startup options in /etc/sysconfig/mongod.')
            options = ['OPTIONS=-f /etc/mongod.conf']
    if '$OPTIONS' in property_value('ExecStart') and not options:
        raise ValueError('The MongoDB service does not specify its configuration file.')
    return state


def secured_config(original):
    config = yaml.safe_load(original)
    if not isinstance(config, dict) or set(config) - {'storage', 'systemLog', 'net', 'processManagement', 'security', 'setParameter'}:
        raise ValueError('Only the packaged standalone MongoDB configuration can be set up from the panel.')
    for key in ('storage', 'systemLog', 'net', 'processManagement', 'security', 'setParameter'):
        config.setdefault(key, {})
        if not isinstance(config[key], dict):
            raise ValueError('Review the MongoDB configuration before continuing.')
    net = config['net']
    security = config['security']
    if (config['storage'].get('dbPath') != '/var/lib/mongo'
            or config['processManagement'].get('fork', False)
            or net.get('bindIp', '127.0.0.1') != '127.0.0.1'
            or net.get('port', 27017) != 27017
            or set(net) - {'bindIp', 'port', 'unixDomainSocket'}
            or set(security) - {'authorization'}
            or set(config['setParameter']) - {'enableLocalhostAuthBypass'}):
        raise ValueError('MongoDB has custom storage, networking, or security settings. Review them on the server.')
    data = Path('/var/lib/mongo')
    if data.resolve() != data or not data.is_dir() or data.stat().st_uid != pwd.getpwnam('mongod').pw_uid:
        raise ValueError('Review /var/lib/mongo and its ownership before continuing.')
    net['bindIp'] = '127.0.0.1'
    security['authorization'] = 'enabled'
    config['setParameter']['enableLocalhostAuthBypass'] = False
    return config


def write_config(path, config, group=0, mode=0o600):
    with path.open('xb') as stream:
        os.fchown(stream.fileno(), 0, group)
        os.fchmod(stream.fileno(), mode)
        stream.write(config)


def shell(credentials, create=False):
    script = """
const credentials = %s;
const create = %s;
try {
    const endpoint = 'mongodb://127.0.0.1:27017/?directConnection=true&serverSelectionTimeoutMS=1000';
    const admin = new Mongo(endpoint).getDB('admin');
    try { admin.auth(credentials.username, credentials.password); } catch (_) {}
    const identity = () => admin.runCommand({connectionStatus: 1}).authInfo;
    if (!identity().authenticatedUsers.some(user => user.user === credentials.username && user.db === 'admin')) {
        if (!create) quit(11);
        admin.runCommand({createUser: credentials.username, pwd: credentials.password,
                          roles: [{role: 'userAdminAnyDatabase', db: 'admin'}]});
        admin.auth(credentials.username, credentials.password);
    }
    const info = identity();
    if (!info.authenticatedUsers.some(user => user.user === credentials.username && user.db === 'admin')
        || !info.authenticatedUserRoles.some(role => role.db === 'admin' &&
            ['root', 'userAdminAnyDatabase'].includes(role.role))) quit(11);
    const anonymous = new Mongo(endpoint).getDB('admin');
    let denied = false;
    try {
        denied = anonymous.runCommand({listDatabases: 1, authorizedDatabases: false}).code === 13;
    } catch (error) { denied = error.code === 13; }
    quit(denied ? 0 : 12);
} catch (error) {
    quit(13);
}
""" % (json.dumps(credentials), 'true' if create else 'false')
    # mongosh input and exceptions may contain credentials. Keep both out of the journal.
    with tempfile.TemporaryDirectory(prefix='asdig-mongosh-', dir='/run') as home:
        result = subprocess.run(
            [MONGOSH, '--nodb', '--quiet', '--norc', '--file', '/dev/stdin'],
            input=script, text=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=20,
            env={**os.environ, 'HOME': home, 'MONGOSH_DISABLE_TELEMETRY': '1'},
        )
    return result.returncode


def bootstrap(config_path, credentials):
    command('/usr/sbin/ip', 'link', 'set', 'lo', 'up')
    daemon = subprocess.Popen(
        [MONGOD, '--config', config_path, '--nounixsocket'],
        user='mongod', group='mongod', extra_groups=[],
        env={**os.environ, 'MONGODB_CONFIG_OVERRIDE_NOFORK': '1'},
    )
    try:
        for _ in range(15):
            if daemon.poll() is not None:
                raise ValueError('The isolated MongoDB instance could not start. Review the MongoDB service log.')
            try:
                with socket.create_connection(('127.0.0.1', 27017), timeout=1):
                    break
            except OSError:
                time.sleep(1)
        else:
            raise ValueError('The isolated MongoDB instance did not become ready.')
        if shell(credentials, create=True) != 0:
            raise ValueError('Could not create or verify the MongoDB administrator. If users already exist, use an existing administrator account.')
    finally:
        if daemon.poll() is None:
            daemon.terminate()
            try:
                daemon.wait(timeout=35)
            except subprocess.TimeoutExpired:
                daemon.kill()
                daemon.wait(timeout=5)
                raise ValueError('The isolated MongoDB instance did not shut down cleanly.') from None


def enable_verified_service():
    print('Authenticated access verified. Enabling MongoDB at boot…', flush=True)
    command(SYSTEMCTL, 'enable', UNIT)
    if property_value('ActiveState') != 'active' or property_value('UnitFileState') != 'enabled':
        raise ValueError('MongoDB did not reach the running and enabled state.')
    print('MongoDB is running and enabled at boot.', flush=True)


def setup(credentials):
    stopped = {'inactive', 'failed'}
    state = check_service(stopped | {'active'})
    original_info = trusted_file(CONFIG)
    original = CONFIG.read_bytes()
    config = secured_config(original)
    if state == 'active':
        current = yaml.safe_load(original)
        if (current.get('security', {}).get('authorization') != 'enabled'
                or current.get('setParameter', {}).get('enableLocalhostAuthBypass') is not False):
            raise ValueError('Stop MongoDB in Service Manager before enabling authorization and creating the first administrator.')
        print('Verifying the running MongoDB service…', flush=True)
        if shell(credentials) != 0:
            raise ValueError('MongoDB did not pass authenticated and anonymous-access checks. Use the existing MongoDB administrator credentials.')
        check_service({'active'})
        if CONFIG.read_bytes() != original:
            raise ValueError('MongoDB configuration changed during verification. Review it and retry.')
        enable_verified_service()
        return

    if property_value('UnitFileState') == 'enabled':
        command(SYSTEMCTL, 'disable', UNIT)
    mongo_group = pwd.getpwnam('mongod').pw_gid

    with tempfile.TemporaryDirectory(prefix='.asdig-mongod-', dir=CONFIG.parent) as folder:
        work = Path(folder)
        os.chown(work, 0, mongo_group)
        work.chmod(0o750)
        bootstrap_file = work / 'bootstrap.conf'
        config['setParameter']['enableLocalhostAuthBypass'] = True
        write_config(bootstrap_file, yaml.safe_dump(config).encode(), mongo_group, 0o640)
        print('Creating or verifying the administrator in an isolated MongoDB instance…', flush=True)
        command('/usr/bin/unshare', '--net', '--', '/usr/bin/python3', __file__, 'bootstrap', str(bootstrap_file),
                input=json.dumps(credentials), text=True, timeout=120)

        if CONFIG.read_bytes() != original:
            raise ValueError('MongoDB configuration changed during setup. Review it and retry.')
        check_service(stopped)
        with tempfile.NamedTemporaryFile(prefix='mongod.conf.asdig-backup-', dir='/etc', delete=False) as backup:
            backup.write(original)
        config['setParameter']['enableLocalhostAuthBypass'] = False
        final_file = work / 'mongod.conf'
        write_config(final_file, yaml.safe_dump(config).encode(), original_info.st_gid, stat.S_IMODE(original_info.st_mode))
        os.replace(final_file, CONFIG)
        try:
            restorecon = shutil.which('restorecon')
            if restorecon:
                command(restorecon, str(CONFIG))
            print('Starting MongoDB with local-only authenticated access…', flush=True)
            command(SYSTEMCTL, 'start', UNIT, timeout=90)
            for attempt in range(5):
                probe = shell(credentials)
                if probe == 0:
                    break
                if attempt < 4:
                    time.sleep(2)
            else:
                raise ValueError(f'MongoDB access verification failed (probe exit {probe}).')
        except (OSError, ValueError, subprocess.SubprocessError):
            command(SYSTEMCTL, 'stop', UNIT, timeout=45)
            rollback = work / 'rollback.conf'
            write_config(rollback, original, original_info.st_gid, stat.S_IMODE(original_info.st_mode))
            os.replace(rollback, CONFIG)
            if restorecon:
                command(restorecon, str(CONFIG))
            raise
        enable_verified_service()


def take_credentials(value):
    path = Path(value)
    if path.parent != CREDENTIALS or not re.fullmatch(r'[a-f0-9]{32}\.json', path.name):
        raise ValueError('Invalid MongoDB setup credential path.')
    if trusted_file(path).st_mode & 0o077:
        raise ValueError('The MongoDB setup credentials are not private.')
    with path.open('rb') as stream:
        path.unlink()
        return json.load(stream)


if __name__ == '__main__':
    try:
        if len(sys.argv) == 3 and sys.argv[1] == 'bootstrap':
            bootstrap(sys.argv[2], json.load(sys.stdin))
        elif len(sys.argv) == 2:
            setup(take_credentials(sys.argv[1]))
        else:
            raise ValueError('Invalid MongoDB setup request.')
    except (ValueError, OSError, subprocess.SubprocessError, yaml.YAMLError) as error:
        if isinstance(error, yaml.YAMLError):
            sys.exit('The MongoDB configuration could not be parsed.')
        sys.exit(str(error))
