"""Bounded server-side cutover checks; DNS writes and sign-off remain explicit."""
import fcntl
import json
import os
from pathlib import Path
import time

import agent

INTERVAL = 30
MAX_POLLS = 60
MESSAGES = {
    'checking_before': 'Checking the published website and reactivating the account for HTTPS verification.',
    'checking_after': 'Checking the website and public DNS after cutover.',
    'waiting_for_dns_review': 'Review and apply the selected DNS changes to continue automatic verification.',
    'waiting_for_dns': 'Waiting for DNS. Rechecking automatically every 30 seconds for up to 30 minutes.',
    'dns_timeout': 'DNS is still pending. Automatic checking paused after 30 minutes. Use Recheck Verification when DNS is ready.',
    'review_required': 'Verification needs review. Resolve the reported checks, then select Recheck Verification.',
    'complete': 'Migration complete. Automated verification passed. Test application data and mail, then Confirm Done.',
    'cancelled': 'Migration cancellation was requested. Automatic verification has stopped.',
    'confirmed': 'Migration complete. Done has been confirmed.',
}


def tick(panel, run):
    """Read decisions and execute checkpoints under the existing workflow lock."""
    recovery = panel.cpanel.ADAPTER

    def advance(state, target):
        steps = state['steps']

        def complete(name):
            return steps.get(name, {}).get('status') == 'complete'

        def outcome(name):
            state['automation'] = {'state': name, 'message': MESSAGES[name]}
            panel.cpanel.workflow.save(run, state)
            return state['automation']

        def check(name):
            return panel.cpanel.workflow.run_locked_step(recovery, run, state, name, None, '/', False)

        if steps.get('rollback', {}).get('status') in ('running', 'failed', 'complete') or state.get('cancel_requested') or (run/'cancel-requested').exists():
            return outcome('cancelled')
        if complete('finish'):
            return outcome('confirmed')
        if not complete('publish'):
            return outcome('review_required')
        if not complete('before') or steps['before'].get('result', {}).get('web_status') != 'checks_passed':
            outcome('checking_before')
            if check('before').get('web_status') != 'checks_passed':
                return outcome('review_required')
        if (run/'cancel-requested').exists():
            return outcome('cancelled')
        if recovery.cwp_target(state['mapping']['account'])['status'] == 'suspended':
            return outcome('review_required')
        for index in range(len(state['mapping']['dns'])):
            name = f'dns-apply:{index+1}'
            if not complete(name):
                return outcome('waiting_for_dns_review')
            status = panel.cpanel.workflow.operation_status(steps[name]['result']['operation_id'])
            if status == 'failed':
                return outcome('review_required')
            if status != 'completed':
                return outcome('waiting_for_dns')
        outcome('checking_after')
        after = check('after')
        if (run/'cancel-requested').exists():
            return outcome('cancelled')
        if after.get('web_status') == 'checks_passed':
            return outcome('complete')
        checks = after.get('web_checks', {})
        if checks.get('local_https') == 'passed' and checks.get('public_web_dns') != 'passed':
            return outcome('waiting_for_dns')
        return outcome('review_required')

    return panel.cpanel.workflow.run_step(recovery, run, 'auto-checks', None, '/', False,
                                         panel.cpanel.RUN_PREFIX, automatic=advance)


def drive(panel, run, actor, job_path, *, sleep=time.sleep, polls=MAX_POLLS):
    # A separate lock stops two jobs from launching overlapping DNS polling loops.
    fd = os.open(run/'auto-checks.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w') as lock:
        try:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return {'state': 'already_running', 'message': 'Automatic verification is already running for this migration.'}
        for attempt in range(polls):
            if agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
                raise ValueError('The initiating administrator is no longer active.')
            panel.write_json(job_path/'status.json', {'state': 'running',
                             'message': 'Running automatic migration verification. DNS changes and Confirm Done require your review.'})
            try:
                report = tick(panel, run)
            except BlockingIOError:
                if (run/'cancel-requested').exists():
                    return {'state': 'cancelled', 'message': MESSAGES['cancelled']}
                raise
            panel.write_json(job_path/'status.json', {'state': 'running', 'automation': report, 'message': report['message']})
            if report['state'] != 'waiting_for_dns':
                return report
            if attempt + 1 < polls:
                sleep(INTERVAL)
        # Store the timeout only if cancellation/sign-off has not superseded the loop.
        def paused(state, target):
            if state.get('cancel_requested') or state['steps'].get('rollback', {}).get('status') in ('running', 'failed', 'complete'):
                name = 'cancelled'
            elif state['steps'].get('finish', {}).get('status') == 'complete':
                name = 'confirmed'
            else:
                name = 'dns_timeout'
            state['automation'] = {'state': name, 'message': MESSAGES[name]}
            panel.cpanel.workflow.save(run, state)
            return state['automation']
        return panel.cpanel.workflow.run_step(panel.cpanel.ADAPTER, run, 'auto-checks', None, '/', False,
                                             panel.cpanel.RUN_PREFIX, automatic=paused)


def request_cancel(panel, run):
    """Signal polling first, then record cancellation after any current probe finishes."""
    marker = run/'cancel-requested'
    if not marker.exists():
        try:
            agent.create_file(marker, 'Cancellation requested by an authenticated administrator.\n', 0o600)
        except FileExistsError:
            pass
    agent.root_owned(marker, True)
    fd = os.open(run/'workflow.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        source = run/'workflow.json'
        agent.root_owned(source, True)
        state = json.loads(source.read_text())
        state['cancel_requested'] = True
        state['automation'] = {'state': 'cancelled', 'message': MESSAGES['cancelled']}
        panel.cpanel.workflow.save(run, state)
