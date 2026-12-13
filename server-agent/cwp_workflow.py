"""Private, checkpointed CWP migration runbook using the existing recovery operations."""
import fcntl
import json
import os
from pathlib import Path
import re
import shutil
import tempfile

import agent


def save(run, state):
    fd, name = tempfile.mkstemp(prefix='.workflow-', dir=run)
    try:
        with os.fdopen(fd, 'w') as output:
            json.dump(state, output, indent=2)
            output.flush()
            os.fsync(output.fileno())
        os.replace(name, run / 'workflow.json')
    finally:
        Path(name).unlink(missing_ok=True)


def unique_destinations(kind, entries, destination):
    seen = {}
    label = {'database': 'Database', 'mail': 'Mailbox', 'dns': 'DNS zone'}[kind]
    for entry in entries:
        value = entry[destination]
        if value in seen:
            raise ValueError(f"{label} destination '{value}' is mapped more than once: "
                             f"{seen[value]} and {entry['path']}. "
                             "Choose a different destination or leave one source unmapped.")
        seen[value] = entry['path']


def initialize(recovery, mapping, prefix="cwp-run-"):
    with recovery.archive_source(mapping) as source:
        data = json.load(source)
    required = {'archive', 'sha256', 'account', 'website_prefix'}
    if not isinstance(data, dict) or not required <= data.keys() or set(data) - required - {'database', 'mail', 'dns'}:
        raise ValueError('Invalid migration mapping fields.')
    if not re.fullmatch(r'[a-f0-9]{64}', data['sha256']):
        raise ValueError('Use the archive checksum from cwp-plan.')
    archive = Path(data['archive'])
    target = recovery.cwp_target(data['account'])
    with recovery.archive_source(archive) as source:
        if recovery.digest(source) != data['sha256']:
            raise ValueError('Archive checksum differs from the migration plan.')
        inventory = recovery.cwp_inventory(source, data['website_prefix'])
    if not data['website_prefix'] or not inventory['selected_website_prefix']:
        raise ValueError('Choose the website prefix before starting the workflow.')
    for kind, key, destination in [('database', 'database_candidates', 'suffix'),
                                   ('mail', 'maildir_candidates', 'mailbox'), ('dns', 'dns_candidates', 'zone')]:
        entries = data.setdefault(kind, [])
        fields = {'path', destination} | ({'administrator'} if kind == 'dns' else set())
        optional = {'source_database'} if kind == 'database' else set()
        if not isinstance(entries, list) or len(entries) > 100:
            raise ValueError('Invalid component mapping.')
        paths = {item['path'] for item in inventory[key]}
        for item in entries:
            if (not isinstance(item, dict) or not fields <= item.keys() or set(item) - fields - optional
                    or item['path'] not in paths or not isinstance(item[destination], str) or not item[destination]):
                raise ValueError('Select a source component from the migration plan and provide its destination.')
            if kind == 'database' and not re.fullmatch(r'[a-z][a-z0-9_]{0,31}', item['suffix']):
                raise ValueError('Invalid database suffix.')
            if kind == 'dns' and (type(item['administrator']) is not int or item['administrator'] < 1):
                raise ValueError('Choose an active administrator for DNS operations.')
        unique_destinations(kind, entries, destination)
    run = Path(tempfile.mkdtemp(prefix=prefix, dir=agent.STATE))
    state = {'mapping': data, 'target': target, 'steps': {}}
    save(run, state)
    return {'run': str(run), **state}


def stage_component(recovery, mapping, target, kind, item):
    with recovery.archive_source(Path(mapping['archive'])) as source:
        if recovery.digest(source) != mapping['sha256']:
            raise ValueError('Archive checksum changed.')
        stage = Path(tempfile.mkdtemp(prefix='cwp-component-', dir=agent.STATE))
        try:
            payload = stage / 'payload'
            payload.mkdir(mode=0o700)
            component = recovery.stage_cwp_component(source, payload, kind, item['path'])
            receipt = {'mode': 'cwp-component-stage', 'sha256': mapping['sha256'], 'target': target,
                       'component': component, 'staging_directory': str(stage), 'payload_directory': str(payload)}
            agent.create_file(stage / '.asdig-component-receipt.json', json.dumps(receipt, indent=2), 0o600)
        except BaseException:
            shutil.rmtree(stage)
            raise
    return {'staging_directory': str(stage)}


def operation_status(identifier):
    if type(identifier) is not int or identifier < 1:
        raise ValueError('Invalid DNS operation ID.')
    return agent.sql('SELECT status FROM dns_operations WHERE id=' + str(identifier))


def execute(recovery, state, step, path, publish=None):
    mapping, target, steps = state['mapping'], state['target'], state['steps']
    account = mapping['account']

    def done(name):
        record = steps.get(name, {})
        if record.get('status') != 'complete':
            raise ValueError('Complete ' + name + ' first.')
        return record['result']

    if step == 'publish':
        for kind in ('database', 'mail'):
            for index in range(len(mapping[kind])):
                done(f'{kind}:{index+1}')
        if publish is not None:
            return publish()
        return recovery.publish_cwp_website(Path(mapping['archive']), account, mapping['website_prefix'], mapping['sha256'])
    if step == 'rollback':
        return recovery.rollback_cwp_website(Path(done('publish')['journal']))
    if step in ('before', 'after'):
        done('publish')
        if steps.get('rollback', {}).get('status') == 'complete':
            raise ValueError('This website has been rolled back.')
        return recovery.cwp_readiness(account, step, path)
    if step == 'finish':
        if steps.get('rollback', {}).get('status') == 'complete':
            raise ValueError('A rolled-back workflow cannot be signed off.')
        if done('after')['web_status'] != 'checks_passed':
            raise ValueError('Run the after-cutover report and resolve the web checks.')
        for index in range(len(mapping['dns'])):
            operation = done(f'dns-apply:{index+1}')['operation_id']
            if operation_status(operation) != 'completed':
                raise ValueError('Wait for the DNS operation to complete successfully.')
        return {'signed_off': True, 'manual_application_and_mail_checks': 'confirmed by operator'}
    match = re.fullmatch(r'(stage-(?:database|mail|dns)|database|mail|dns-preview|dns-result|dns-apply):(100|[1-9][0-9]?)', step)
    if not match:
        raise ValueError('Unknown migration step.')
    action, index = match[1], int(match[2])
    kind = 'dns' if action.startswith('dns-') else action.removeprefix('stage-')
    if index > len(mapping[kind]):
        raise ValueError('Component index is outside the mapping.')
    item = mapping[kind][index-1]
    if action.startswith('stage-'):
        return stage_component(recovery, mapping, target, kind, item)
    stage = Path(done(f'stage-{kind}:{index}')['staging_directory'])
    if kind == 'database':
        return recovery.import_cwp_database(stage, item['suffix'], item.get('source_database'))
    if kind == 'mail':
        return recovery.import_cwp_mailbox(stage, item['mailbox'])
    review = None if action == 'dns-preview' else done(f'dns-preview:{index}')['operation_id']
    if action == 'dns-apply':
        preview = done(f'dns-result:{index}')
        if preview['operation_id'] != review or preview['status'] != 'completed':
            raise ValueError('Open the completed DNS preview diff before applying.')
    return recovery.cwp_dns_operation('cwp-' + action, stage, item['zone'], item['administrator'], review)


def run_step(recovery, run, step, confirm, path, retry, prefix="cwp-run-", automatic=None):
    if not run.is_absolute() or run.parent != agent.STATE or not re.fullmatch(re.escape(prefix) + r'[a-z0-9_]+', run.name):
        raise ValueError('Use the private run directory printed when the workflow was initialized.')
    agent.trusted_chain(run)
    agent.root_owned(run, True)
    lock = os.open(run / 'workflow.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        path_to_state = run / 'workflow.json'
        agent.root_owned(path_to_state, True)
        state = json.loads(path_to_state.read_text())
        if step == 'status':
            return {'run': str(run), **state}
        target = recovery.cwp_target(state['mapping']['account'])
        if any(target[key] != state['target'][key] for key in ('username', 'domain', 'document_root')):
            raise ValueError('Target account changed. Create a new workflow.')
        if automatic is not None:
            return automatic(state, target)
        return run_locked_step(recovery, run, state, step, confirm, path, retry)
    finally:
        os.close(lock)


def run_locked_step(recovery, run, state, step, confirm, path, retry, publish=None):
    steps = state['steps']
    previous = steps.get(step, {})
    repeatable = step in ('before', 'after') or step.startswith('dns-result:')
    if previous.get('status') == 'complete' and not repeatable:
        if not (retry and step.startswith(('dns-preview:', 'dns-apply:'))
                and operation_status(previous['result']['operation_id']) == 'failed'):
            return previous['result']
    token = {'publish': 'PUBLISH', 'rollback': 'ROLLBACK', 'finish': 'VERIFIED'}.get(step)
    if step.startswith(('database:', 'mail:')):
        token = 'IMPORT'
    if step.startswith('dns-apply:'):
        token = 'RESTORE'
    if token and confirm != token:
        raise ValueError('This step requires --confirm ' + token + '.')
    if previous.get('status') in ('running', 'failed') and token and not retry:
        raise ValueError('Inspect the previous attempt before repeating this step with --retry.')
    validate_step = getattr(recovery, 'validate_workflow_step', None)
    if validate_step is not None:
        validate_step(state, step)
    steps[step] = {'status': 'running'}
    save(run, state)
    try:
        executor = getattr(recovery, 'execute_workflow_step', None)
        result = (executor(recovery, state, step, path, publish, run) if executor is not None
                  else execute(recovery, state, step, path, publish))
    except Exception:
        steps[step] = {'status': 'failed'}
        save(run, state)
        raise
    steps[step] = {'status': 'complete', 'result': result}
    save(run, state)
    return result
