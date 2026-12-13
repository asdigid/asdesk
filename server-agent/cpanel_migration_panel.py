"""Queue cPanel migration actions requested by the ASDIG administrator panel."""
import fcntl
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tarfile

sys.path.insert(0, str(Path(__file__).resolve().parent))
import agent
import cpanel_migration as cpanel
from mongodb_manager import private_directory, read_json, write_json

INBOX = Path('/var/lib/asdesk-cpanel-inbox')
JOBS = agent.STATE / 'cpanel-panel-jobs'
UNIT = 'asdig-cpanel-panel-'
TOKEN = re.compile(r'[a-f0-9]{32}')
RUN = re.compile(r'[a-z0-9_]{8}')
ARCHIVE = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,239}\.(?:tar(?:\.gz)?|tgz)')
STEP = re.compile(r'(?:(?:stage-(?:database|mail|dns)|database|mail|dns-(?:preview|result|apply)):(?:100|[1-9][0-9]?)|publish|rollback|before|after|finish)')
MAPPINGS = {'database': ('database_candidates', 'suffix'), 'mail': ('maildir_candidates', 'mailbox'),
            'dns': ('dns_candidates', 'zone')}


def directory(root, token, pattern, prefix=''):
    if not isinstance(token, str) or not pattern.fullmatch(token):
        raise ValueError('Invalid migration reference.')
    path = root / (prefix + token)
    agent.trusted_chain(path)
    return path


def job(token, actor):
    path = directory(JOBS, token, TOKEN)
    try:
        metadata = read_json(path / 'request.json')
    except FileNotFoundError:
        raise ValueError('Migration job was not found.') from None
    if metadata['actor'] != actor:
        raise ValueError('Migration job was not found.')
    return path, metadata


def run_path(token):
    path = directory(agent.STATE, token, RUN, cpanel.RUN_PREFIX)
    agent.root_owned(path, True)
    return path


def run_status(token, diff=None):
    state = read_json(run_path(token) / 'workflow.json')
    allowed_results = ('operation_id', 'zone', 'status', 'web_status', 'web_checks', 'signed_off', 'account_status', 'website_rolled_back')
    steps = {name: {'status': entry['status'],
                     'result': {key: entry['result'][key] for key in allowed_results if key in entry.get('result', {})}}
             for name, entry in state['steps'].items()}
    operation_ids = {entry['result'].get('operation_id') for name, entry in steps.items()
                     if name.startswith(('dns-preview:', 'dns-apply:'))}
    operation_ids = sorted(value for value in operation_ids if type(value) is int and value > 0)
    if operation_ids:
        rows = agent.sql('SELECT id,status FROM dns_operations WHERE id IN (' + ','.join(map(str, operation_ids)) + ')')
        statuses = dict(row.split('\t') for row in rows.splitlines())
        for name, entry in steps.items():
            if name.startswith(('dns-preview:', 'dns-apply:')):
                entry['result']['status'] = statuses.get(str(entry['result'].get('operation_id')), 'unknown')
    if isinstance(diff, str) and re.fullmatch(r'dns-result:(?:100|[1-9][0-9]?)', diff) and diff in steps:
        steps[diff]['result']['diff'] = state['steps'][diff].get('result', {}).get('diff')
    return {'id': token, 'account': state['mapping']['account'],
            'target': {key: state['target'][key] for key in ('username', 'domain')},
            'account_status': cpanel.recovery.cwp_target(state['mapping']['account'])['status'],
            'automation': {key: state.get('automation', {}).get(key) for key in ('state', 'message')},
            'mapping': {kind: [{destination: entry[destination]} for entry in state['mapping'][kind]]
                        for kind, (_, destination) in MAPPINGS.items()},
            'steps': steps}


def queue(request):
    phase, actor = request['operation'], request['actor']
    metadata = {'phase': phase, 'actor': actor}
    if phase == 'plan':
        archive, account, prefix = (request.get(key) for key in ('archive', 'account', 'prefix'))
        if (not isinstance(archive, str) or not ARCHIVE.fullmatch(archive)
                or (account is not None and (type(account) is not int or not 0 < account < 10**18))
                or (prefix is not None and (not isinstance(prefix, str) or len(prefix) > 512))):
            raise ValueError('Choose a destination account and enter a valid archive filename.')
        metadata.update(archive=archive, account=account, prefix=prefix)
    elif phase == 'initialize':
        plan, _ = job(request.get('plan'), actor)
        result = read_json(plan / 'status.json')
        if result.get('state') != 'complete' or 'plan' not in result:
            raise ValueError('Complete archive inspection before creating a run.')
        selections = request.get('selections')
        if not isinstance(selections, dict) or set(selections) != set(MAPPINGS):
            raise ValueError('Choose valid component mappings.')
        mapping = dict(result['plan']['mapping'])
        account = request.get('account', mapping['account'])
        cpanel.recovery.cwp_target(account)
        mapping['account'] = account
        for kind, (candidates, destination) in MAPPINGS.items():
            mapping[kind] = []
            entries = selections[kind]
            if not isinstance(entries, dict) or len(entries) > 100:
                raise ValueError('Choose at most 100 mappings for each component type.')
            for index, value in entries.items():
                if (not re.fullmatch(r'[0-9]{1,4}', index) or int(index) >= len(result['plan'][candidates])
                        or not isinstance(value, str) or not 0 < len(value) <= 255):
                    raise ValueError('Choose a source component and a valid destination.')
                candidate = result['plan'][candidates][int(index)]
                if kind == 'dns' and value != candidate['zone']:
                    raise ValueError('The destination zone must match the archived zone.')
                entry = {'path': candidate['path'], destination: value}
                if kind == 'database':
                    entry['source_database'] = candidate['source_database']
                if kind == 'dns':
                    entry['administrator'] = actor
                mapping[kind].append(entry)
            cpanel.workflow.unique_destinations(kind, mapping[kind], destination)
        metadata.update(mapping=mapping, plan=request['plan'])
    elif phase == 'step':
        run, step = request.get('run'), request.get('step')
        run_path(run)
        if not isinstance(step, str) or not STEP.fullmatch(step):
            raise ValueError('Choose a valid migration checkpoint.')
        metadata.update(run=run, step=step, confirmation=request.get('confirmation'),
                        retry=request.get('retry') is True)
    else:
        raise ValueError('Unknown migration request.')

    private_directory(JOBS)
    token = secrets.token_hex(16)
    path = JOBS / token
    path.mkdir(mode=0o700)
    upload = request.get('upload')
    if upload is not None:
        if phase != 'plan' or not isinstance(upload, str) or not TOKEN.fullmatch(upload):
            raise ValueError('Invalid migration upload reference.')
        from database_restore import copy_upload
        try:
            with (path / 'archive').open('xb') as output:
                os.fchmod(output.fileno(), 0o600)
                copy_upload(upload, output)
                output.flush()
                os.fsync(output.fileno())
        except Exception:
            (path / 'archive').unlink(missing_ok=True)
            path.rmdir()
            raise
        metadata['uploaded_archive'] = str(path / 'archive')
    write_json(path / 'request.json', metadata)
    write_json(path / 'status.json', {'state': 'queued'})
    try:
        subprocess.run(
            ['/usr/bin/systemd-run', '--quiet', '--unit=' + UNIT + token, '--property=Type=exec',
             '--property=UMask=0077', '--property=RuntimeMaxSec=14400', '--',
             '/usr/bin/python3', '-IB', __file__, token],
            check=True, capture_output=True, timeout=10,
        )
    except (OSError, subprocess.SubprocessError) as error:
        if not isinstance(error, subprocess.TimeoutExpired):
            write_json(path / 'status.json', {'state': 'failed', 'message': 'Could not start the migration worker.'})
    return {'job': token}


def status(request):
    path, metadata = job(request.get('job'), request['actor'])
    result = read_json(path / 'status.json')
    if result['state'] in ('queued', 'running'):
        unit = subprocess.run(
            ['/usr/bin/systemctl', 'show', '--value', '-p', 'ActiveState', UNIT + path.name + '.service'],
            capture_output=True, text=True, timeout=5,
        )
        result = read_json(path / 'status.json')
        if result['state'] in ('queued', 'running') and unit.stdout.strip() not in ('active', 'activating'):
            result = {'state': 'failed', 'message': 'The worker stopped. Review the checkpoint before retrying.'}
    if 'plan' in result:
        plan = result['plan']
        result = {**result, 'plan': {**plan, 'mapping': {key: plan['mapping'][key] for key in ('sha256', 'account')}}}
    return {**result, 'phase': metadata['phase'], 'run': result.get('run', metadata.get('run'))}


def inspect(request):
    archive = Path(request['uploaded_archive']) if 'uploaded_archive' in request else INBOX / request['archive']
    if not archive.is_file():
        raise ValueError('Archive was not found in the cPanel migration inbox.')
    target = cpanel.recovery.cwp_target(request['account']) if request['account'] else None
    with cpanel.recovery.archive_source(archive) as source:
        checksum = cpanel.recovery.digest(source)
        report = cpanel.inventory(source, request['prefix'])
    if len(json.dumps(report)) > 768 * 1024:
        raise ValueError('The archive inventory exceeds the panel review limit.')
    if any(len(report[key]) > 100 for key, _ in MAPPINGS.values()):
        raise ValueError('The archive has more than 100 candidates of one component type.')
    required = sum(entry['bytes'] for entry in report['website_candidates'] + report['database_candidates']
                   + report['maildir_candidates'] + report['dns_candidates'])
    import shutil
    capacity = shutil.disk_usage(agent.STATE).free
    php = []
    for version in report['php_versions']:
        executable = Path('/opt/remi/php' + version.replace('.', '') + '/root/usr/bin/php')
        php.append({'version': version, 'installed': executable.is_file()})
    compatibility = {'archive_bytes': archive.stat().st_size, 'component_bytes': required,
                     'free_bytes': capacity, 'space_ready': capacity >= required * 2 + 1024**3,
                     'php': php, 'manual_components': report['manual_components']}
    if target:
        raw = agent.sql('SELECT php_version FROM hosting_accounts WHERE id=' + str(request['account']))
        compatibility['destination_php'] = raw
        compatibility['php_matches'] = not report['php_versions'] or set(report['php_versions']) == {raw}
    return {**report, 'compatibility': compatibility,
            'target': {key: target[key] for key in ('username', 'domain')} if target else None,
            'mapping': {'archive': str(archive), 'sha256': checksum, 'account': request['account'],
                        'website_prefix': report['selected_website_prefix'], 'database': [], 'mail': [], 'dns': []}}


def initialize(path, request):
    plan = directory(JOBS, request['plan'], TOKEN)
    lock = os.open(plan / 'initialize.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lock, 'r+') as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        receipt = plan / 'run.json'
        if receipt.exists():
            return read_json(receipt)['run']
        mapping = path / 'mapping.json'
        write_json(mapping, request['mapping'])
        result = cpanel.workflow.initialize(cpanel.ADAPTER, mapping, cpanel.RUN_PREFIX)
        run = Path(result['run']).name.removeprefix(cpanel.RUN_PREFIX)
        write_json(receipt, {'run': run})
        return run


def work(token):
    path = directory(JOBS, token, TOKEN)
    request = read_json(path / 'request.json')
    write_json(path / 'status.json', {'state': 'running'})
    try:
        actor = request['actor']
        if agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
            raise ValueError('The initiating administrator is no longer active.')
        phase = request['phase']
        result = {}
        if phase == 'plan':
            result['plan'] = inspect(request)
        elif phase == 'initialize':
            result['run'] = initialize(path, request)
        else:
            run = run_path(request['run'])
            if request['step'] == 'rollback' and request['confirmation'] == 'ROLLBACK':
                helper = Path(__file__).with_name('cpanel_auto_checks.py')
                agent.trusted_chain(helper)
                agent.root_owned(helper)
                import cpanel_auto_checks
                cpanel_auto_checks.request_cancel(sys.modules[__name__], run)
            cpanel.workflow.run_step(cpanel.ADAPTER, run, request['step'],
                                     request['confirmation'], '/', request['retry'], cpanel.RUN_PREFIX)
            if request['step'] in ('publish', 'before', 'after') or request['step'].startswith('dns-apply:'):
                helper = Path(__file__).with_name('cpanel_auto_checks.py')
                agent.trusted_chain(helper)
                agent.root_owned(helper)
                import cpanel_auto_checks
                report = cpanel_auto_checks.drive(sys.modules[__name__], run, actor, path)
                result.update(automation=report, message=report['message'])
        write_json(path / 'status.json', {'state': 'complete', **result})
    except (ValueError, OSError, KeyError, EOFError, tarfile.TarError, subprocess.SubprocessError, agent.Refused) as error:
        print(f'cPanel migration job {token}: {error}', file=sys.stderr)
        message = str(error)[:400] if type(error) is ValueError else 'Migration stopped. Check the archive and private worker journal.'
        if request.get('phase') == 'step':
            try:
                state = read_json(run_path(request['run']) / 'workflow.json')
                account_status = cpanel.recovery.cwp_target(state['mapping']['account'])['status']
                message = (message[:270] + ' Account state: ' + account_status
                           + '. Review this attempt before retrying. Undoing a publish requires explicit rollback.')
            except Exception:
                message = message[:310] + ' Account state could not be verified. Check User Accounts before continuing.'
        write_json(path / 'status.json', {'state': 'failed', 'message': message})


if __name__ == '__main__':
    work(sys.argv[1])
