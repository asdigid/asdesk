#!/usr/bin/python3
"""Inspect and register a verified ASDIG account backup on another ASDIG host."""
import argparse
import fcntl
import grp
import hashlib
import io
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile


LEGACY_EXPORT = Path('/var/lib/asdesk-backups')
BACKUP_CONFIG = Path('/etc/asdesk-agent/backups.json')
BACKUP_ROOT = re.compile(r'/(?:backup|mnt|srv/backups|var/backups/asdesk|var/lib/asdesk-backups)(?:/[A-Za-z0-9_-]+)*\Z')
STATE = Path('/var/lib/asdesk-agent')
MARIADB = '/usr/bin/mariadb'
DB_CONFIG = Path('/root/asdesk/database.cnf')
ROOT = 'asdig-account'
MANIFEST = f'{ROOT}/manifest.json'
MAX_METADATA = 1024 * 1024
MAX_COMPONENTS = 4096
MAX_BYTES = 512 * 1024**3
HASH = re.compile(r'[0-9a-f]{64}')
NAME = re.compile(r'[a-zA-Z0-9][a-zA-Z0-9_.@+-]{0,254}')
ACCOUNT_NAME = re.compile(r'[a-z][a-z0-9_]{0,15}')
DOMAIN = re.compile(r'[a-z0-9][a-z0-9.-]{0,252}')
THRESHOLD = 64 * 1024**2


class MigrationError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise MigrationError(message)


def positive_id(value):
    try:
        number = int(value)
    except ValueError as error:
        raise argparse.ArgumentTypeError('Expected a positive numeric ID.') from error
    if not 0 < number <= 2**63 - 1:
        raise argparse.ArgumentTypeError('Expected a positive numeric ID.')
    return number


def trusted(path, *, private=False, file=False):
    require(path.is_absolute() and '..' not in path.parts, 'Use an absolute path without parent traversal.')
    for item in [*reversed(path.parents), path]:
        info = item.lstat()
        require(info.st_uid == 0 and not info.st_mode & 0o022 and not stat.S_ISLNK(info.st_mode),
                f'Unsafe ownership or permissions: {item}')
        if item != path or not file:
            require(stat.S_ISDIR(info.st_mode), f'Not a directory: {item}')
        else:
            require(stat.S_ISREG(info.st_mode), f'Not a regular file: {item}')
    if private:
        require(not path.lstat().st_mode & 0o077, f'Private permissions required: {path}')


def sql_value(value):
    return "CONVERT(0x" + value.encode('utf-8').hex() + " USING utf8mb4) COLLATE utf8mb4_bin"


def sql(query):
    result = subprocess.run(
        [MARIADB, f'--defaults-extra-file={DB_CONFIG}', '--batch', '--raw',
         '--skip-column-names', 'asdesk_panel'],
        input=query, text=True, capture_output=True, timeout=30, check=False,
    )
    if result.returncode != 0:
        descriptor, diagnostic = tempfile.mkstemp(prefix='asdig-migration-db-', suffix='.log', dir='/root')
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(result.stderr or 'MariaDB returned no diagnostic output.')
        raise MigrationError('Could not query the ASDIG panel database. Root diagnostic: ' + diagnostic)
    return result.stdout.strip()


def hash_file(file):
    result = hashlib.sha256()
    for block in iter(lambda: file.read(1024 * 1024), b''):
        result.update(block)
    return result.hexdigest()


def export_directory():
    if not BACKUP_CONFIG.exists() and not BACKUP_CONFIG.is_symlink():
        root = Path('/backup')
    else:
        trusted(BACKUP_CONFIG, private=True, file=True)
        settings = json.loads(BACKUP_CONFIG.read_text())
        root_value = settings.get('local_directory') if isinstance(settings, dict) else None
        require(isinstance(root_value, str) and BACKUP_ROOT.fullmatch(root_value),
                'The configured backup directory requires administrator review.')
        root = Path(root_value)
    trusted(root)
    return root


def verified_source_archive(operation, username, root):
    receipt_path = STATE / 'operations' / str(operation) / 'backup-result.json'
    trusted(receipt_path, private=True, file=True)
    require(sql(f"SELECT COUNT(*) FROM account_operations WHERE id={operation} AND action='backup' AND status='succeeded';") == '1',
            'Choose a completed native account backup.')
    data = json.loads(receipt_path.read_text())
    saved_path = data.get('archive_path')
    archive = Path(saved_path) if isinstance(saved_path, str) else LEGACY_EXPORT / f'{operation}.tar.gz'
    require(archive.is_absolute() and '..' not in archive.parts, 'The source backup path requires administrator review.')
    for directory in reversed(archive.parents):
        info = directory.lstat()
        require(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o022,
                f'Unsafe source backup directory: {directory}')
    info = archive.lstat()
    require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and not info.st_mode & 0o027,
            'The source backup archive ownership or permissions require administrator review.')
    require(str(archive).startswith(str(root) + '/') or archive == LEGACY_EXPORT / f'{operation}.tar.gz',
            'The source backup is outside the configured backup directory.')
    with archive.open('rb') as source:
        digest = hash_file(source)
    require(archive.stat().st_size == data.get('bytes') and digest == data.get('sha256'),
            'The source backup no longer matches its verification receipt.')
    return archive, digest, data['bytes']


def metadata(archive, member):
    require(member.isfile() and member.size <= MAX_METADATA, 'Invalid archive metadata size.')
    with archive.extractfile(member) as stream:
        result = json.load(stream)
    require(isinstance(result, dict), 'Invalid archive metadata.')
    return result


def inventory(archive):
    members = {}
    declared_size = 0
    for member in archive:
        require(len(members) < MAX_COMPONENTS + 2 and member.name not in members, 'Invalid or duplicate archive entries.')
        require(member.name == ROOT and member.isdir() or
                member.name.startswith(ROOT + '/') and
                NAME.fullmatch(member.name[len(ROOT) + 1:]) and member.isfile(),
                'The account backup contains an unexpected path or type.')
        declared_size += member.size
        require(declared_size <= MAX_BYTES, 'The backup exceeds the supported size limit.')
        members[member.name] = member

    require(MANIFEST in members, 'The ASDIG backup manifest is missing.')
    manifest = metadata(archive, members[MANIFEST])
    require(manifest.get('format') == 'asdig-account-backup' and manifest.get('version') == 1
            and isinstance(manifest.get('username'), str) and ACCOUNT_NAME.fullmatch(manifest['username'])
            and type(manifest.get('operation_id')) is int and manifest['operation_id'] > 0,
            'Unsupported ASDIG account backup format or identity.')
    files = manifest.get('files')
    require(isinstance(files, dict) and {'home.tar.gz', 'account.json'} <= files.keys(),
            'The backup component inventory is incomplete.')
    require(set(members) == {ROOT, MANIFEST} | {f'{ROOT}/{name}' for name in files},
            'The manifest does not match the archive.')
    size = 0
    for name, detail in files.items():
        member = members[f'{ROOT}/{name}']
        require(isinstance(detail, dict) and type(detail.get('bytes')) is int and
                detail['bytes'] == member.size and isinstance(detail.get('sha256'), str) and
                HASH.fullmatch(detail['sha256']), 'Invalid component size or checksum.')
        size += member.size
    require(size <= MAX_BYTES, 'The backup exceeds the supported size limit.')

    with archive.extractfile(members[f'{ROOT}/account.json']) as stream:
        require(members[f'{ROOT}/account.json'].size <= MAX_METADATA, 'Account metadata exceeds the limit.')
        raw = stream.read()
    require(hashlib.sha256(raw).hexdigest() == files['account.json']['sha256'], 'Account metadata checksum differs.')
    account_record = json.loads(raw)
    require(isinstance(account_record, dict), 'Invalid account metadata.')
    account = account_record.get('account')
    require(isinstance(account, dict) and account.get('username') == manifest['username']
            and isinstance(account.get('primary_domain'), str) and DOMAIN.fullmatch(account['primary_domain'])
            and isinstance(account.get('php_version'), str), 'Invalid account metadata.')
    return manifest, account, members, size


def destination(account_id, source):
    raw = sql(f"""SELECT JSON_OBJECT('username', username, 'domain', primary_domain,
        'php_version', php_version, 'status', status) FROM hosting_accounts WHERE id = {account_id};""")
    require(raw, 'Create or select the destination hosting account first.')
    target = json.loads(raw)
    require(target['username'] == source['username'] and target['domain'] == source['primary_domain'],
            'The destination account must match the backup username and primary domain.')
    require(target['status'] in ('active', 'ssl_pending', 'suspended'),
            'The destination account must finish provisioning before migration.')
    require(target['php_version'] == source['php_version'], 'The source and destination PHP versions differ.')
    try:
        pwd.getpwnam(target['username'])
    except KeyError as error:
        raise MigrationError('The destination Linux account is missing.') from error
    busy = sql(f"""SELECT COUNT(*) FROM account_operations
        WHERE hosting_account_id = {account_id} AND status IN ('queued', 'running');""")
    require(busy == '0', 'Wait for pending operations on the destination account.')
    return target


def tar_entry(name, size=0, kind=tarfile.REGTYPE):
    entry = tarfile.TarInfo(name)
    entry.size = size
    entry.type = kind
    entry.mode = 0o700 if entry.isdir() else 0o600
    return entry


class HashingReader:
    def __init__(self, source):
        self.source = source
        self.digest = hashlib.sha256()

    def read(self, size):
        data = self.source.read(size)
        self.digest.update(data)
        return data


def rewrite_archive(archive, manifest, members, operation, output_path):
    rewritten_manifest = dict(manifest, operation_id=operation)
    encoded = json.dumps(rewritten_manifest, ensure_ascii=False).encode()
    require(len(encoded) <= MAX_METADATA, 'The rewritten backup manifest is too large.')
    with tarfile.open(output_path, 'w:gz', compresslevel=3) as output:
        output.addfile(tar_entry(ROOT, kind=tarfile.DIRTYPE))
        for name, member in members.items():
            if name in (ROOT, MANIFEST):
                continue
            with archive.extractfile(member) as source:
                reader = HashingReader(source)
                output.addfile(tar_entry(name, member.size), reader)
                expected = manifest['files'][name[len(ROOT) + 1:]]['sha256']
                require(reader.digest.hexdigest() == expected, f'Component checksum differs: {name}.')
        output.addfile(tar_entry(MANIFEST, len(encoded)), io.BytesIO(encoded))
    return rewritten_manifest


def origin_receipt(operation):
    archive, digest, size = verified_source_archive(operation, '', export_directory())
    return {'archive': str(archive), 'sha256': digest, 'bytes': size}


def stage(archive, manifest, members, source_digest, account_id, actor_id, export):
    require(sql(f'SELECT COUNT(*) FROM users WHERE id = {actor_id} AND is_admin = 1 AND is_active = 1;') == '1',
            'The requested administrator ID is invalid or inactive.')
    existing = sql(f"""SELECT id FROM account_operations WHERE hosting_account_id = {account_id}
        AND action = 'backup' AND status = 'succeeded'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.asdig_migration.sha256')) = {sql_value(source_digest)}
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.backup_deletion.local_deleted')), 'false') = 'false'
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.backup_deletion.pending_operation_id')), '0') = '0'
        ORDER BY id DESC LIMIT 1;""")
    if existing and (export / 'user' / manifest['username'] / 'manual' / f'{existing}.tar.gz').is_file():
        return int(existing)

    details = json.dumps({'asdig_migration': {'source_operation_id': manifest['operation_id'], 'sha256': source_digest}})
    username = sql_value(manifest['username'])
    operation = positive_id(sql(f"""INSERT INTO account_operations
        (hosting_account_id, account_username, action, payload, status, stage, message, requested_by, started_at, created_at, updated_at)
        SELECT id, username, 'backup', {sql_value(details)}, 'failed', 'migration_import',
            'Migration staging did not complete.', {actor_id}, NOW(), NOW(), NOW()
        FROM hosting_accounts WHERE id = {account_id} AND username = {username}
            AND status IN ('active', 'ssl_pending', 'suspended');
        SELECT LAST_INSERT_ID();"""))
    operations = STATE / 'operations'
    trusted(operations)
    operation_directory = operations / str(operation)
    folder = export / 'user' / manifest['username'] / 'manual'
    target = folder / f'{operation}.tar.gz'
    require(not operation_directory.exists() and not target.exists(), 'The destination backup ID is already occupied.')
    temporary = None
    created_directory = False
    published = False
    try:
        group = grp.getgrnam('asdesk').gr_gid
        for folder_part in (export / 'user', export / 'user' / manifest['username'], folder):
            if not folder_part.exists() and not folder_part.is_symlink():
                folder_part.mkdir(mode=0o750)
            trusted(folder_part)
            os.chown(folder_part, 0, group)
            os.chmod(folder_part, 0o750)
            trusted(folder_part)
        descriptor, temporary = tempfile.mkstemp(dir=folder, prefix='.asdig-migration-')
        os.close(descriptor)
        normalized = rewrite_archive(archive, manifest, members, operation, temporary)
        with open(temporary, 'rb') as data:
            digest = hash_file(data)
            size = os.fstat(data.fileno()).st_size
            os.fsync(data.fileno())
        operation_directory.mkdir(mode=0o700)
        created_directory = True
        username_value = manifest['username']
        receipt = {'bytes': size, 'sha256': digest,
                   'filename': f'{operation}.tar.gz',
                   'archive_path': str(target), 'storage': 'user_manual', 'manifest': normalized}
        with (operation_directory / 'backup-result.json').open('x') as stream:
            json.dump(receipt, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.chown(temporary, pwd.getpwnam(username_value).pw_uid, group)
        os.chmod(temporary, 0o640)
        subprocess.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r--', temporary], check=True)
        subprocess.run(['/usr/bin/setfacl', '-m', 'u:apache:r--', temporary], check=True)
        os.link(temporary, target)
        published = True
    except Exception:
        if published:
            target.unlink()
        if created_directory:
            (operation_directory / 'backup-result.json').unlink(missing_ok=True)
            operation_directory.rmdir()
        raise
    finally:
        if temporary:
            Path(temporary).unlink(missing_ok=True)

    # After publication, retain the verified artifacts even if the final SQL
    # connection fails. The row remains unavailable to Restore Backup unless
    # the update committed.
    backup_storage = json.dumps({'archive_path': str(target), 'storage': 'user_manual'})
    require(sql(f"""UPDATE account_operations SET payload=JSON_SET(COALESCE(payload, JSON_OBJECT()),
        '$.backup_storage', JSON_EXTRACT({sql_value(backup_storage)}, '$')),
        status='succeeded', stage='complete',
        message='Verified ASDIG migration backup registered. Review before restoring.',
        finished_at=NOW(), updated_at=NOW() WHERE id={operation} AND status='failed';
        SELECT ROW_COUNT();""") == '1', 'Backup files were staged but registration did not finish.')
    return operation


def run(args):
    require(os.geteuid() == 0, 'Run this command as root on an ASDIG server.')
    os.umask(0o077)
    trusted(DB_CONFIG, private=True, file=True)
    if args.command == 'source':
        return origin_receipt(args.backup_id)

    require(HASH.fullmatch(args.sha256), 'Enter the SHA-256 digest from the source server.')
    path = Path(args.archive)
    trusted(path, private=True, file=True)
    export = export_directory()
    with path.open('rb') as source:
        require(0 < os.fstat(source.fileno()).st_size <= MAX_BYTES, 'Invalid backup archive size.')
        require(hash_file(source) == args.sha256, 'The archive does not match the source SHA-256 digest.')
        source.seek(0)
        with tarfile.open(fileobj=source, mode='r:gz') as archive:
            manifest, account, members, size = inventory(archive)
            target = destination(args.account_id, account)
            require(shutil.disk_usage(export).free >= size + THRESHOLD, 'Insufficient free space to stage the backup.')
            report = {'account': target['username'], 'domain': target['domain'],
                      'php_version': target['php_version'], 'destination_account_id': args.account_id,
                      'source_backup_id': manifest['operation_id'], 'components': list(manifest['files'])}
            if args.command == 'stage':
                trusted(STATE)
                lock = os.open(STATE / 'asdig-migration.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
                with os.fdopen(lock, 'r+') as handle:
                    fcntl.flock(handle, fcntl.LOCK_EX)
                    destination(args.account_id, account)
                    report['destination_backup_id'] = stage(
                        archive, manifest, members, args.sha256, args.account_id, args.admin_id, export,
                    )
            return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('source').add_argument('backup_id', type=positive_id)
    for name in ('preflight', 'stage'):
        command = commands.add_parser(name)
        command.add_argument('--archive', required=True)
        command.add_argument('--sha256', required=True)
        command.add_argument('--account-id', required=True, type=positive_id)
        if name == 'stage':
            command.add_argument('--admin-id', required=True, type=positive_id)
    try:
        print(json.dumps(run(parser.parse_args()), indent=2))
    except (MigrationError, argparse.ArgumentTypeError, OSError, ValueError,
            tarfile.TarError, subprocess.TimeoutExpired) as error:
        print(f'Migration stopped: {error}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
