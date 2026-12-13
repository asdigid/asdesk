"""Manage local MongoDB with root-private credentials and scoped database identities."""
import fcntl
from contextlib import contextmanager
import gzip
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tempfile
import uuid

import agent

STATE = Path('/var/lib/asdesk-mongodb')
BACKUPS = agent.STATE / 'mongodb-backups'
CREDENTIALS = STATE / 'credentials.json'
SCRIPT = Path(__file__).with_suffix('.js')
OPERATIONS = {
    'connect', 'database-user-options', 'user-database-options', 'create-database', 'create-database-with-user', 'create-user', 'change-password', 'set-access',
    'revoke-access', 'delete-user', 'delete-database', 'backup', 'collections', 'documents',
}
SUFFIX = re.compile(r'[a-z][a-z0-9_]{0,31}')
TOKEN = re.compile(r'[a-f0-9]{32}')


def private_directory(path):
    agent.trusted_chain(path.parent)
    path.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(path, True)
    if not path.is_dir():
        raise ValueError('The MongoDB data directory is unavailable.')


def write_json(path, value):
    with tempfile.NamedTemporaryFile(mode='w', dir=path.parent, delete=False) as stream:
        temporary = Path(stream.name)
        try:
            json.dump(value, stream)
            stream.flush()
            os.fsync(stream.fileno())
            os.replace(temporary, path)
            descriptor = os.open(path.parent, os.O_DIRECTORY)
            try:
                os.fsync(descriptor)
            finally:
                os.close(descriptor)
        finally:
            temporary.unlink(missing_ok=True)


def read_json(path):
    agent.root_owned(path, True)
    return json.loads(path.read_text())


def shell(operation, credentials, **payload):
    agent.trusted_chain(SCRIPT)
    script = 'const input = ' + json.dumps(dict(payload, operation=operation, credentials=credentials)) + ';\n'
    with tempfile.TemporaryDirectory(prefix='asdig-mongosh-', dir='/run') as home:
        result = subprocess.run(
            ['/usr/bin/mongosh', '--nodb', '--quiet', '--norc', '--file', '/dev/stdin'],
            input=script + SCRIPT.read_text(), text=True, capture_output=True, timeout=18,
            env={**agent.ENV, 'HOME': home, 'MONGOSH_DISABLE_TELEMETRY': '1'},
        )
    for line in reversed(result.stdout.splitlines()):
        if line.startswith('ASDIG:'):
            value = json.loads(line.removeprefix('ASDIG:'))
            if 'error' in value:
                raise ValueError(value['error'])
            if result.returncode == 0:
                return value
    raise ValueError('MongoDB did not return a verified result.')


def inventory(request):
    if not CREDENTIALS.is_file():
        return {'configuration_required': True}
    try:
        rows = shell('inventory', read_json(CREDENTIALS), tab=request['tab'])['rows']
    except (OSError, ValueError, subprocess.SubprocessError):
        return {'read_error': 'Could not read MongoDB inventory. Verify the local service and worker credentials.'}
    filters = request.get('filters', {})
    if not isinstance(filters, dict):
        raise ValueError('Invalid MongoDB inventory filters.')
    search = request.get('search', '').casefold()
    account = filters.get('account')
    state = filters.get('state')
    rows = [row for row in rows if search in row['name'].casefold()
            and (not account or str(row.get('account_id')) == str(account))
            and (state != 'managed' or row.get('account_id'))
            and (state != 'observed' or not row.get('account_id'))]
    if state == 'missing':
        rows = []
    keys = {
        'owner': lambda row: row.get('account_id') or 0,
        'availability': lambda row: bool(row.get('account_id')),
        'access': lambda row: len(row['access']),
        'bytes_used': lambda row: row.get('bytes_used', 0),
    }
    rows.sort(key=lambda row: (row['name'].casefold(), row.get('auth_db', '')))
    key = keys.get(filters.get('sort'))
    if key:
        rows.sort(key=key, reverse=filters.get('direction') == 'desc')
    elif filters.get('direction') == 'desc':
        rows.reverse()
    selected = rows[:200]
    return {'rows': selected, 'limited': len(rows) > 200}


def password(value):
    if not isinstance(value, str) or not 12 <= len(value) <= 128 or re.search(r'[\x00-\x1f\x7f]', value):
        raise ValueError('Use a password of 12–128 characters without control characters.')
    return value


def resource_name(request, key, prefix):
    suffix = request.get(key)
    if not isinstance(suffix, str) or not SUFFIX.fullmatch(suffix):
        raise ValueError('Use a lowercase resource suffix beginning with a letter.')
    return prefix + suffix


def connect(request):
    username = request.get('username')
    if not isinstance(username, str) or not re.fullmatch(r'[A-Za-z][A-Za-z0-9_.-]{0,63}', username):
        raise ValueError('Enter the MongoDB administrator username.')
    admin = {'username': username, 'password': password(request.get('password'))}
    pending = STATE / 'credentials.pending'
    if CREDENTIALS.exists():
        service = read_json(CREDENTIALS)
    elif pending.exists():
        service = read_json(pending)
    else:
        service = {'username': 'asdig_manager_' + secrets.token_hex(8), 'password': secrets.token_urlsafe(36)}
        write_json(pending, service)
    shell('connect', admin, service=service)
    shell('verify', service)
    write_json(CREDENTIALS, service)
    pending.unlink(missing_ok=True)
    return {'message': 'MongoDB management connected.'}


def job_status(token):
    if not isinstance(token, str) or not TOKEN.fullmatch(token):
        raise ValueError('Invalid MongoDB job.')
    private_directory(STATE)
    result_path = STATE / (token + '.result')
    if result_path.exists():
        return read_json(result_path)
    if not (STATE / (token + '.request')).exists() and not result_path.exists():
        raise ValueError('MongoDB job was not found.')
    unit = subprocess.run(['/usr/bin/systemctl', 'show', f'asdig-mongodb-{token}.service',
                           '--property=ActiveState', '--value'], capture_output=True, text=True, timeout=5)
    if result_path.exists():
        return read_json(result_path)
    if unit.stdout.strip() in {'active', 'activating', 'deactivating'}:
        return {'pending': True}
    return {'failed': True, 'message': 'The MongoDB backup job ended without a result.'}


def dispatch(request, account_name):
    operation = request['operation'].removeprefix('mongodb-')
    if operation not in OPERATIONS:
        raise ValueError('Unknown MongoDB operation.')
    private_directory(STATE)
    if operation == 'connect':
        return connect(request)
    if not CREDENTIALS.is_file():
        raise ValueError('Connect MongoDB management before running this operation.')
    credentials = read_json(CREDENTIALS)
    account = request.get('hosting_account_id')
    prefix = account_name(account) + '_'
    payload = {'account': account, 'prefix': prefix}
    if request.get('_client_actor') is not None:
        payload['client_actor'] = request['_client_actor']
    if operation in {'database-user-options', 'create-database', 'create-database-with-user', 'set-access', 'revoke-access', 'delete-database', 'backup', 'collections', 'documents'}:
        payload['database'] = resource_name(request, 'database_suffix', prefix)
    if operation in {'user-database-options', 'create-user', 'change-password', 'set-access', 'revoke-access', 'delete-user'}:
        payload['user'] = resource_name(request, 'user_suffix', prefix)
    if operation in {'create-user', 'create-database-with-user', 'change-password'}:
        payload['password'] = password(request.get('password'))
    if operation == 'documents':
        collection = request.get('collection')
        if not isinstance(collection, str) or not 1 <= len(collection) <= 255 or '\x00' in collection:
            raise ValueError('Choose a MongoDB collection.')
        payload['collection'] = collection
    if operation.startswith('delete-') and request.get('confirmation') != 'DELETE':
        raise ValueError('Type DELETE to confirm.')
    if operation == 'set-access':
        profile = request.get('profile')
        if profile not in ('read', 'readWrite'):
            raise ValueError('Select Read only or Read and write.')
        payload['profile'] = profile
    if operation in {'backup', 'delete-database'}:
        phase = 'backup' if operation == 'backup' else 'prepare-delete'
        shell_payload = {key: value for key, value in payload.items() if key != 'client_actor'}
        payload['marker'] = shell(phase, credentials, **shell_payload)['marker']
        return queue_backup(operation, payload)
    payload.pop('client_actor', None)
    return shell(operation, credentials, **payload)


def queue_backup(operation, payload):
    token = uuid.uuid4().hex
    path = STATE / (token + '.request')
    write_json(path, dict(payload, operation=operation))
    try:
        subprocess.run(['/usr/bin/systemd-run', '--unit=asdig-mongodb-' + token,
                        '--property=Type=exec', '--property=RuntimeMaxSec=960',
                        '--', '/usr/bin/python3', __file__, token],
                       check=True, capture_output=True, timeout=8)
    except (OSError, subprocess.SubprocessError):
        path.unlink(missing_ok=True)
        raise
    return {'job': token, 'message': 'MongoDB backup started.'}


def backup(token, payload, credentials):
    database = payload['database']
    private_directory(BACKUPS)
    destination = BACKUPS / (database + '-' + token + '.archive.gz')
    with tempfile.TemporaryDirectory(prefix='.mongo-', dir=BACKUPS) as directory:
        temporary = Path(directory)
        archive = temporary / 'backup.archive.gz'
        config = temporary / 'tools.yml'
        uri = 'mongodb://' + credentials['username'] + '@127.0.0.1:27017/?authSource=admin'
        write_json(config, {'uri': uri, 'password': credentials['password']})
        commands = [
            ['/usr/bin/mongodump', '--db=' + database],
            ['/usr/bin/mongorestore', '--dryRun', '--nsInclude=' + database + '.*'],
        ]
        for command in commands:
            subprocess.run(command + ['--config=' + str(config), '--archive=' + str(archive), '--gzip'],
                           check=True, capture_output=True, timeout=420)
            if not archive.is_file() or archive.stat().st_size == 0:
                raise ValueError('MongoDB did not produce a usable backup archive.')
        with gzip.open(archive, 'rb') as compressed:
            while compressed.read(1024 * 1024):
                pass
        with archive.open('rb') as stream:
            os.fchmod(stream.fileno(), 0o600)
            os.fsync(stream.fileno())
        os.replace(archive, destination)
        fd = os.open(BACKUPS, os.O_DIRECTORY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)
    return destination


@contextmanager
def client_execution_lock(actor, account):
    if actor is None:
        yield
        return
    from database_scope import authorized_actor
    descriptor = os.open(agent.STATE / 'agent.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    try:
        fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if not authorized_actor(agent, actor, account, client_only=True):
            raise ValueError('The requesting client no longer has access to this account.')
        yield
    finally:
        os.close(descriptor)


def work(token):
    path = STATE / (token + '.request')
    payload = read_json(path)
    operation = payload.pop('operation')
    client_actor = payload.pop('client_actor', None)
    credentials = read_json(CREDENTIALS)
    try:
        if client_actor is not None:
            from database_scope import authorized_actor
            if not authorized_actor(agent, client_actor, payload['account'], client_only=True):
                raise ValueError('The requesting client no longer has access to this account.')
        destination = backup(token, payload, credentials)
        result = {'message': 'MongoDB backup verified.', 'backup': str(destination)}
        if operation == 'delete-database':
            fd = os.open('/run/asdesk-server-tools.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
            with os.fdopen(fd, 'r+') as lock:
                fcntl.flock(lock, fcntl.LOCK_EX)
                try:
                    with client_execution_lock(client_actor, payload['account']):
                        result.update(shell('finish-delete', credentials, **payload))
                except (OSError, ValueError, subprocess.SubprocessError):
                    result.update(failed=True, message='Backup saved. MongoDB deletion could not be confirmed. Refresh inventory before retrying.')
    except (EOFError, OSError, ValueError, subprocess.SubprocessError):
        result = {'failed': True, 'message': 'MongoDB backup verification failed. No database deletion was attempted.'}
    write_json(STATE / (token + '.result'), result)
    path.unlink(missing_ok=True)


if __name__ == '__main__' and len(sys.argv) == 2 and TOKEN.fullmatch(sys.argv[1]):
    work(sys.argv[1])
