"""Resolve and publish quota-accounted per-account backup archives."""
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import secrets

LEGACY = Path('/var/lib/asdesk-backups')
DELETED_ACCOUNTS = Path('/backup/deleted-account')
ALLOWED_ROOT = re.compile(r'/(?:backup|mnt|srv/backups|var/backups/asdesk|var/lib/asdesk-backups)(?:/[A-Za-z0-9_-]+)*\Z')
ACCOUNT = re.compile(r'[a-z][a-z0-9_]{2,15}\Z')


def archive_folder(username, storage_class):
    if storage_class == 'admin_manual':
        return Path('admin') / username
    if storage_class in ('user_manual', 'user_scheduled'):
        return Path('user') / username / storage_class.removeprefix('user_')
    raise ValueError('Invalid backup storage class.')


def valid_filename(filename, username, operation_id):
    return filename == f'{operation_id}.tar.gz' or re.fullmatch(
        rf'asdesk-{re.escape(username)}-[0-9]{{8}}-[0-9]{{6}}Z-{operation_id}\.tar\.gz', filename
    ) is not None


def target_path(settings, username, operation_id, storage_class, filename=None):
    if not ACCOUNT.fullmatch(username) or type(operation_id) is not int or operation_id < 1:
        raise ValueError('Invalid account backup identity.')
    root = settings.get('local_directory')
    if not isinstance(root, str) or not ALLOWED_ROOT.fullmatch(root):
        raise ValueError('The configured backup path requires administrator review.')
    filename = f'{operation_id}.tar.gz' if filename is None else filename
    if not valid_filename(filename, username, operation_id):
        raise ValueError('Invalid account backup filename.')
    return Path(root) / archive_folder(username, storage_class) / filename


def publish(agent, settings, username, operation_id, source, storage_class, filename):
    target = target_path(settings, username, operation_id, storage_class, filename)
    base = Path(settings['local_directory'])
    agent.trusted_chain(base)
    if not base.is_dir():
        raise ValueError('The configured backup folder must be a trusted administrator-owned directory.')
    owner = 0
    group = grp.getgrnam('asdesk').gr_gid
    if storage_class != 'admin_manual':
        user = pwd.getpwnam(username)
        owner = user.pw_uid
        home = Path(user.pw_dir)
        if home != Path('/home') / username or not home.is_dir() or home.is_symlink():
            raise ValueError('The account home directory requires administrator review.')
        if os.stat(base).st_dev != os.stat(home).st_dev:
            raise ValueError('The configured backup folder must be on the same quota-enabled filesystem as the account home.')
        quota_module_path = Path(__file__).with_name('disk_quota.py')
        if quota_module_path.exists():
            quota_spec = importlib.util.spec_from_file_location('asdig_account_backup_quota', quota_module_path)
            quota_module = importlib.util.module_from_spec(quota_spec)
            quota_spec.loader.exec_module(quota_module)
            quota_selection = quota_module.target(agent)
            if quota_selection is not None:
                quota_target, _ = quota_selection
                if os.stat(quota_target['mount']).st_dev != os.stat(base).st_dev:
                    raise ValueError('The configured backup folder is outside the filesystem selected for account quotas.')

    agent.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r-x', str(base)])
    agent.run(['/usr/bin/setfacl', '-m', 'u:apache:--x', str(base)])
    folder = base
    for segment in archive_folder(username, storage_class).parts:
        folder /= segment
        try:
            folder.mkdir(mode=0o750)
        except FileExistsError:
            pass
        else:
            os.chown(folder, 0, group)
            os.chmod(folder, 0o750)
        agent.trusted_chain(folder)
        info = folder.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_gid != group or stat.S_IMODE(info.st_mode) != 0o750:
            raise ValueError('The backup folder ownership or permissions require administrator review.')
        if info.st_dev != base.stat().st_dev:
            raise ValueError('The backup folder crosses a filesystem boundary.')
        agent.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r-x', str(folder)])
        agent.run(['/usr/bin/setfacl', '-m', 'u:apache:--x', str(folder)])

    temporary = folder / ('.' + str(operation_id) + '.' + secrets.token_hex(12) + '.partial')
    try:
        with temporary.open('xb') as output, source.open('rb') as input_stream:
            os.fchmod(output.fileno(), 0o600)
            shutil.copyfileobj(input_stream, output)
            output.flush()
            os.fsync(output.fileno())
        if target.exists() or target.is_symlink():
            raise ValueError('An archive already exists for this backup operation.')
        os.chown(temporary, owner, group)
        os.chmod(temporary, 0o640)
        agent.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r--', str(temporary)])
        agent.run(['/usr/bin/setfacl', '-m', 'u:apache:r--', str(temporary)])
        os.rename(temporary, target)
        directory_fd = os.open(folder, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            os.fsync(directory_fd)
        finally:
            os.close(directory_fd)
    finally:
        try:
            temporary.unlink()
        except FileNotFoundError:
            pass
    published = target.lstat()
    if (target.is_symlink() or not target.is_file() or published.st_uid != owner
            or published.st_gid != group or published.st_mode & 0o027):
        target.unlink(missing_ok=True)
        raise ValueError('Published account backup ownership could not be verified.')
    return target


def resolve(agent, identifier, username):
    if type(identifier) is not int or identifier < 1 or not ACCOUNT.fullmatch(username):
        raise ValueError('Invalid backup identity.')
    receipt_path = agent.STATE / 'operations' / str(identifier) / 'backup-result.json'
    agent.trusted_chain(receipt_path)
    agent.root_owned(receipt_path, True)
    return resolve_receipt(agent, identifier, username, json.loads(receipt_path.read_text()))


def resolve_receipt(agent, identifier, username, receipt):
    saved = receipt.get('archive_path')
    if isinstance(saved, str):
        candidate = Path(saved)
        if candidate == LEGACY / (str(identifier) + '.tar.gz'):
            agent.trusted_chain(LEGACY)
            info = candidate.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError('Recovery-vault archive ownership or type changed.')
            return candidate
        storage_class = receipt.get('storage')
        if storage_class == 'deleted_account':
            if candidate.parent != DELETED_ACCOUNTS / username or not valid_filename(candidate.name, username, identifier):
                raise ValueError('Recorded deleted-account backup path requires administrator review.')
            agent.trusted_chain(candidate)
            info = candidate.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
                raise ValueError('Deleted-account backup is not a regular single-link archive.')
            return candidate
        if storage_class in ('admin_manual', 'user_manual', 'user_scheduled'):
            relative = archive_folder(username, storage_class)
            base = candidate
            for _ in range(len(relative.parts) + 1):
                base = base.parent
            if candidate != target_path({'local_directory': str(base)}, username, identifier, storage_class, candidate.name):
                raise ValueError('Recorded backup path requires administrator review.')
            agent.trusted_chain(candidate.parent)
            info = candidate.lstat()
            owner = 0 if storage_class == 'admin_manual' else pwd.getpwnam(username).pw_uid
            if (not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_uid != owner
                    or info.st_gid != grp.getgrnam('asdesk').gr_gid or info.st_mode & 0o027):
                raise ValueError('Recorded account backup archive ownership or type changed.')
            return candidate
        expected_parent = candidate.parent
        if (not ALLOWED_ROOT.fullmatch(str(expected_parent.parent))
                or expected_parent.name != username
                or candidate.name != str(identifier) + '.tar.gz'):
            raise ValueError('Recorded backup path requires administrator review.')
        agent.trusted_chain(expected_parent.parent)
        folder_info = expected_parent.lstat()
        if expected_parent.is_symlink() or folder_info.st_uid != pwd.getpwnam(username).pw_uid or folder_info.st_mode & 0o027:
            raise ValueError('Recorded account backup folder ownership changed.')
        archive_info = candidate.lstat()
        if (not stat.S_ISREG(archive_info.st_mode) or archive_info.st_nlink != 1
                or archive_info.st_uid != pwd.getpwnam(username).pw_uid
                or archive_info.st_gid != grp.getgrnam('asdesk').gr_gid or archive_info.st_mode & 0o027):
            raise ValueError('Recorded account backup archive ownership or type changed.')
        return candidate
    # Compatibility for archives created before per-account storage was enabled.
    legacy = LEGACY / (str(identifier) + '.tar.gz')
    agent.trusted_chain(legacy)
    return legacy


def retire_account(agent, account_id, username):
    if type(account_id) is not int or account_id < 1 or not ACCOUNT.fullmatch(username):
        raise ValueError('Invalid account recovery identity.')
    rows = agent.sql("SELECT id FROM account_operations WHERE action='backup' AND status='succeeded' AND hosting_account_id="+str(account_id)
                     + " AND COALESCE(JSON_EXTRACT(payload,'$.backup_deletion.local_deleted'),false)=false"
                     + " AND JSON_EXTRACT(payload,'$.backup_deletion.pending_operation_id') IS NULL")
    for raw_id in rows.splitlines():
        if not raw_id.isdigit() or int(raw_id) < 1:
            continue
        identifier = int(raw_id)
        try:
            source = resolve(agent, identifier, username)
        except FileNotFoundError:
            source = None
        if source is None or not source.is_file() or source.is_symlink():
            agent.sql("UPDATE account_operations SET payload=JSON_SET(COALESCE(payload,JSON_OBJECT()),'$.backup_deletion.local_deleted',true,'$.backup_deletion.missing_detected_at',UTC_TIMESTAMP()) WHERE id="+str(identifier))
            continue
        receipt_path = agent.STATE / 'operations' / str(identifier) / 'backup-result.json'
        agent.root_owned(receipt_path, True)
        receipt = json.loads(receipt_path.read_text())
        expected = receipt.get('sha256')
        if not isinstance(expected, str) or not re.fullmatch(r'[a-f0-9]{64}', expected):
            raise ValueError('An account backup lacks a valid recovery checksum.')

        def checksum(path):
            value = hashlib.sha256()
            with path.open('rb') as stream:
                for block in iter(lambda: stream.read(1024*1024), b''):
                    value.update(block)
            return value.hexdigest()

        if checksum(source) != expected or source.stat().st_size != receipt.get('bytes'):
            raise ValueError('An account backup failed recovery-vault verification.')
        directory = DELETED_ACCOUNTS / username
        group = grp.getgrnam('asdesk').gr_gid
        for folder in (DELETED_ACCOUNTS.parent, DELETED_ACCOUNTS, directory):
            agent.trusted_chain(folder)
            try:
                folder.mkdir(mode=0o750)
            except FileExistsError:
                if not folder.is_dir():
                    raise ValueError('Deleted-account backup destination is not a directory.')
            else:
                os.chown(folder, 0, group)
                os.chmod(folder, 0o750)
            agent.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r-x', str(folder)])
            agent.run(['/usr/bin/setfacl', '-m', 'u:apache:--x', str(folder)])

        destination = directory / source.name
        if destination.exists() or destination.is_symlink():
            resolve_receipt(agent, identifier, username, {'archive_path': str(destination), 'storage': 'deleted_account'})
            if checksum(destination) != expected:
                raise ValueError('A deleted-account archive already exists with different contents.')
        else:
            temporary = directory / ('.'+str(identifier)+'.'+secrets.token_hex(8)+'.partial')
            try:
                with temporary.open('xb') as output, source.open('rb') as input_stream:
                    os.fchmod(output.fileno(), 0o600)
                    shutil.copyfileobj(input_stream, output)
                    output.flush()
                    os.fsync(output.fileno())
                if checksum(temporary) != expected:
                    raise ValueError('The deleted-account backup copy failed checksum verification.')
                os.chown(temporary, 0, group)
                os.chmod(temporary, 0o640)
                agent.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r--', str(temporary)])
                agent.run(['/usr/bin/setfacl', '-m', 'u:apache:r--', str(temporary)])
                os.replace(temporary, destination)
            finally:
                temporary.unlink(missing_ok=True)

        agent.run(['/usr/bin/setfacl', '-m', 'u:asdesk:r--', str(destination)])
        agent.run(['/usr/bin/setfacl', '-m', 'u:apache:r--', str(destination)])
        if source != destination:
            receipt['retired_source'] = {
                'archive_path': receipt.get('archive_path'),
                'storage': receipt.get('storage'),
            }
        receipt['archive_path'] = str(destination)
        receipt['storage'] = 'deleted_account'
        temporary_receipt = receipt_path.parent / ('.backup-result-'+secrets.token_hex(8))
        agent.create_file(temporary_receipt, json.dumps(receipt, indent=2)+'\n', 0o600)
        os.replace(temporary_receipt, receipt_path)
        value = agent.sql_text(json.dumps({'archive_path': str(destination), 'storage': 'deleted_account'}))
        agent.sql("UPDATE account_operations SET payload=JSON_SET(COALESCE(payload,JSON_OBJECT()),'$.backup_storage',JSON_EXTRACT("+value+",'$')) WHERE id="+str(identifier))

        if 'retired_source' in receipt:
            try:
                previous = resolve_receipt(agent, identifier, username, receipt['retired_source'])
                if previous != destination:
                    if checksum(previous) != expected:
                        raise ValueError('The previous backup changed before cleanup.')
                    previous.unlink()
            except FileNotFoundError:
                pass
