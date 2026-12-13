"""Account lifecycle checkpoints for explicitly requested cPanel migration actions."""
import json
import tempfile
from pathlib import Path

import agent
import cwp_workflow as workflow


def checkpoint(run, state, name, value):
    state.setdefault('lifecycle', {})[name] = value
    workflow.save(run, state)


def account_state(run, state, suspended, reason):
    account = state['mapping']['account']
    with agent.queue_lock('cPanel account lifecycle', foreground=True) as acquired:
        if not acquired:
            raise ValueError('Account lifecycle lock is unavailable. Retry this migration step.')
        for name in ('management.py',):
            module_path = Path(__file__).with_name(name)
            agent.trusted_chain(module_path)
            agent.root_owned(module_path)
        import management

        class MigrationManager(management.Manager):
            def progress(self, stage):
                checkpoint(run, state, 'account_transition', {
                    'status': 'running', 'reason': reason,
                    'action': 'suspend' if suspended else 'resume', 'stage': stage,
                })

        agent.trusted_chain(agent.CONFIG)
        agent.root_owned(agent.CONFIG, True)
        manager = MigrationManager(agent, json.loads(agent.CONFIG.read_text()))
        row = manager.row(account)
        if agent.sql('SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=' + str(account)
                     + " AND status IN ('queued','running')") != '0':
            raise ValueError('Wait for the pending target account operation before retrying.')
        spec, journal, user, tls = manager.trusted_account(row)
        if any(getattr(spec, key) != state['target'][field]
               for key, field in [('username', 'username'), ('domain', 'domain'), ('document_root', 'document_root')]):
            raise ValueError('Target account changed. Create a new workflow.')
        if row['status'] not in ('active', 'ssl_pending', 'suspended'):
            raise ValueError('Choose a provisioned target account.')
        changed = (row['status'] == 'suspended') != suspended
        if changed:
            checkpoint(run, state, 'account_transition', {
                'status': 'running', 'reason': reason,
                'action': 'suspend' if suspended else 'resume', 'account_status': row['status'],
            })
            manager.directory = Path(tempfile.mkdtemp(prefix='lifecycle-configs-', dir=run))
            manager.backup_configs(spec)
            if suspended:
                manager.suspend(row, spec, journal, tls)
            else:
                manager.resume(row, spec, journal, tls)
        actual = manager.row(account)['status']
        if (actual == 'suspended') != suspended:
            raise ValueError('Target account did not reach the requested migration state.')
        checkpoint(run, state, 'account_transition', {
            'status': 'complete', 'reason': reason,
            'action': 'suspend' if suspended else 'resume', 'account_status': actual,
        })
        return actual


def execute(recovery, state, step, path, publish, run):
    if step == 'publish':
        for kind in ('database', 'mail'):
            for index in range(len(state['mapping'][kind])):
                if state['steps'].get(f'{kind}:{index+1}', {}).get('status') != 'complete':
                    raise ValueError(f'Complete {kind}:{index+1} first.')
        if state['steps'].get('rollback', {}).get('status') == 'complete':
            raise ValueError('This website has been rolled back. Create a new workflow.')
        account_state(run, state, True, 'before_publish')
        result = workflow.execute(recovery, state, step, path, publish)
        return {**result, 'account_status': 'suspended'}
    if step == 'before':
        if state['steps'].get('publish', {}).get('status') != 'complete':
            raise ValueError('Complete publish first.')
        if state['steps'].get('rollback', {}).get('status') == 'complete':
            raise ValueError('This website has been rolled back.')
        # trusted_account verifies the published directory and managed configuration
        # before resume verifies PHP identity. HTTPS application probes need a live pool.
        account_state(run, state, False, 'before_cutover_probe')
        try:
            result = workflow.execute(recovery, state, step, path, publish)
        except Exception:
            account_state(run, state, True, 'before_cutover_probe_failed')
            raise
        if result.get('web_status') != 'checks_passed':
            account_state(run, state, True, 'before_cutover_review_required')
            return {**result, 'account_status': 'suspended'}
        return {**result, 'account_status': recovery.cwp_target(state['mapping']['account'])['status']}
    if step == 'rollback':
        if state['steps'].get('publish', {}).get('status') != 'complete':
            raise ValueError('Complete publish first.')
        account_state(run, state, True, 'before_rollback')
        prior = state.get('lifecycle', {}).get('rollback_website', {})
        if prior.get('status') == 'complete':
            result = prior['result']
        else:
            result = workflow.execute(recovery, state, step, path, publish)
            checkpoint(run, state, 'rollback_website', {'status': 'complete', 'result': result})
        status = account_state(run, state, False, 'after_rollback')
        return {**result, 'account_status': status, 'website_rolled_back': True}
    return workflow.execute(recovery, state, step, path, publish)
