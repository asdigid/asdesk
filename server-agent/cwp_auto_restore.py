"""Run the reviewed CWP restore under the existing workflow lock."""
import json
from pathlib import Path
import secrets
import shutil
import stat
import subprocess
import time

import account_recovery as recovery
import agent
import backup_restore
import cwp_workflow as workflow
import management


def wait_for_dns(operation):
    deadline = time.monotonic() + 300
    while True:
        status = workflow.operation_status(operation)
        if status == 'completed':
            return
        if status not in ('queued', 'running'):
            raise ValueError(f'DNS request #{operation} stopped with status {status or "unknown"}.')
        if time.monotonic() >= deadline:
            raise ValueError(f'DNS request #{operation} is still pending. Retry after it finishes.')
        time.sleep(2)


def publish_result(path, target):
    """Recover the committed exchange if the worker stopped before saving its result."""
    if not path.exists():
        return None
    agent.trusted_chain(path)
    agent.root_owned(path, True)
    complete = path / 'complete.json'
    if complete.exists():
        agent.root_owned(complete, True)
        return json.loads(complete.read_text())
    plan_path = path / 'prepared.json'
    if not plan_path.exists():
        return None
    agent.root_owned(plan_path, True)
    plan = json.loads(plan_path.read_text())
    document = Path(target['document_root'])
    outcome = backup_restore.reconcile({**plan, 'document_root': str(document)})
    if outcome == 'not_applied':
        return None
    if outcome != 'applied':
        raise ValueError(f'Website directory identities need review in {path}.')
    result = {'files': plan['files'], 'bytes': plan['bytes'], 'document_root': str(document),
              'previous_directory': str(document.parent / plan['stage']),
              'target_status': 'suspended', 'journal': str(path)}
    agent.create_file(complete, json.dumps(result), 0o600)
    return result


def ensure_quiet(uid):
    deadline = time.monotonic() + 10
    while True:
        processes = subprocess.run(['/usr/bin/pgrep', '-u', str(uid)], capture_output=True, timeout=10)
        if processes.returncode == 1:
            return
        if processes.returncode != 0 or time.monotonic() >= deadline:
            raise ValueError('Stop active account processes and confirm the account is idle before replacing the website.')
        time.sleep(.5)


def website_destination(worker, state):
    account = state['mapping']['account']
    target = recovery.cwp_target(account)
    if any(target[key] != state['target'][key] for key in ('username', 'domain', 'document_root')):
        raise ValueError('Target account changed. Review the destination again.')
    if agent.sql('SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=' + str(account)
                 + " AND status IN ('queued','running')") != '0':
        raise ValueError('Wait for pending account operations.')
    manager = management.Manager(agent, worker.configuration)
    row = manager.row(account)
    spec, journal, user, tls = manager.trusted_account(row)
    manager.shared_resources(spec)
    management.refuse_mounts([Path(spec.document_root)], Path('/proc/self/mountinfo').read_text())
    parent = Path(spec.document_root).parent.lstat()
    if not stat.S_ISDIR(parent.st_mode) or parent.st_uid != user.pw_uid or parent.st_mode & 0o022:
        raise ValueError('The document root parent must be account-owned and writable only by its owner.')
    return target, manager, row, spec, journal, user, tls


def preflight_website(worker, state):
    with agent.queue_lock('CWP website restore preflight', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The account worker is busy.')
        target, *_ = website_destination(worker, state)
        capacity = min(shutil.disk_usage(agent.STATE).free,
                       shutil.disk_usage(target['document_root']).free)

    mapping = state['mapping']
    with recovery.archive_source(Path(mapping['archive'])) as source:
        if recovery.digest(source) != mapping['sha256']:
            raise ValueError('Archive checksum differs from the reviewed file.')
        worker.progress('migration', 'Checking website files and available staging space.')
        return recovery.scan_cwp_website(source, mapping['website_prefix'], capacity)


def publish_website(worker, run, state):
    mapping = state['mapping']
    account = mapping['account']
    restore = state['automatic_restore']
    with agent.queue_lock('CWP automatic website restore', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The account worker is busy.')
        target, manager, row, spec, journal, user, tls = website_destination(worker, state)
        manager.progress = lambda stage: worker.progress('migration', 'Website restore · ' + stage)
        previous = restore.setdefault('previous_status', row['status'])
        workflow.save(run, state)
        path = Path(restore['website_journal']) if restore.get('website_journal') else None
        if path and row['status'] == 'suspended':
            ensure_quiet(user.pw_uid)
        result = publish_result(path, target) if path else None
        if result is None:
            if row['status'] != 'suspended':
                worker.progress('migration', 'Temporarily suspending the destination account.')
                manager.suspend(row, spec, journal, tls)
            path = agent.STATE / ('cwp-website-' + secrets.token_hex(16))
            restore['website_journal'] = str(path)
            workflow.save(run, state)
            try:
                ensure_quiet(user.pw_uid)
                worker.progress('migration', 'Staging website files and preserving the previous directory.')
                result = recovery.publish_suspended_website(
                    Path(mapping['archive']), account, mapping['website_prefix'], mapping['sha256'],
                    replace_existing=True, journal=path,
                )
            except Exception:
                if (path / 'prepared.json').exists():
                    ensure_quiet(user.pw_uid)
                result = publish_result(path, target)
                if result is None:
                    if previous != 'suspended':
                        resume_account(manager, account, previous)
                    raise
        if previous != 'suspended':
            worker.progress('migration', 'Reactivating the destination account.')
            resume_account(manager, account, previous)
        return result


def resume_account(manager, account, previous):
    row = manager.row(account)
    spec, journal, _, tls = manager.trusted_account(row)
    if row['status'] == previous:
        return
    if row['status'] != 'suspended' or journal.get('suspension', {}).get('previous_stage') != previous:
        raise ValueError('The saved account status changed. Inspect the account before reactivation.')
    manager.resume(row, spec, journal, tls)


def restore(worker, run, state, target, retry):
    if state['steps'].get('rollback', {}).get('status') == 'complete':
        raise ValueError('This website was rolled back. Start a new workflow.')
    if state['steps'].get('finish', {}).get('status') == 'complete':
        raise ValueError('This migration is already signed off.')
    mapping = state['mapping']
    if any(item['administrator'] != worker.operation['requested_by'] for item in mapping['dns']):
        raise ValueError('Run the restore as the administrator who mapped the DNS zones.')
    progress = state.setdefault('automatic_restore', {})
    if progress.get('status') == 'complete':
        return progress
    if progress.get('status') in ('failed', 'running') and not retry:
        raise ValueError('Review the interrupted step before selecting Retry Restore.')

    def mark(step, message):
        progress.update(status='running', step=step)
        workflow.save(run, state)
        worker.progress('migration', message)

    def step(name, token=None, publish=None):
        return workflow.run_locked_step(recovery, run, state, name, token, '/', retry, publish=publish)

    try:
        if state['steps'].get('publish', {}).get('status') != 'complete':
            mark('preflight', 'Checking the destination and reviewed backup checksum.')
            progress['website_preflight'] = preflight_website(worker, state)
            workflow.save(run, state)
        for kind, title in (('database', 'database'), ('mail', 'mailbox')):
            for index in range(1, len(mapping[kind]) + 1):
                name = f'stage-{kind}:{index}'
                mark(name, f'Staging {title} {index} of {len(mapping[kind])}.')
                step(name)
                name = f'{kind}:{index}'
                mark(name, f'Importing {title} {index} of {len(mapping[kind])}.')
                step(name, 'IMPORT')
        mark('publish', 'Preserving the existing website and publishing the reviewed files.')
        step('publish', 'PUBLISH', publish=lambda: publish_website(worker, run, state))
        for index in range(1, len(mapping['dns']) + 1):
            name = f'stage-dns:{index}'
            mark(name, f'Staging DNS zone {index} of {len(mapping["dns"])}.')
            step(name)
            # A finished DNS apply is authoritative for retries, even if a later step failed.
            applied = state['steps'].get(f'dns-apply:{index}', {}).get('result', {})
            if applied and workflow.operation_status(applied['operation_id']) == 'completed':
                continue
            name = f'dns-preview:{index}'
            mark(name, f'Checking the proposed records for DNS zone {index}.')
            wait_for_dns(step(name)['operation_id'])
            step(f'dns-result:{index}')
            name = f'dns-apply:{index}'
            mark(name, f'Applying the reviewed records for DNS zone {index}.')
            wait_for_dns(step(name, 'RESTORE')['operation_id'])
        mark('verify', 'Checking the restored website.')
        readiness = step('before')
        web = readiness['local_web']['state']
        progress['local_web'] = web
        if web not in ('https_responding', 'http_responding', 'target_suspended'):
            raise ValueError('The restored website did not return a successful local response. Open the before-cutover report.')
        progress.update(status='complete', step='complete')
        progress.pop('error', None)
        workflow.save(run, state)
        return progress
    except Exception as error:
        progress.update(status='failed', error=str(error))
        workflow.save(run, state)
        raise ValueError(f"Restore stopped at {progress['step']}: {error}") from error
