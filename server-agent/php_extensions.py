"""Toggle a fixed set of optional, RPM-owned PHP module INI files with recovery."""
import base64
import datetime
import hashlib
import json
import os
from pathlib import Path
import re

NAMES = ('redis', 'soap', 'ldap', 'apcu', 'imagick', 'memcached', 'mongodb', 'xdebug')
DISABLED = '.asdig-disabled'
LIMIT = 65536


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def runtime(worker, version):
    helper = worker.php_settings()
    binary, fpm, config, _, service = helper.paths(version)
    current = helper.read_version(worker.a, version)
    if not current.get('installed') or not current.get('active') or not current.get('revision') or current.get('error'):
        raise ValueError('Select an active, healthy PHP runtime before changing extensions.')
    return helper, current, binary, fpm, config, service


def checked_file(worker, helper, path):
    helper.trusted_file(worker.a, path)
    if path.stat().st_size > LIMIT:
        raise ValueError('Extension INI exceeds the management limit.')
    return path.read_bytes()


def loader_names(raw):
    names = []
    for line in raw.decode('utf-8').splitlines():
        match = re.match(r'^\s*(?:zend_)?extension\s*=\s*(.*?)\s*$', line, re.I)
        if match:
            value = match[1].split(';', 1)[0].strip().strip('"\'')
            names.append(value)
    return names


def target(worker, helper, packages, version, name, config):
    package = packages.packages(version, name)[0]
    result = helper.command(['/usr/bin/rpm', '-ql', package], check=False)
    if result.returncode:
        raise ValueError('Package not installed. Install this extension first.')
    candidates = [Path(line) for line in result.stdout.splitlines() if Path(line).parent == config/'php.d' and line.endswith('.ini')]
    if len(candidates) != 1 or not re.fullmatch(r'[0-9]{2}-[a-zA-Z0-9_-]+\.ini', candidates[0].name):
        raise ValueError('Package INI layout is not supported for automatic switching.')
    active = candidates[0]
    owner = helper.command(['/usr/bin/rpm', '-qf', str(active), '--qf', '%{NAME}\n']).stdout.strip()
    if owner != package:
        raise ValueError('Extension INI ownership differs from the expected package.')
    disabled = active.with_name(active.name+DISABLED)
    exists = [path.exists() or path.is_symlink() for path in (active, disabled)]
    if sum(exists) != 1:
        raise ValueError('Extension INI is missing or both enabled and disabled copies exist. Administrator review required.')
    source = active if exists[0] else disabled
    raw = checked_file(worker, helper, source)
    expected = [name+'.so', '/opt/remi/php'+version.replace('.', '')+'/root/usr/lib64/php/modules/'+name+'.so']
    names = loader_names(raw)
    if len(names) != 1 or names[0] not in expected:
        raise ValueError('INI contains custom or multiple loader directives. Automatic switching refused.')
    for other in [config/'php.ini', *sorted((config/'php.d').glob('*.ini'))]:
        if other == active:
            continue
        for loader in loader_names(checked_file(worker, helper, other)):
            if Path(loader).name == name+'.so':
                raise ValueError('Another INI also loads this extension. Resolve duplicate configuration first.')
    return active, disabled, source, raw, bool(exists[0])


def revision(current, name, active, raw, enabled):
    return digest(json.dumps({'runtime': current['revision'], 'name': name, 'ini': str(active), 'sha256': digest(raw), 'enabled': enabled}, sort_keys=True).encode())


def collect(worker, version):
    helper, current, binary, fpm, config, _ = runtime(worker, version)
    packages = worker.php_versions()
    info = helper.command([str(fpm), '-i']).stdout
    built_in = json.loads(helper.command([str(binary), '-n', '-r', 'echo json_encode(get_loaded_extensions());']).stdout)
    if not isinstance(built_in, list) or any(not isinstance(name, str) for name in built_in):
        raise ValueError('Built-in extension inventory could not be verified.')
    loaded = {name.lower() for name in current.get('extensions', [])}
    rows = []
    for name in NAMES:
        row = {'extension': name, 'manageable': False}
        try:
            active, _, _, raw, enabled = target(worker, helper, packages, version, name, config)
            in_fpm = bool(re.search(r'^'+re.escape(name)+r'\s*$', info, re.M | re.I))
            if (name in loaded) != enabled or in_fpm != enabled:
                raise ValueError('INI state and CLI/FPM loading differ. Review configuration before switching.')
            row.update({'manageable': True, 'enabled': enabled, 'ini': str(active),
                        'revision': revision(current, name, active, raw, enabled)})
        except Exception as error:
            row['reason'] = str(error)[:300]
        rows.append(row)
    return {'version': version, 'runtime_revision': current['revision'], 'built_in': built_in, 'rows': rows, 'checked_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}


def publish(worker, version):
    value = collect(worker, version)
    expression = "JSON_EXTRACT("+worker.a.sql_text(json.dumps(value))+",'$')"
    worker.a.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('php_extension_controls',"+expression+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(facts,'$.php_extension_controls',"+expression+")")
    return value


def scan(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version'}:
        raise ValueError('Invalid PHP extension inventory request.')
    worker.progress('verification', 'Checking package-owned INI files and CLI/FPM module loading.')
    publish(worker, payload['version'])
    worker.php_settings().publish(worker.a)
    worker.php_versions().publish(worker.a)
    return {'message': 'Optional extension controls refreshed. No configuration changed.'}


def sync_directory(directory):
    descriptor = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)


def move(source, destination):
    # Linking is exclusive: never overwrite a file created outside this operation.
    os.link(source, destination, follow_symlinks=False)
    sync_directory(source.parent)
    source.unlink()
    sync_directory(source.parent)


def verify(worker, version, name, enabled, reload=True):
    helper = worker.php_settings()
    binary, fpm, _, _, service = helper.paths(version)
    helper.command([str(fpm), '-t'])
    probe = helper.command([str(binary), '-r', 'echo extension_loaded("'+name+'") ? "1" : "0";'])
    if probe.stdout.strip() != ('1' if enabled else '0') or probe.stderr.strip():
        raise ValueError('CLI extension loading did not match the requested setting.')
    info = helper.command([str(fpm), '-i'])
    if info.stderr.strip() or bool(re.search(r'^'+re.escape(name)+r'\s*$', info.stdout, re.M | re.I)) != enabled:
        raise ValueError('FPM extension loading did not match the requested setting.')
    if not reload:
        return
    helper.command(['/usr/bin/systemctl', 'reload', service])
    if helper.command(['/usr/bin/systemctl', 'is-active', service]).stdout.strip() != 'active':
        raise ValueError('FPM is not active after changing the extension.')


def rollback(worker, before, verify_after=True):
    helper = worker.php_settings()
    _, _, config, _, _ = helper.paths(before['version'])
    name, filename = before['extension'], before['filename']
    if name not in NAMES or not re.fullmatch(r'[0-9]{2}-[a-zA-Z0-9_-]+\.ini', filename):
        raise ValueError('Invalid extension recovery journal.')
    active = config/'php.d'/filename
    disabled = active.with_name(active.name+DISABLED)
    source, destination = (active, disabled) if before['enabled_before'] else (disabled, active)
    for path in (source, destination):
        worker.a.trusted_chain(path.parent)
        if path.exists() or path.is_symlink():
            if digest(checked_file(worker, helper, path)) != before['sha256']:
                raise ValueError('Extension INI changed externally. Automatic rollback refused.')
    if source.exists():
        if destination.exists():
            destination.unlink()
            sync_directory(source.parent)
    elif destination.exists():
        move(destination, source)
    else:
        raise ValueError('Extension INI was removed externally. Inspect the private recovery backup.')
    if verify_after:
        verify(worker, before['version'], name, before['enabled_before'])


def refresh(worker, version):
    worker.php_settings().publish(worker.a)
    worker.php_versions().publish(worker.a)
    publish(worker, version)


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'version', 'extension', 'enabled', 'revision'} or payload['extension'] not in NAMES or type(payload['enabled']) is not bool:
        raise ValueError('Invalid optional PHP extension change.')
    current = collect(worker, payload['version'])
    row = next(item for item in current['rows'] if item['extension'] == payload['extension'])
    if not row.get('manageable') or row.get('revision') != payload['revision']:
        raise ValueError('Extension configuration changed or cannot be managed. Refresh extension controls and review again.')
    if row['enabled'] == payload['enabled']:
        raise ValueError('The extension already has this setting. Refresh controls.')
    helper, runtime_state, _, _, config, _ = runtime(worker, payload['version'])
    active, disabled, source, raw, enabled = target(worker, helper, worker.php_versions(), payload['version'], payload['extension'], config)
    if revision(runtime_state, payload['extension'], active, raw, enabled) != payload['revision']:
        raise ValueError('Extension configuration changed during validation. Refresh controls.')
    before = {'version': payload['version'], 'extension': payload['extension'], 'filename': active.name,
              'enabled_before': enabled, 'sha256': digest(raw), 'previous': base64.b64encode(raw).decode(), 'phase': 'prepared'}
    journal = worker.root/str(worker.operation['id'])/'php-extension-before.json'
    worker.progress('backup', 'Saving a private recovery copy of the extension INI.')
    worker.save(journal, before)
    try:
        worker.progress('php', 'Changing the package-owned INI scan state.')
        move(source, disabled if enabled else active)
        before['phase'] = 'changed'
        worker.save(journal, before)
        worker.progress('verification', 'Verifying CLI/FPM loading and reloading the active FPM service.')
        verify(worker, payload['version'], payload['extension'], payload['enabled'])
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('php-extension-error.json'), {'error': str(error), 'details': getattr(error, 'details', {})})
        try:
            rollback(worker, before)
            before['phase'] = 'rolled_back'
            worker.save(journal, before)
            refresh(worker, payload['version'])
        except Exception as recovery_error:
            worker.save(journal.with_name('php-extension-rollback-error.json'), {'error': str(recovery_error)})
            raise ValueError('Extension change stopped and automatic rollback requires administrator review. Inspect the private PHP extension journal.') from None
        raise ValueError('Extension change failed. The previous setting was restored and FPM verified. Inspect the private PHP extension journal.') from None
    refresh(worker, payload['version'])
    return {'message': 'PHP '+payload['version']+' '+payload['extension']+(' enabled' if payload['enabled'] else ' disabled')+'. CLI/FPM loading verified and active FPM reloaded. Test applications using this runtime.'}


def recover(worker, identifier):
    journal = worker.root/str(identifier)/'php-extension-before.json'
    if not journal.exists():
        return False, 'Extension change interrupted before configuration was recorded. Refresh controls.'
    worker.a.trusted_chain(journal)
    worker.a.root_owned(journal, True)
    before = json.loads(journal.read_text())
    if before.get('phase') == 'committed':
        verify(worker, before['version'], before['extension'], not before['enabled_before'])
        refresh(worker, before['version'])
        return True, 'PHP extension change verified after interruption.'
    rollback(worker, before)
    before['phase'] = 'rolled_back'
    worker.save(journal, before)
    refresh(worker, before['version'])
    return False, 'Interrupted PHP extension change rolled back and FPM verified. Refresh controls before retrying.'


def verify_batch(worker, records, proposed):
    for index, record in enumerate(records):
        verify(worker,record['version'],record['extension'],not record['enabled_before'] if proposed else record['enabled_before'],reload=index==len(records)-1)


def rollback_batch(worker, before):
    failures=[]
    for record in reversed(before['records']):
        try:rollback(worker,record,verify_after=False)
        except Exception as error:failures.append(str(error))
    if failures:raise ValueError('Some extension files changed externally; automatic rollback requires review. '+' '.join(failures))
    verify_batch(worker,before['records'],False)


def apply_batch(worker,payload):
    if not isinstance(payload,dict) or set(payload)!={'version','changes'} or not isinstance(payload['changes'],list) or not 1<=len(payload['changes'])<=len(NAMES):
        raise ValueError('Invalid PHP extension batch.')
    changes=payload['changes']
    for change in changes:
        if not isinstance(change,dict) or set(change)!={'extension','enabled','revision'} or change['extension'] not in NAMES or type(change['enabled']) is not bool:
            raise ValueError('Invalid extension selection in batch.')
    if len({change['extension'] for change in changes})!=len(changes):raise ValueError('Duplicate extension selection.')
    current=collect(worker,payload['version'])
    rows={row['extension']:row for row in current['rows']}
    for change in changes:
        row=rows[change['extension']]
        if not row.get('manageable') or row.get('revision')!=change['revision'] or row['enabled']==change['enabled']:
            raise ValueError('Extension state changed since review. Refresh and review the batch again.')
    helper,runtime_state,_,_,config,_=runtime(worker,payload['version'])
    records=[];moves=[]
    for change in changes:
        active,disabled,source,raw,enabled=target(worker,helper,worker.php_versions(),payload['version'],change['extension'],config)
        if revision(runtime_state,change['extension'],active,raw,enabled)!=change['revision']:
            raise ValueError('PHP configuration changed during batch validation.')
        records.append({'version':payload['version'],'extension':change['extension'],'filename':active.name,'enabled_before':enabled,'sha256':digest(raw),'previous':base64.b64encode(raw).decode()})
        moves.append((source,disabled if enabled else active))
    before={'version':payload['version'],'records':records,'phase':'prepared'}
    journal=worker.root/str(worker.operation['id'])/'php-extension-batch-before.json'
    worker.progress('backup','Saving recovery copies for every selected extension.')
    worker.save(journal,before)
    try:
        worker.progress('php','Applying the reviewed extension settings together.')
        for source,destination in moves:move(source,destination)
        before['phase']='changed';worker.save(journal,before)
        worker.progress('verification','Checking every selected module and reloading FPM once.')
        verify_batch(worker,records,True)
        before['phase']='committed';worker.save(journal,before)
    except Exception as error:
        worker.save(journal.with_name('php-extension-batch-error.json'),{'error':str(error)})
        try:
            rollback_batch(worker,before);before['phase']='rolled_back';worker.save(journal,before);refresh(worker,payload['version'])
        except Exception as recovery_error:
            worker.save(journal.with_name('php-extension-batch-rollback-error.json'),{'error':str(recovery_error)})
            raise ValueError('Extension batch stopped; automatic rollback requires administrator review. Inspect the private batch journal.') from None
        raise ValueError('Extension batch failed. Previous settings were restored and FPM verified.') from None
    refresh(worker,payload['version'])
    return {'message':'PHP '+payload['version']+': '+str(len(records))+' extension settings applied. CLI/FPM verified and FPM reloaded. Test dependent applications.'}


def recover_batch(worker,identifier):
    journal=worker.root/str(identifier)/'php-extension-batch-before.json'
    if not journal.exists():return False,'Extension batch interrupted before changes were recorded. Refresh controls.'
    worker.a.trusted_chain(journal);worker.a.root_owned(journal,True)
    before=json.loads(journal.read_text())
    if before.get('phase')=='committed':
        verify_batch(worker,before['records'],True);refresh(worker,before['version'])
        return True,'Extension batch verified after interruption.'
    rollback_batch(worker,before);before['phase']='rolled_back';worker.save(journal,before);refresh(worker,before['version'])
    return False,'Interrupted extension batch rolled back. Refresh controls before retrying.'
