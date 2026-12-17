"""Delete only receipted backup archives; preserve operation journals and history."""
import datetime
import json
import importlib.util
from pathlib import Path
import pwd
import re
import stat

EXPORT = Path('/var/lib/asdesk-backups')
NAME = re.compile(r'as(?:desk|dig)-[A-Za-z0-9_-]+\.tar\.gz')
REMOTE_DELETE = '''import hashlib,os,pathlib,stat,sys
p=pathlib.Path(sys.argv[1]); expected=sys.argv[2]
for parent in p.parents:
 s=parent.lstat()
 if stat.S_ISLNK(s.st_mode) or s.st_uid not in (0,os.geteuid()) or s.st_mode & 0o022: raise SystemExit("Untrusted remote directory")
try: s=p.lstat()
except FileNotFoundError: print("absent"); raise SystemExit(0)
if not stat.S_ISREG(s.st_mode) or s.st_uid not in (0,os.geteuid()) or s.st_mode & 0o022: raise SystemExit("Untrusted remote archive")
h=hashlib.sha256()
with open(p,"rb") as f:
 for block in iter(lambda:f.read(1048576),b""): h.update(block)
if h.hexdigest()!=expected: raise SystemExit("Remote archive checksum changed")
if p.lstat().st_ino!=s.st_ino: raise SystemExit("Remote archive changed")
p.unlink(); print("deleted")
'''


def read_private(agent, path):
    agent.trusted_chain(path)
    agent.root_owned(path, True)
    return json.loads(path.read_text())


def local_target(agent, storage, path, checksum, owner_uid=None, group_gid=None):
    if owner_uid is None:
        agent.trusted_chain(path.parent)
    else:
        agent.trusted_chain(path.parent.parent)
    if not path.exists() and not path.is_symlink():
        return
    if owner_uid is None:
        agent.trusted_chain(path)
    info = path.lstat()
    owners = (0, owner_uid) if owner_uid is not None else (0,)
    groups_ok = group_gid is None or info.st_gid == group_gid or info.st_uid == 0
    if not stat.S_ISREG(info.st_mode) or info.st_uid not in owners or not groups_ok or info.st_mode & 0o022:
        raise ValueError('Backup archive ownership or type changed.')
    if storage.checksum(path) != checksum:
        raise ValueError('Backup archive checksum changed; deletion refused.')
    path.unlink()


def remove_components(agent, directory):
    if not directory.exists() and not directory.is_symlink():
        return
    agent.trusted_chain(directory)
    agent.root_owned(directory, True)
    paths = list(directory.iterdir())
    for path in paths:
        agent.root_owned(path, True)
        if not stat.S_ISREG(path.lstat().st_mode):
            raise ValueError('Captured backup components need administrator review.')
    for path in paths:
        path.unlink()
    directory.rmdir()


def remote_target(agent, storage, delivery, checksum, receipt_path):
    if delivery.get('remote') != 'verified':
        raise ValueError('No verified remote copy was recorded for this backup.')
    destination = delivery.get('remote_destination')
    if destination is None:
        # Legacy receipts are usable only while their original configuration is unchanged.
        agent.trusted_chain(storage.CONFIG)
        agent.root_owned(storage.CONFIG, True)
        if storage.CONFIG.stat().st_mtime_ns > receipt_path.stat().st_mtime_ns:
            raise ValueError('Legacy remote destination cannot be established after a configuration change.')
        destination = storage.read(agent)
    settings = storage.validate(destination)
    path = Path(delivery.get('remote_path', ''))
    if str(path.parent) != settings['remote_directory'] or not NAME.fullmatch(path.name):
        raise ValueError('Remote backup path is not a receipted archive.')
    storage.credentials(agent)
    result = storage.remote_command(settings, ['python3', '-c', REMOTE_DELETE, str(path), checksum])
    if result.strip() not in ('absent', 'deleted'):
        raise ValueError('Remote deletion could not be verified.')


def record(agent, identifier, state):
    expression = agent.sql_text(json.dumps(state))
    agent.sql("UPDATE account_operations SET payload=JSON_SET(payload,'$.backup_deletion',JSON_EXTRACT("+expression+",'$')),updated_at=UTC_TIMESTAMP() WHERE id="+str(identifier))


def apply(worker, payload):
    fields = {'ids', 'scope', 'confirmation'}
    if not isinstance(payload, dict) or set(payload) not in (fields, fields | {'deleted_account_retention'}, fields | {'reseller_backup_account'}) or payload['confirmation'] != 'DELETE' or payload['scope'] not in ('local', 'remote', 'both'):
        raise ValueError('Invalid backup deletion request.')
    retention = payload.get('deleted_account_retention', False)
    if 'deleted_account_retention' in payload and (retention is not True or payload['scope'] != 'local'):
        raise ValueError('Invalid deleted-account retention request.')
    ids = payload['ids']
    if not isinstance(ids, list) or not 1 <= len(ids) <= 50 or any(type(key) is not int or key < 1 for key in ids) or len(set(ids)) != len(ids):
        raise ValueError('Invalid backup deletion selection.')
    agent = worker.a
    reseller_account = payload.get('reseller_backup_account')
    if 'reseller_backup_account' in payload:
        from mail_scope import authorized_reseller
        if not authorized_reseller(agent, worker.operation['requested_by'], reseller_account, 'backup', allow_suspended=True):
            raise ValueError('Reseller backup authorization changed.')
        raw = agent.sql('SELECT package_snapshot FROM hosting_accounts WHERE id=' + str(reseller_account))
        package = json.loads(raw) if raw and raw != 'NULL' else {}
        if not (package.get('backup_enabled', True) and package.get('reseller_backup_enabled', True)):
            raise ValueError('Backups are disabled for this account.')
    storage = worker.backup_storage()
    results = []
    for key in ids:
        state = {}
        try:
            raw = agent.sql("SELECT JSON_OBJECT('action',action,'status',status,'payload',payload,'username',account_username,'account',hosting_account_id) FROM account_operations WHERE id="+str(key))
            source = json.loads(raw)
            value = source['payload']
            if isinstance(value, str):
                value = json.loads(value)
            state = value.get('backup_deletion', {})
            if source['action'] != 'backup' or source['status'] != 'succeeded' or state.get('pending_operation_id') != worker.operation['id']:
                raise ValueError('Backup selection changed. Refresh history before retrying.')
            if reseller_account is not None and (source['account'] != reseller_account or value.get('deleted_account_recovery')):
                raise ValueError('Backup is outside the currently assigned account.')
            busy = agent.sql("SELECT COUNT(*) FROM account_operations WHERE action IN ('restore_review','restore_files','restore_database','restore_mailbox','restore_components') AND status IN ('queued','running') AND JSON_EXTRACT(payload,'$.changes.backup_id')="+str(key))
            if busy != '0':
                raise ValueError('Backup is in use by a restore operation.')
            directory = agent.STATE/'operations'/str(key)
            receipt = read_private(agent, directory/'backup-result.json')
            checksum = receipt.get('sha256', '')
            if not isinstance(checksum, str) or not re.fullmatch('[a-f0-9]{64}', checksum):
                raise ValueError('Backup checksum receipt is unavailable.')
            if retention:
                if state.get('local_deleted'):
                    raise ValueError('The local recovery backup has already expired.')
                expire_recovery(worker, storage, key, source, value, receipt, checksum)
                state.update(local_deleted=True, expired_by_retention=True,
                             deleted_at=datetime.datetime.now(datetime.timezone.utc).isoformat(),
                             deleted_by=worker.operation['requested_by'])
                record(agent, key, state)
                results.append({'id': key, 'success': True, 'message': 'Deleted-account recovery backup expired. History retained.'})
                continue
            delivery_path = directory/'backup-delivery.json'
            delivery = read_private(agent, delivery_path)
            worker.progress('cleanup', 'Deleting selected backup copies; history and audit records are retained.')
            if payload['scope'] in ('remote', 'both') and not state.get('remote_deleted'):
                remote_target(agent, storage, delivery, checksum, delivery_path)
                state['remote_deleted'] = True
                record(agent, key, state)
            if payload['scope'] in ('local', 'both') and not state.get('local_deleted'):
                additional = delivery.get('local_copy')
                if additional:
                    path = Path(additional)
                    settings = dict(storage.DEFAULTS, local_directory=delivery.get('local_directory'))
                    storage.validate(settings)
                    if str(path.parent) != settings['local_directory'] or not NAME.fullmatch(path.name):
                        raise ValueError('Local backup path is not a receipted archive.')
                    local_target(agent, storage, path, checksum)
                helper_path = Path(__file__).with_name('account_backup_archive.py')
                agent.trusted_chain(helper_path)
                helper_spec = importlib.util.spec_from_file_location('asdig_delete_backup_archive', helper_path)
                helper = importlib.util.module_from_spec(helper_spec)
                helper_spec.loader.exec_module(helper)
                archive_path = helper.resolve(agent, key, source['username'])
                if archive_path.lstat().st_uid == 0:
                    local_target(agent, storage, archive_path, checksum)
                else:
                    account_uid = pwd.getpwnam(source['username']).pw_uid
                    account_gid = __import__('grp').getgrnam('asdig').gr_gid
                    local_target(agent, storage, archive_path, checksum, owner_uid=account_uid, group_gid=account_gid)
                # Legacy backups may have both the staging archive and shared export.
                local_target(agent, storage, EXPORT/(str(key)+'.tar.gz'), checksum)
                local_target(agent, storage, directory/'account.tar.gz', checksum)
                remove_components(agent, directory/'account-backup')
                state['local_deleted'] = True
                record(agent, key, state)
            state['deleted_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
            state['deleted_by'] = worker.operation['requested_by']
            results.append({'id': key, 'success': True, 'message': 'Selected backup copies deleted. History retained.'})
        except Exception as error:
            results.append({'id': key, 'success': False, 'message': str(error)[:400]})
        finally:
            if state.get('pending_operation_id') == worker.operation['id']:
                state.pop('pending_operation_id', None)
                record(agent, key, state)
    result = {'backups': results, 'message': str(sum(row['success'] for row in results))+' of '+str(len(ids))+' backups processed. History and private recovery journals retained.'}
    failures = [str(row['id'])+': '+row['message'] for row in results if not row['success']]
    if failures:
        result['message'] += ' '+('; '.join(failures))[:380]
    worker.save(worker.root/str(worker.operation['id'])/'backup-deletion.json', result)
    return result


def expire_recovery(worker, storage, key, source, value, receipt, checksum):
    agent = worker.a
    days = storage.read(agent).get('deleted_account_retention_days', 0)
    removal = value.get('deleted_account_recovery', {}).get('delete_operation_id')
    if type(days) is not int or not 1 <= days <= 3650 or type(removal) is not int or removal < 1:
        raise ValueError('Deleted-account recovery retention is disabled or this backup is outside its scope.')
    eligible = agent.sql("SELECT COUNT(*) FROM account_operations WHERE id="+str(removal)
                         +" AND action='delete' AND status='succeeded' AND finished_at IS NOT NULL"
                         +" AND account_username="+agent.sql_text(source['username'])
                         +" AND finished_at<=UTC_TIMESTAMP() - INTERVAL "+str(days)+" DAY")
    journal = read_private(agent, agent.STATE/'operations'/str(removal)/'account-cleanup.json')
    if (eligible != '1' or journal.get('backup_id') != key or journal.get('username') != source['username']
            or receipt.get('storage') != 'deleted_account'):
        raise ValueError('This backup is outside the current deleted-account recovery retention policy.')
    helper_path = Path(__file__).with_name('account_backup_archive.py')
    agent.trusted_chain(helper_path)
    spec = importlib.util.spec_from_file_location('asdesk_expired_recovery_archive', helper_path)
    helper = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(helper)
    path = helper.resolve_receipt(agent, key, source['username'], receipt)
    if path.parent.parent != helper.DELETED_ACCOUNTS or path.stat().st_size != receipt.get('bytes'):
        raise ValueError('Deleted-account recovery archive has changed.')
    worker.progress('cleanup', 'Expiring the local deleted-account recovery backup.')
    local_target(agent, storage, path, checksum)
