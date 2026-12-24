"""Dedicated administrator database restores into new account-scoped destinations."""
import fcntl
import gzip
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tempfile
import zipfile

import agent
import backup_restore
import postgresql_manager
import mongodb_manager
from private_state import private_directory, read_json, write_json
import sql_manager
import sql_rules

STATE = agent.STATE / 'database-restores'
PANEL_UPLOADS = Path('/opt/asdig/desk/storage/app/database-restore-staging')
MAX_UPLOAD = 64 * 1024 * 1024
MAX_EXPANDED = 1024 * 1024 * 1024
TOKEN = re.compile(r'[a-f0-9]{32}')
BACKUP_ROOTS = {
    'mysql': agent.STATE / 'sql-manager',
}
BACKUP_NAMES = {
    'mysql': re.compile(r'[1-9][0-9]{0,17}'),
}
FORMATS = {
    'mysql': ('.sql', '.sql.gz', '.zip'),
}
ENV = {'PATH': '/usr/bin:/usr/sbin', 'LANG': 'C.UTF-8', 'HOME': '/nonexistent'}


def database_module(engine):
    if engine == 'postgresql':
        module = postgresql_manager
    elif engine == 'mongodb':
        module = mongodb_manager
    else:
        raise ValueError('Choose an installed database engine.')
    if not module.installed():
        raise ValueError(f'The paid {engine} module is not installed.')
    return module


def engine_formats(engine):
    if engine == 'mysql':
        return FORMATS['mysql']
    return database_module(engine).RESTORE_FORMATS


def database_backup_pattern(engine):
    return BACKUP_NAMES['mysql'] if engine == 'mysql' else database_module(engine).RESTORE_BACKUP_NAME


def write_result(directory, result):
    write_json(directory / 'status.json', result)


def copy_bounded(source, target, limit):
    size = 0
    while block := source.read(1024 * 1024):
        size += len(block)
        if size > limit:
            raise ValueError('The restore file exceeds the supported size.')
        target.write(block)
    if not size:
        raise ValueError('The restore file is empty.')
    target.seek(0)


def copy_upload(token, target):
    panel_uid = pwd.getpwnam('asdesk').pw_uid
    directory_fd = os.open(PANEL_UPLOADS, os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        info = os.fstat(directory_fd)
        if info.st_uid != panel_uid or stat.S_IMODE(info.st_mode) != 0o700:
            raise ValueError('The panel restore staging directory is unavailable.')
        descriptor = os.open(token, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory_fd)
        with os.fdopen(descriptor, 'rb') as source:
            info = os.fstat(source.fileno())
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != panel_uid or info.st_nlink != 1
                    or stat.S_IMODE(info.st_mode) != 0o600 or not 0 < info.st_size <= MAX_UPLOAD):
                raise ValueError('The staged upload is invalid.')
            copy_bounded(source, target, MAX_UPLOAD)
    finally:
        os.close(directory_fd)


def backup_file(engine, key):
    module = None if engine == 'mysql' else database_module(engine)
    root = BACKUP_ROOTS[engine] if engine == 'mysql' else module.RESTORE_BACKUP_ROOT
    pattern = BACKUP_NAMES[engine] if engine == 'mysql' else module.RESTORE_BACKUP_NAME
    if not isinstance(key, str) or not pattern.fullmatch(key):
        raise ValueError('Invalid server backup reference.')
    if engine == 'mysql':
        path = root / key / 'database.sql'
    else:
        path = root / key
    agent.trusted_chain(path)
    info = path.lstat()
    agent.root_owned(path, True)
    if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= MAX_EXPANDED:
        raise ValueError('The server backup is unavailable or exceeds the supported size.')
    return path, info


def signature(info):
    return [info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns]


def choices(engine):
    if not isinstance(engine, str) or not engine_formats(engine):
        raise ValueError('Choose a database engine.')
    root = BACKUP_ROOTS[engine] if engine == 'mysql' else database_module(engine).RESTORE_BACKUP_ROOT
    items = []
    if root.exists():
        agent.trusted_chain(root)
        agent.root_owned(root, True)
        for entry in root.iterdir():
            if not database_backup_pattern(engine).fullmatch(entry.name):
                continue
            try:
                path, info = backup_file(engine, entry.name)
            except (OSError, ValueError, agent.Refused):
                continue
            if engine == 'mysql':
                label = 'MariaDB backup #' + entry.name
            else:
                label = entry.name
            items.append({'key': entry.name, 'label': label, 'bytes': info.st_size, 'mtime': int(info.st_mtime)})
    items.sort(key=lambda item: (item['mtime'], item['key']), reverse=True)
    return {'backups': items[:200]}


def queue(request):
    engine = request.get('engine')
    token = request.get('token')
    name = request.get('filename')
    saved = request.get('server_backup')
    suffix = request.get('suffix')
    source = request.get('source_database', '')
    account_id = request.get('hosting_account_id')
    if (not isinstance(engine, str) or not engine_formats(engine)
            or not isinstance(token, str) or not TOKEN.fullmatch(token)
            or bool(saved) == bool(name)
            or (name and (not isinstance(name, str) or not 1 <= len(name) <= 255
                          or not name.lower().endswith(engine_formats(engine))))
            or not isinstance(suffix, str) or not re.fullmatch(r'[a-z][a-z0-9_]{0,31}', suffix)
            or type(account_id) is not int or not 1 <= account_id < 10**18
            or request.get('confirmation') != 'RESTORE'):
        raise ValueError('Invalid restore request or file format.')
    saved_identity = None
    if saved:
        path, info = backup_file(engine, saved)
        saved_identity = signature(info)
        name = path.name
        if engine == 'mongodb':
            source = saved.rsplit('-', 1)[0]
    if engine == 'mongodb' and (not isinstance(source, str) or not re.fullmatch(r'[a-zA-Z0-9_-]{1,63}', source)
                                or source.lower() in {'admin', 'local', 'config'}):
        raise ValueError('Enter the application database name stored in the MongoDB archive.')
    private_directory(STATE)
    directory = STATE / token
    directory.mkdir(mode=0o700)
    try:
        if not saved:
            with (directory / 'upload').open('xb') as output:
                os.fchmod(output.fileno(), 0o600)
                copy_upload(token, output)
        write_json(directory / 'request.json', {
            'actor': request['actor'], 'account': account_id, 'engine': engine,
            'filename': name.lower(), 'suffix': suffix, 'source': source if engine == 'mongodb' else '',
            'server_backup': saved, 'signature': saved_identity,
        })
        write_result(directory, {'state': 'queued', 'message': 'Restore queued.'})
        subprocess.run(['/usr/bin/systemd-run', '--quiet', '--unit=asdig-database-restore-' + token,
                        '--property=Type=exec', '--property=RuntimeMaxSec=1800',
                        '--property=UMask=0077', '--', '/usr/bin/python3', __file__, token],
                       check=True, capture_output=True, timeout=10)
    except Exception:
        for filename in ('upload', 'request.json', 'status.json'):
            (directory / filename).unlink(missing_ok=True)
        directory.rmdir()
        raise
    return {'job': token}


def status(request):
    token = request.get('token')
    if not isinstance(token, str) or not TOKEN.fullmatch(token):
        raise ValueError('Invalid restore reference.')
    directory = STATE / token
    metadata = read_json(directory / 'request.json')
    if metadata['actor'] != request['actor']:
        raise ValueError('Restore was not found.')
    state = read_json(directory / 'status.json')
    if state['state'] in ('queued', 'running'):
        unit = subprocess.run(['/usr/bin/systemctl', 'show', '--value', '-p', 'ActiveState',
                               'asdig-database-restore-' + token + '.service'],
                              capture_output=True, text=True, timeout=5)
        state = read_json(directory / 'status.json')
        if state['state'] in ('queued', 'running') and unit.stdout.strip() not in ('active', 'activating'):
            return {'state': 'failed', 'message': 'The restore worker stopped before verification. Review the destination before retrying.'}
    return state


def prepare_dump(engine, name, source, target):
    if name.endswith('.zip'):
        with zipfile.ZipFile(source) as archive:
            files = [member for member in archive.infolist() if not member.is_dir()]
            allowed = ('.sql',) if engine == 'mysql' else ('.sql', '.dump', '.backup')
            if (len(files) != 1 or files[0].flag_bits & 1
                    or not files[0].filename.lower().endswith(allowed)
                    or files[0].file_size > MAX_EXPANDED):
                raise ValueError('Use a ZIP containing exactly one unencrypted backup file.')
            with archive.open(files[0]) as member:
                copy_bounded(member, target, MAX_EXPANDED)
            return files[0].filename.lower()
    if name.endswith('.gz'):
        with gzip.GzipFile(fileobj=source) as member:
            copy_bounded(member, target, MAX_EXPANDED)
        return name[:-3]
    copy_bounded(source, target, MAX_EXPANDED)
    return name


def prepare_mysql(source, output):
    for _ in range(200):
        line = source.readline(16385)
        if not line or len(line) > 16384:
            break
        match = re.fullmatch(rb'-- Current Database: `([^`\r\n]{1,64})`\r?\n', line)
        if match:
            source.seek(0)
            backup_restore.prepare_database_dump(source, output, match.group(1).decode('utf-8'))
            return output
    source.seek(0)
    return source


def restore_mysql(owner, suffix, dump, directory):
    with tempfile.TemporaryFile(dir=directory) as prepared:
        stream = prepare_mysql(dump, prepared)
        result = backup_restore.import_new_database(
            agent, owner, suffix, 'uploaded SQL', stream, lambda _: None,
            lambda info: write_json(directory / 'engine.json', info),
            client_user='mysql',
        )
    try:
        sql_manager.Manager(agent, sql_rules).inventory()
    except (ValueError, OSError, RuntimeError, subprocess.SubprocessError):
        return f"Restored {result['tables']} tables into {result['database']}. The database list will refresh on its next inventory run."
    return f"Restored {result['tables']} tables into {result['database']}. Assign application access in Database Management."


def open_source(directory, request):
    if not request['server_backup']:
        return (directory / 'upload').open('rb')
    path, _ = backup_file(request['engine'], request['server_backup'])
    stream = os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb')
    info = os.fstat(stream.fileno())
    if not stat.S_ISREG(info.st_mode) or signature(info) != request['signature']:
        stream.close()
        raise ValueError('The server backup changed after it was selected.')
    return stream


def restore_managed_engine(engine, owner, name, suffix, dump, directory, source):
    descriptor = os.open('/run/asdesk-server-tools.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    with os.fdopen(descriptor, 'r+') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('Another database maintenance operation is running. Try again after it finishes.') from None
        return database_module(engine).restore_database(owner, name, suffix, dump, directory, source)


def work(token):
    directory = STATE / token
    request = read_json(directory / 'request.json')
    write_result(directory, {'state': 'running', 'message': 'Validating the backup and restoring into a new database…'})
    try:
        if agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(request['actor'])
                     + ' AND is_admin=1 AND is_active=1') != '1':
            raise ValueError('The initiating administrator is no longer active.')
        with agent.queue_lock('database restore', foreground=True) as acquired:
            if not acquired:
                raise ValueError('Another account or database operation is already running.')
            owner = sql_manager.Manager(agent, sql_rules).account(request['account'])
            engine = request['engine']
            suffix = request['suffix']
            name = sql_rules.resource(owner['username'], suffix)
            with open_source(directory, request) as source, tempfile.TemporaryFile(dir=directory) as dump:
                prepare_dump(engine, request['filename'], source, dump)
                if engine == 'mysql':
                    message = restore_mysql(owner, suffix, dump, directory)
                else:
                    message = restore_managed_engine(engine, owner, name, suffix, dump, directory, request['source'])
        write_result(directory, {'state': 'complete', 'message': message})
    except (ValueError, OSError, RuntimeError, EOFError, zipfile.BadZipFile, subprocess.SubprocessError, agent.Refused) as error:
        message = str(error) if isinstance(error, ValueError) else 'Restore failed. Check the file format, database service, and destination before retrying.'
        write_result(directory, {'state': 'failed', 'message': message})
    finally:
        (directory / 'upload').unlink(missing_ok=True)


if __name__ == '__main__':
    if len(sys.argv) != 2 or not TOKEN.fullmatch(sys.argv[1]):
        sys.exit(2)
    work(sys.argv[1])
