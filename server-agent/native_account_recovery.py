"""Inspect and register retained ASDIG backups for recovery of deleted accounts."""
import json
import importlib.util
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
import agent
import asdesk_server_migration as migration
import native_restore_resources as resources
from mongodb_manager import private_directory, read_json, write_json

JOBS = agent.STATE / 'native-recovery-jobs'
EXPORT = Path('/var/lib/asdesk-backups')
TOKEN = re.compile(r'[a-f0-9]{32}')


def owned_job(token, actor):
    if not isinstance(token, str) or not TOKEN.fullmatch(token):
        raise ValueError('Invalid account recovery reference.')
    path = JOBS / token
    agent.trusted_chain(path)
    try:
        data = read_json(path / 'request.json')
    except FileNotFoundError:
        raise ValueError('Recovery job was not found.') from None
    if data['actor'] != actor:
        raise ValueError('Recovery job was not found.')
    return path, data


def queue(request):
    phase = request.get('operation')
    data = {'actor': request['actor'], 'phase': phase}
    if phase == 'inspect':
        backup = request.get('backup')
        if type(backup) is not int or not 0 < backup < 2**63:
            raise ValueError('Choose a completed native account backup.')
        data['backup'] = backup
    elif phase == 'verify':
        operation = request.get('restore')
        if type(operation) is not int or not 0 < operation < 2**63:
            raise ValueError('Choose a completed component restore.')
        completed_restore(operation)
        data['restore'] = operation
        agent.sql("UPDATE account_operations SET payload=JSON_REMOVE(JSON_SET(payload,'$.component_restore.verification.website_runtime','checking'),'$.recovery_signoff') WHERE id=" + str(operation))
    elif phase == 'register':
        path, original = owned_job(request.get('inspection'), request['actor'])
        result = read_json(path / 'status.json')
        account = request.get('account')
        if (original['phase'] != 'inspect' or result.get('state') != 'complete'
                or type(account) is not int or not 0 < account < 2**63):
            raise ValueError('Inspect the backup and select a provisioned account first.')
        data.update(backup=original['backup'], checksum=result['report']['sha256'], account=account)
    else:
        raise ValueError('Unknown native recovery action.')
    private_directory(JOBS)
    token = secrets.token_hex(16)
    path = JOBS / token
    path.mkdir(mode=0o700)
    write_json(path / 'request.json', data)
    write_json(path / 'status.json', {'state': 'queued'})
    try:
        subprocess.run(['/usr/bin/systemd-run', '--quiet', '--unit=asdig-native-recovery-' + token,
                        '--property=Type=exec', '--property=UMask=0077', '--property=RuntimeMaxSec=14430',
                        '--', '/usr/bin/python3', '-IB', __file__, token],
                       check=True, capture_output=True, timeout=10)
    except (OSError, subprocess.SubprocessError) as error:
        if not isinstance(error, subprocess.TimeoutExpired):
            write_json(path / 'status.json', {'state': 'failed', 'message': 'Could not start the recovery worker.'})
    return {'job': token}


def status(request):
    path, data = owned_job(request.get('job'), request['actor'])
    result = read_json(path / 'status.json')
    if result['state'] in ('queued', 'running'):
        unit = subprocess.run(['/usr/bin/systemctl', 'show', '--value', '-p', 'ActiveState',
                               'asdig-native-recovery-' + path.name + '.service'],
                              capture_output=True, text=True, timeout=5)
        result = read_json(path / 'status.json')
        if result['state'] in ('queued', 'running') and unit.stdout.strip() not in ('active', 'activating'):
            result = {'state': 'failed', 'message': 'Recovery worker stopped. Inspect the job before retrying.'}
    return {**result, 'phase': data['phase']}


def verified_source(identifier):
    raw = agent.sql("SELECT JSON_OBJECT('username',account_username,'status',status,'action',action,'payload',payload) "
                    'FROM account_operations WHERE id=' + str(identifier))
    if not raw:
        raise ValueError('Backup was not found.')
    operation = json.loads(raw)
    payload = operation['payload']
    payload = json.loads(payload) if isinstance(payload, str) else payload
    deletion = payload.get('backup_deletion', {})
    if operation['status'] != 'succeeded' or operation['action'] != 'backup' or deletion.get('local_deleted') or deletion.get('pending_operation_id'):
        raise ValueError('Choose an available completed backup.')
    receipt = agent.STATE / 'operations' / str(identifier) / 'backup-result.json'
    agent.trusted_chain(receipt)
    record = read_json(receipt)
    helper_path = Path(__file__).with_name('account_backup_archive.py')
    agent.trusted_chain(helper_path)
    helper_spec = importlib.util.spec_from_file_location('asdig_recovery_backup_archive', helper_path)
    helper = importlib.util.module_from_spec(helper_spec)
    helper_spec.loader.exec_module(helper)
    archive = helper.resolve(agent, identifier, operation['username'])
    if not archive.is_file() or archive.stat().st_size != record.get('bytes'):
        raise ValueError('The backup archive is missing or its size changed.')
    with archive.open('rb') as stream:
        digest = migration_hash(stream)
    if digest != record.get('sha256') or not re.fullmatch(r'[a-f0-9]{64}', digest):
        raise ValueError('The backup checksum changed.')
    account = resources.source_account(archive, operation['username'])
    if (not isinstance(account.get('primary_domain'), str)
            or not re.fullmatch(r'(?:[a-z0-9][a-z0-9-]*\.)+[a-z][a-z0-9-]*', account['primary_domain'])
            or account.get('php_version') not in ('8.2', '8.3', '8.4', '8.5')):
        raise ValueError('The archived domain or PHP version requires manual compatibility review.')
    return archive, account, digest


def completed_restore(identifier):
    raw = agent.sql("SELECT JSON_OBJECT('account_id',hosting_account_id,'payload',payload) FROM account_operations "
                    "WHERE action='restore_components' AND status='succeeded' AND id=" + str(identifier))
    if not raw:
        raise ValueError('Choose a completed component restore.')
    record = json.loads(raw)
    if type(record.get('account_id')) is not int or record['account_id'] < 1:
        raise ValueError('The restored account no longer exists.')
    payload = record['payload']
    record['payload'] = json.loads(payload) if isinstance(payload, str) else payload
    return record


def verify_restore(identifier):
    import account_recovery
    import sql_manager
    import sql_rules
    import mail_manager
    import mail_rules
    record = completed_restore(identifier)
    target = account_recovery.cwp_target(record['account_id'])
    owner = {'id': record['account_id'], 'username': target['username']}
    checks = {}
    sql = sql_manager.Manager(agent, sql_rules)
    for name, suffix in record['payload']['changes']['databases'].items():
        destination = sql_rules.resource(target['username'], suffix)
        sql.trusted_database(destination, owner)
        checks['database:' + destination] = 'verified'
    private = agent.STATE / 'operations' / str(identifier) / 'resource-restore.json'
    agent.trusted_chain(private)
    steps = read_json(private)['steps'] if private.exists() else {}
    mail = None
    for key, result in steps.items():
        if result['status'] != 'complete':
            raise ValueError('Resource recovery has an incomplete checkpoint.')
        kind, name = key.split(':', 1)
        if kind == 'sql-user':
            sql.trusted_user(name, owner)
        else:
            if mail is None:
                mail = mail_manager.Manager(agent, mail_rules)
                if not mail.foundation(True):
                    raise ValueError('Mail services need attention before final verification.')
            mail.trusted(kind, name, owner)
        checks[key] = 'verified'
    for address in record['payload']['changes']['mailboxes']:
        import backup_restore
        backup_restore.mailbox_destination(agent, owner['id'], owner['username'], address)
        checks['mailbox:' + address] = 'verified'
    readiness = account_recovery.cwp_readiness(owner['id'], 'after', '/')
    checks.update(readiness['web_checks'])
    checks['website_runtime'] = 'verified' if readiness['web_status'] == 'checks_passed' and target['status'] in ('active', 'ssl_pending') else 'review_required'
    checks['application_data'] = 'manual_check_required'
    checks['mail_delivery'] = 'manual_check_required'
    agent.sql("UPDATE account_operations SET payload=JSON_SET(payload,'$.component_restore.verification',JSON_EXTRACT("
              + agent.sql_text(json.dumps(checks)) + ",'$')) WHERE id=" + str(identifier))
    return {'restore_id': identifier, 'review_id': record['payload']['changes']['review_id'], 'verification': checks}


def migration_hash(stream):
    import hashlib
    value = hashlib.sha256()
    for block in iter(lambda: stream.read(1024 * 1024), b''):
        value.update(block)
    return value.hexdigest()


def work(token):
    path = JOBS / token
    agent.trusted_chain(path)
    data = read_json(path / 'request.json')
    write_json(path / 'status.json', {'state': 'running'})
    try:
        if agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(data['actor']) + ' AND is_admin=1 AND is_active=1') != '1':
            raise ValueError('The initiating administrator is no longer active.')
        with agent.queue_lock('native account recovery', foreground=True) as acquired:
            if not acquired:
                raise ValueError('Wait for the current account operation and retry.')
            if data['phase'] == 'verify':
                report = verify_restore(data['restore'])
                write_json(path / 'status.json', {'state': 'complete', 'report': report})
                return
            archive, account, checksum = verified_source(data['backup'])
            if data['phase'] == 'inspect':
                report = {key: account.get(key) for key in ('username', 'primary_domain', 'php_version', 'contact_name', 'contact_email')}
                # Only allowlisted account fields leave this root-only worker.
                report.update(sha256=checksum, backup_id=data['backup'], bytes=archive.stat().st_size)
            else:
                if checksum != data['checksum']:
                    raise ValueError('The backup changed after inspection.')
                private_archive = path / 'archive.tar.gz'
                with archive.open('rb') as source, private_archive.open('xb') as target:
                    os.fchmod(target.fileno(), 0o600)
                    shutil.copyfileobj(source, target, 1024 * 1024)
                    target.flush()
                    os.fsync(target.fileno())
                try:
                    result = subprocess.run([migration.migration_cli(), 'stage', '--archive', str(private_archive),
                                             '--sha256', checksum, '--account-id', str(data['account']),
                                             '--admin-id', str(data['actor'])],
                                            capture_output=True, text=True, timeout=14400)
                    if result.returncode:
                        detail = result.stderr.strip().removeprefix('Migration stopped: ')
                        raise ValueError(detail[:400] or 'The backup could not be registered.')
                    report = json.loads(result.stdout)
                    if type(report.get('destination_backup_id')) is not int or report.get('destination_account_id') != data['account']:
                        raise ValueError('The migration CLI returned an invalid recovery receipt.')
                finally:
                    private_archive.unlink(missing_ok=True)
            write_json(path / 'status.json', {'state': 'complete', 'report': report})
    except (OSError, ValueError, KeyError, subprocess.SubprocessError, agent.Refused) as error:
        print(f'Native recovery job {token}: {error}', file=sys.stderr)
        message = str(error)[:400] if type(error) is ValueError else 'Recovery stopped. Inspect the private worker journal.'
        write_json(path / 'status.json', {'state': 'failed', 'message': message})


if __name__ == '__main__':
    work(sys.argv[1])
