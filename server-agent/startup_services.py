"""Bounded native-unit boot settings and explicitly reviewed runtime controls."""
import datetime
import hashlib
import importlib.util
import os
import sys
import types
import json
from pathlib import Path
import re
import stat
import subprocess

ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}
PROTECTED = {'nginx.service', 'mariadb.service', 'php84-php-fpm.service', 'sshd.service', 'chronyd.service'}
ROOTS = (Path('/usr/lib/systemd/system'), Path('/etc/systemd/system'))


def command(args):
    result = subprocess.run(args, capture_output=True, text=True, timeout=45, env=ENV)
    if result.returncode:
        error = ValueError('Service startup command failed. Inspect the private operation journal.')
        error.details = {'command': args, 'returncode': result.returncode, 'stderr': result.stderr[-8192:]}
        raise error
    return result.stdout.strip()


def unit_revision(agent, fields):
    fragment = fields.get('FragmentPath', '')
    files = [fragment, *fields.get('DropInPaths', '').split()]
    hashes = {}
    for value in files:
        path = Path(value)
        if not value or '\\' in value or '..' in path.parts or not any(root in path.parents for root in ROOTS):
            raise ValueError('Only regular native service units can be configured.')
        agent.trusted_chain(path)
        agent.root_owned(path)
        if not stat.S_ISREG(path.lstat().st_mode):
            raise ValueError('Service unit must be a regular root-controlled file.')
        data = path.read_bytes()
        if re.search(rb'^\s*Also\s*=', data, re.M):
            raise ValueError('Service unit changes additional units through Also; automatic editing is unavailable.')
        hashes[str(path)] = hashlib.sha256(data).hexdigest()
    return hashlib.sha256(json.dumps(hashes, sort_keys=True).encode()).hexdigest()


def inventory(agent, monitor):
    args = ['/usr/bin/systemctl', 'show', *['--property='+name for name in (*monitor.PROPERTIES, 'FragmentPath', 'DropInPaths', 'CanStart', 'CanStop', 'CanReload', 'RefuseManualStart', 'RefuseManualStop')], '--', *[row[0] for row in monitor.SERVICES]]
    result = subprocess.run(args, capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode < 0 or not result.stdout.strip():
        raise ValueError('Startup service inventory could not be read.')
    rows = monitor.parse(result.stdout)
    metadata = {}
    for block in result.stdout.strip().split('\n\n'):
        fields = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        for name in [fields.get('Id', ''), *fields.get('Names', '').split()]:
            metadata[name] = fields
    versions = agent.sql('SELECT DISTINCT php_version FROM hosting_accounts UNION SELECT DISTINCT php_version FROM hosting_domains').splitlines()
    protected = PROTECTED | {'php'+version.replace('.', '')+'-php-fpm.service' for version in versions if version in ('8.2', '8.3', '8.4', '8.5')}
    for row in rows:
        row.update(can_enable=False, can_disable=False, revision=None, unit_revision=None, runtime_actions=[], runtime_revision=None, runtime_note='Service state or unit configuration does not support runtime controls.')
        if not row['installed'] or row['load_state'] != 'loaded' or row['startup'] not in ('enabled', 'disabled'):
            row['startup_note'] = 'Only installed units with persistent enabled or disabled startup settings can be edited.'
            continue
        try:
            revision = unit_revision(agent, metadata[row['id']])
        except Exception:
            row['startup_note'] = 'Unit configuration requires administrator review before editing.'
            continue
        row['unit_revision'] = revision
        row['revision'] = hashlib.sha256(json.dumps({'id': row['id'], 'startup': row['startup'], 'unit_revision': revision}, sort_keys=True).encode()).hexdigest()
        protected_unit = row['id'] in protected or metadata[row['id']].get('Id') in protected or Path(metadata[row['id']].get('FragmentPath', '')).name in protected
        fields = metadata[row['id']]
        actions = []
        can_start = fields.get('CanStart') == 'yes' and fields.get('RefuseManualStart') != 'yes'
        can_stop = fields.get('CanStop') == 'yes' and fields.get('RefuseManualStop') != 'yes'
        if row['state'] in ('inactive', 'failed') and can_start: actions.append('start')
        if row['state'] == 'active':
            if can_stop and not protected_unit: actions.append('stop')
            if can_start and can_stop: actions.append('restart')
            if fields.get('CanReload') == 'yes': actions.append('reload')
        row['runtime_actions'] = actions
        row['runtime_revision'] = hashlib.sha256(json.dumps({'unit':revision,'state':row['state'],'substate':row['substate'],'pid':row['pid'],'since':row['active_since'],'actions':actions},sort_keys=True).encode()).hexdigest()
        row['runtime_note'] = 'Stop is protected for panel access, timekeeping or managed PHP accounts.' if protected_unit else 'Runtime actions affect the service now; automatic startup is configured separately.'
        row['can_enable'] = row['startup'] == 'disabled'
        row['can_disable'] = row['startup'] == 'enabled' and not protected_unit
        row['startup_note'] = 'Required for panel access, timekeeping or managed PHP accounts.' if protected_unit else 'Changes boot settings only. Dependencies may still start a disabled service.'
    return {'services': rows, 'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}


def publish(worker):
    value = inventory(worker.a, worker.service_monitor())
    expression = "JSON_EXTRACT("+worker.a.sql_text(json.dumps(value))+",'$')"
    worker.a.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('startup_services',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(JSON_REMOVE(facts,'$.startup_services_error'),'$.startup_services',"+expression+")")
    return value


def selected(worker, identifier):
    rows = inventory(worker.a, worker.service_monitor())['services']
    return next((row for row in rows if row['id'] == identifier), None)


def restore_before(worker, before):
    current = selected(worker, before['service'])
    if not current or current.get('unit_revision') != before['unit_revision'] or current['startup'] not in (before['previous'], before['proposed']):
        raise ValueError('Service startup configuration changed externally. Automatic rollback refused.')
    if current['startup'] != before['previous']:
        command(['/usr/bin/systemctl', 'enable' if before['previous'] == 'enabled' else 'disable', '--', before['service']])
    verified = selected(worker, before['service'])
    if not verified or verified['startup'] != before['previous'] or verified.get('unit_revision') != before['unit_revision']:
        raise ValueError('Service startup rollback needs administrator review.')


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'service', 'enabled', 'revision'} or type(payload['enabled']) is not bool:
        raise ValueError('Invalid startup settings request.')
    if payload['service'] not in {row[0] for row in worker.service_monitor().SERVICES}:
        raise ValueError('Unsupported service identity.')
    current = selected(worker, payload['service'])
    permission = 'can_enable' if payload['enabled'] else 'can_disable'
    if not current or not current.get(permission) or current.get('revision') != payload['revision']:
        raise ValueError('Service startup settings changed or this action is protected. Refresh before applying.')
    before = {'service': payload['service'], 'previous': current['startup'], 'proposed': 'enabled' if payload['enabled'] else 'disabled', 'unit_revision': current['unit_revision'], 'phase': 'prepared'}
    journal = worker.root/str(worker.operation['id'])/'startup-before.json'
    worker.save(journal, before)
    worker.progress('backup', 'Saved the previous service startup setting.')
    try:
        worker.progress('apply', 'Changing automatic startup without starting or stopping the service.')
        command(['/usr/bin/systemctl', 'enable' if payload['enabled'] else 'disable', '--', payload['service']])
        worker.progress('verification', 'Verifying persistent startup settings.')
        actual = selected(worker, payload['service'])
        if not actual or actual['startup'] != before['proposed'] or actual.get('unit_revision') != before['unit_revision']:
            raise ValueError('Service startup verification failed.')
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(worker.root/str(worker.operation['id'])/'startup-error.json', getattr(error, 'details', {'error': str(error)}))
        try:
            restore_before(worker, before)
        except Exception as rollback_error:
            worker.save(worker.root/str(worker.operation['id'])/'startup-rollback-error.json', getattr(rollback_error, 'details', {'error': str(rollback_error)}))
            raise
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
        raise ValueError('Startup change failed and was rolled back.') from None
    message = payload['service']+' startup '+before['proposed']+'. No start or stop command was issued.'
    try:
        publish(worker)
        worker.service_monitor().publish(worker.a)
    except Exception:
        message += ' Refresh service status to update the panel.'
    return {'message': message}


def recover(worker, identifier):
    journal = worker.root/str(identifier)/'startup-before.json'
    if not journal.exists():
        return False, 'Startup operation interrupted before changes were recorded. Refresh before retrying.'
    worker.a.trusted_chain(journal)
    worker.a.root_owned(journal, True)
    before = json.loads(journal.read_text())
    if before['phase'] == 'committed':
        publish(worker)
        return True, 'Service startup change committed and verified before interruption.'
    restore_before(worker, before)
    before['phase'] = 'rolled_back'
    worker.save(journal, before)
    publish(worker)
    return False, 'Interrupted startup change rolled back. Refresh before retrying.'


def runtime_apply(worker, payload):
    if not isinstance(payload,dict) or set(payload)!={'service','operation','revision'} or payload['operation'] not in ('start','stop','restart','reload') or payload['service'] not in {row[0] for row in worker.service_monitor().SERVICES}:
        raise ValueError('Invalid service runtime request.')
    current=selected(worker,payload['service'])
    if not current or payload['operation'] not in current.get('runtime_actions',[]) or current.get('runtime_revision')!=payload['revision']:
        raise ValueError('Service state changed or this runtime action is protected. Refresh before applying.')
    journal=worker.root/str(worker.operation['id'])/'service-runtime-before.json'
    before={'service':payload['service'],'operation':payload['operation'],'unit_revision':current['unit_revision'],'state':current['state'],'startup':current['startup'],'pid':current['pid'],'phase':'prepared'}
    worker.save(journal,before)
    worker.progress('backup','Recorded service state and startup settings before the runtime action.')
    try:
        worker.progress('apply','Applying '+payload['operation']+' to '+payload['service']+'.')
        command(['/usr/bin/systemctl',payload['operation'],'--',payload['service']])
        before['phase']='applied';worker.save(journal,before)
        worker.progress('verification','Verifying systemd runtime state and unchanged startup setting.')
        verify_runtime_result(worker,before)
        before['phase']='committed';worker.save(journal,before)
    except Exception as error:
        worker.save(journal.with_name('service-runtime-error.json'),{'error':str(error),'details':getattr(error,'details',{})})
        try:publish(worker)
        except Exception:pass
        raise ValueError('Service action stopped. Inspect the private service-runtime-error.json journal and refresh status. The command may have changed the service; no inverse command was issued.') from None
    try:publish(worker);worker.service_monitor().publish(worker.a)
    except Exception:pass
    return {'message':payload['service']+' '+payload['operation']+' completed. Systemd state verified; automatic startup was preserved. Application reachability is checked separately.'}


def verify_runtime_result(worker,before):
    actual=selected(worker,before['service'])
    expected='inactive' if before['operation']=='stop' else 'active'
    if not actual or actual.get('unit_revision')!=before['unit_revision'] or actual['state']!=expected or actual['startup']!=before['startup']:
        raise ValueError('Service state, startup setting or unit definition changed unexpectedly.')


def runtime_recover(worker,identifier):
    journal=worker.root/str(identifier)/'service-runtime-before.json'
    if not journal.exists():return False,'Runtime action interrupted before its command was recorded. Refresh service status.'
    worker.a.trusted_chain(journal);worker.a.root_owned(journal,True)
    before=json.loads(journal.read_text())
    if before.get('phase')=='committed':
        try:verify_runtime_result(worker,before)
        except ValueError:
            publish(worker)
            return False,'The recorded runtime action finished, but the service changed afterward. Refresh and review its current state; no command was repeated.'
        publish(worker)
        return True,'Service runtime action committed and verified before interruption.'
    publish(worker)
    return False,'Service action interrupted. Refresh status and inspect the private journal; the command was not repeated or reversed.'


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    root = Path('/usr/local/libexec/asdesk-agent')
    modules = []
    for name in ('agent', 'service_monitor'):
        path = root/(name+'.py')
        for part in (path, *path.parents):
            info = part.lstat()
            if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
                raise SystemExit('Untrusted service runtime path.')
        spec = importlib.util.spec_from_file_location('asdig_startup_'+name, path)
        module = importlib.util.module_from_spec(spec)
        sys.modules[spec.name] = module
        spec.loader.exec_module(module)
        modules.append(module)
    agent, monitor = modules
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(types.SimpleNamespace(a=agent, service_monitor=lambda: monitor))
    print('Startup service inventory published.')
