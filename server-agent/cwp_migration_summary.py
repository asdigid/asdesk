#!/usr/bin/env python3
"""Publish an allowlisted view of the private Stage 14 CWP journals."""
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile
import time

sys.path.insert(0, str(Path(__file__).resolve().parent))
import agent

RUN_NAME = re.compile(r'cwp-run-([a-z0-9_]{8})')
CHECKPOINTS = {'complete': 'Complete', 'failed': 'Failed', 'running': 'Running'}
DNS_STATES = {'queued': 'Queued', 'running': 'Running', 'completed': 'Complete', 'failed': 'Failed'}
LIMIT = 20
OUTPUT = Path('/run/asdesk-cwp-migration')
BACKUP_DIRECTORY = Path('/root/cwp-migration')
BACKUP_NAME = re.compile(r'[a-zA-Z0-9][a-zA-Z0-9._-]*\.(?:tar\.gz|tgz|tar)')
BACKUP_LIMIT = 200


def checkpoint(steps, name):
    return CHECKPOINTS.get(steps.get(name, {}).get('status'), 'Pending')


def count_statuses(statuses):
    if not statuses:
        return 'Not mapped'
    return ', '.join(f'{statuses.count(status)} {status.lower()}' for status in dict.fromkeys(statuses))


def dns_operation_ids(steps, count):
    for action in ('dns-preview', 'dns-apply'):
        for index in range(1, count + 1):
            entry = steps.get(f'{action}:{index}', {})
            operation = entry.get('result', {}).get('operation_id')
            if entry.get('status') == 'complete' and type(operation) is int and 0 < operation < 10**18:
                yield operation


def dns_states(journals):
    ids = {operation for _, _, state in journals
           for operation in dns_operation_ids(state['steps'], len(state['mapping']['dns']))}
    if not ids:
        return {}
    try:
        agent.trusted_chain(agent.DB_CONFIG)
        agent.root_owned(agent.DB_CONFIG, True)
        rows = agent.sql('SELECT id,status FROM dns_operations WHERE id IN (' + ','.join(map(str, sorted(ids))) + ')')
        return {int(key): DNS_STATES.get(status, 'Unknown')
                for key, status in (row.split('\t') for row in rows.splitlines())}
    except (agent.Refused, OSError, ValueError, subprocess.TimeoutExpired):
        return {}


def summarize(name, updated, state, dns):
    mapping, target, steps = state['mapping'], state['target'], state['steps']
    username = target['username']
    account_id = mapping['account']
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username) or type(account_id) is not int or not 0 < account_id < 10**18:
        raise ValueError('Invalid destination identity.')

    def readiness(phase):
        status = checkpoint(steps, phase)
        if status != 'Complete':
            return status
        result = steps[phase].get('result', {}).get('web_status')
        return {'checks_passed': 'Web checks passed', 'review_required': 'Review required'}.get(result, 'Unknown')

    def dns_progress(action, index):
        key = f'{action}:{index}'
        status = checkpoint(steps, key)
        if status != 'Complete':
            return status
        operation = steps[key].get('result', {}).get('operation_id')
        return dns.get(operation, 'Unknown')

    return {
        'id': RUN_NAME.fullmatch(name)[1],
        'updated_at': datetime.fromtimestamp(updated, timezone.utc).strftime('%Y-%m-%d %H:%M:%S'),
        'account': username,
        'account_id': account_id,
        'checks': {
            'Website publishing': checkpoint(steps, 'publish'),
            'Database imports': count_statuses([checkpoint(steps, f'database:{i + 1}') for i in range(len(mapping['database']))]),
            'Mailbox imports': count_statuses([checkpoint(steps, f'mail:{i + 1}') for i in range(len(mapping['mail']))]),
            'DNS previews': count_statuses([dns_progress('dns-preview', i + 1) for i in range(len(mapping['dns']))]),
            'DNS applies': count_statuses([dns_progress('dns-apply', i + 1) for i in range(len(mapping['dns']))]),
            'Before cutover': readiness('before'),
            'After cutover': readiness('after'),
            'Website rollback': checkpoint(steps, 'rollback'),
            'Operator sign-off': checkpoint(steps, 'finish'),
        },
    }


def collect(state_dir):
    agent.trusted_chain(state_dir)
    agent.root_owned(state_dir, True)
    candidates = []
    skipped = 0
    for run in state_dir.iterdir():
        if not RUN_NAME.fullmatch(run.name):
            continue
        journal = run / 'workflow.json'
        try:
            agent.root_owned(run, True)
            agent.root_owned(journal, True)
            info = journal.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_size > 4 * 1024 * 1024:
                raise ValueError('Invalid journal.')
            candidates.append((info.st_mtime, journal))
        except (agent.Refused, OSError, ValueError):
            skipped += 1

    journals = []
    for updated, journal in sorted(candidates, reverse=True)[:LIMIT]:
        try:
            state = json.loads(journal.read_text())
            if not isinstance(state['steps'], dict) or any(
                not isinstance(entry, dict) or not isinstance(entry.get('result', {}), dict)
                for entry in state['steps'].values()
            ) or any(not isinstance(state['mapping'][kind], list) or len(state['mapping'][kind]) > 100
                     for kind in ('database', 'mail', 'dns')):
                raise ValueError('Invalid journal.')
            journals.append((journal.parent.name, updated, state))
        except (OSError, TypeError, ValueError, KeyError):
            skipped += 1

    dns = dns_states(journals)
    summaries = []
    for name, updated, state in journals:
        try:
            summaries.append(summarize(name, updated, state, dns))
        except (KeyError, TypeError, ValueError):
            skipped += 1
    return {'version': 1, 'generated_at': int(time.time()), 'runs': summaries, 'skipped': skipped}


def collect_backups(directory):
    backups = []
    try:
        agent.trusted_chain(directory)
        with os.scandir(directory) as entries:
            for entry in entries:
                if not BACKUP_NAME.fullmatch(entry.name):
                    continue
                try:
                    info = entry.stat(follow_symlinks=False)
                except FileNotFoundError:
                    continue
                if (stat.S_ISREG(info.st_mode) and info.st_uid == 0
                        and not info.st_mode & 0o077 and info.st_size <= 128 * 1024**3):
                    backups.append((info.st_mtime_ns, entry.name))
    except FileNotFoundError:
        return []
    except (agent.Refused, OSError):
        return None
    return [name for _, name in sorted(backups, reverse=True)[:BACKUP_LIMIT]]


def main():
    agent.trusted_chain(OUTPUT)
    summary = collect(agent.STATE)
    summary['backups'] = collect_backups(BACKUP_DIRECTORY)
    fd, name = tempfile.mkstemp(prefix='.summary-', dir=OUTPUT)
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(summary, stream)
            os.fchmod(stream.fileno(), 0o640)
        os.replace(name, OUTPUT / 'summary.json')
    finally:
        Path(name).unlink(missing_ok=True)


if __name__ == '__main__':
    main()
