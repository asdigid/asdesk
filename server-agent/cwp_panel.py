"""CWP migration requests executed by the existing serialized root worker."""
import json
from pathlib import Path
import re
import sys



def numeric_id(value):
    if isinstance(value, str) and re.fullmatch(r"[1-9][0-9]{0,17}", value):
        return int(value)
    return value


def execute(worker, payload, directory):
    root = Path(__file__).resolve().parent
    for name in ('agent.py', 'account_recovery.py', 'cwp_workflow.py'):
        worker.a.trusted_chain(root / name)
    sys.path.insert(0, str(root))
    import account_recovery as recovery
    import cwp_workflow as workflow
    actor = worker.operation['requested_by']
    if not isinstance(payload, dict):
        raise ValueError('Invalid migration request.')
    action = payload.get('operation')
    if action == 'plan':
        if set(payload) != {'operation', 'archive', 'account'}:
            raise ValueError('Invalid plan fields.')
        payload['account'] = numeric_id(payload['account'])
        archive = Path(payload['archive'])
        if not archive.is_absolute() or '..' in archive.parts or archive.parent != Path('/root/cwp-migration'):
            raise ValueError('Place the private backup directly in /root/cwp-migration/.')
        with recovery.archive_source(archive) as source:
            checksum = recovery.digest(source)
            report = recovery.cwp_plan(source, payload['account'])
        plan = {'archive': str(archive), 'sha256': checksum, 'account': payload['account'], 'report': report}
        worker.save(directory / 'cwp-plan.json', plan)
        return {'plan_id': worker.operation['id'], **plan}

    if action == 'initialize':
        if set(payload) != {'operation', 'plan', 'website_prefix', 'database', 'mail', 'dns'}:
            raise ValueError('Invalid workflow fields.')
        identifier = numeric_id(payload['plan'])
        if type(identifier) is not int or identifier < 1:
            raise ValueError('Choose a completed backup review.')
        found = worker.a.sql("SELECT COUNT(*) FROM server_settings_operations WHERE action='cwp_migration' AND status='succeeded' AND id=" + str(identifier))
        if found != '1':
            raise ValueError('Wait for the backup review to complete.')
        journal = worker.root / str(identifier) / 'cwp-plan.json'
        worker.a.trusted_chain(journal)
        worker.a.root_owned(journal, True)
        plan = json.loads(journal.read_text())
        mapping = {key: plan[key] for key in ('archive', 'sha256', 'account')}
        mapping['website_prefix'] = payload['website_prefix']
        for kind in ('database', 'mail', 'dns'):
            mapping[kind] = payload[kind]
            if not isinstance(mapping[kind], list) or len(mapping[kind]) > 100:
                raise ValueError('Invalid component mappings.')
        for item in mapping['dns']:
            item['administrator'] = actor
        receipt = journal.parent / 'cwp-initialized.json'
        if receipt.exists():
            worker.a.root_owned(receipt, True)
            saved = json.loads(receipt.read_text())
            if saved['mapping'] != mapping:
                raise ValueError('This plan already has a workflow. Review the backup again to create a different mapping.')
            return {'run': saved['run'], 'state': workflow.run_step(recovery, Path(saved['run']), 'status', None, '/', False)}
        mapping_path = directory / 'mapping.json'
        worker.save(mapping_path, mapping)
        result = workflow.initialize(recovery, mapping_path)
        worker.save(receipt, {'run': result['run'], 'mapping': mapping})
        return {'run': result['run'], 'state': result}

    if action == 'step':
        if set(payload) != {'operation', 'run', 'step', 'confirmation', 'retry'}:
            raise ValueError('Invalid migration step fields.')
        if not re.fullmatch(r'cwp-run-[a-z0-9_]{1,32}', payload.get('run', '')):
            raise ValueError('Choose a CWP workflow.')
        run = worker.a.STATE / payload['run']
        step = payload['step']
        if not isinstance(step, str) or not re.fullmatch(
                r'(?:status|restore|publish|rollback|before|after|finish|(?:stage-(?:database|mail|dns)|database|mail|dns-preview|dns-result|dns-apply):(?:100|[1-9][0-9]?))', step):
            raise ValueError('Choose a supported migration step.')
        if type(payload['retry']) is not bool:
            raise ValueError('Invalid retry flag.')
        if step == 'restore':
            if payload['confirmation'] != 'RESTORE':
                raise ValueError('Confirm the selected restore components.')
            worker.a.trusted_chain(root / 'cwp_auto_restore.py')
            import cwp_auto_restore
            try:
                result = workflow.run_step(
                    recovery, run, step, None, '/', payload['retry'],
                    automatic=lambda state, target: cwp_auto_restore.restore(worker, run, state, target, payload['retry']),
                )
            except Exception as error:
                state = workflow.run_step(recovery, run, 'status', None, '/', False)
                return {'run': str(run), 'state': state, 'step': step, 'restore_error': str(error)}
            state = workflow.run_step(recovery, run, 'status', None, '/', False)
            return {'run': str(run), 'state': state, 'step': step, 'output': result}
        if step.startswith('dns-'):
            worker.a.trusted_chain(run)
            worker.a.root_owned(run, True)
            journal = run / 'workflow.json'
            worker.a.root_owned(journal, True)
            state = json.loads(journal.read_text())
            if any(item['administrator'] != actor for item in state['mapping']['dns']):
                raise ValueError('Run DNS steps as the administrator who created this workflow.')
        result = workflow.run_step(recovery, run, step, payload['confirmation'], '/', payload['retry'])
        state = workflow.run_step(recovery, run, 'status', None, '/', False)
        return {'run': str(run), 'state': state, 'step': step, 'output': result}
    raise ValueError('Unsupported migration action.')
