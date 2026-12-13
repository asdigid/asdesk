"""Queue panel requests for the installed ASDIG account migration CLI."""
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import sys

import agent
from mongodb_manager import read_json, write_json

INBOX = Path('/var/lib/asdesk-migration-inbox')
JOBS = Path('/var/lib/asdesk-agent/server-migration-jobs')
TOKEN = re.compile(r'[a-f0-9]{32}')
ARCHIVE = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,247}\.tar\.gz')
DIGEST = re.compile(r'[a-f0-9]{64}')
RUNTIME_SECONDS = 14400


def job_directory(token):
    if not isinstance(token, str) or not TOKEN.fullmatch(token):
        raise ValueError('Invalid migration job reference.')
    return JOBS / token


def migration_cli():
    executable = shutil.which('asdesk-server-migration', path='/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin')
    if not executable:
        raise ValueError('Install the ASDIG server migration CLI on this server.')
    path = Path(executable)
    agent.trusted_chain(path)
    return str(path)


def owned_job(token, actor):
    directory = job_directory(token)
    try:
        metadata = read_json(directory / 'request.json')
    except FileNotFoundError:
        raise ValueError('Migration job was not found.') from None
    if metadata['actor'] != actor:
        raise ValueError('Migration job was not found.')
    return directory, metadata


def queue(request, phase):
    migration_cli()
    actor = request['actor']
    if phase == 'preflight':
        archive, digest, account = (request.get(key) for key in ('archive', 'sha256', 'account'))
        if (not isinstance(archive, str) or not ARCHIVE.fullmatch(archive)
                or not isinstance(digest, str) or not DIGEST.fullmatch(digest)
                or type(account) is not int or not 0 < account < 2**63):
            raise ValueError('Enter a valid archive name, SHA-256 digest, and destination account.')
        token = secrets.token_hex(16)
        metadata = {'actor': actor, 'archive': archive, 'sha256': digest, 'account': account}
    else:
        preflight = request.get('preflight')
        directory, metadata = owned_job(preflight, actor)
        if metadata['phase'] != 'preflight' or read_json(directory / 'status.json')['state'] != 'complete':
            raise ValueError('Complete preflight before staging the backup.')
        token = hashlib.sha256(('stage:' + preflight).encode()).hexdigest()[:32]

    agent.trusted_chain(JOBS.parent)
    JOBS.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(JOBS, True)
    directory = job_directory(token)
    try:
        directory.mkdir(mode=0o700)
    except FileExistsError:
        if phase == 'stage':
            owned_job(token, actor)
            return {'job': token}
        raise

    try:
        write_json(directory / 'request.json', {**metadata, 'phase': phase})
        write_json(directory / 'status.json', {'state': 'queued'})
        subprocess.run(
            ['/usr/bin/systemd-run', '--quiet', '--unit=asdig-migration-' + token,
             '--property=Type=exec', f'--property=RuntimeMaxSec={RUNTIME_SECONDS + 30}',
             '--property=UMask=0077', '--', '/usr/bin/python3', __file__, token],
            check=True, capture_output=True, timeout=10,
        )
    except (OSError, subprocess.SubprocessError):
        # A timed-out launcher may already have started the unit. Keep its request
        # so the status page can distinguish a stopped worker from an active one.
        if not (directory / 'status.json').exists():
            raise
    return {'job': token}


def status(request):
    token = request.get('job')
    directory, metadata = owned_job(token, request['actor'])
    result = read_json(directory / 'status.json')
    if result['state'] in ('queued', 'running'):
        unit = subprocess.run(
            ['/usr/bin/systemctl', 'show', '--value', '-p', 'ActiveState', 'asdig-migration-' + token + '.service'],
            capture_output=True, text=True, timeout=5,
        )
        result = read_json(directory / 'status.json')
        if result['state'] in ('queued', 'running') and unit.stdout.strip() not in ('active', 'activating'):
            result = {'state': 'failed', 'message': 'The migration worker stopped. Check the archive and retry preflight.'}
    return {**result, 'phase': metadata['phase']}


def work(token):
    directory = job_directory(token)
    request = read_json(directory / 'request.json')
    write_json(directory / 'status.json', {'state': 'running'})
    try:
        actor = request['actor']
        if agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
            raise ValueError('The initiating administrator is no longer active.')
        phase = request['phase']
        command = [
            migration_cli(), phase, '--archive', str(INBOX / request['archive']),
            '--sha256', request['sha256'], '--account-id', str(request['account']),
        ]
        if phase == 'stage':
            command += ['--admin-id', str(actor)]
        result = subprocess.run(command, capture_output=True, text=True, timeout=RUNTIME_SECONDS)
        if result.returncode != 0:
            detail = result.stderr.strip().removeprefix('Migration stopped: ')
            raise ValueError(detail[:500] or 'The migration CLI stopped without a report.')
        report = json.loads(result.stdout)
        if not isinstance(report, dict) or report.get('destination_account_id') != request['account']:
            raise ValueError('The migration CLI returned an invalid report.')
        write_json(directory / 'status.json', {
            'state': 'complete', 'report': report, 'sha256': request['sha256'],
        })
    except (OSError, ValueError, subprocess.SubprocessError, agent.Refused) as error:
        message = str(error) if type(error) is ValueError else 'Migration failed. Check the archive and server logs.'
        write_json(directory / 'status.json', {'state': 'failed', 'message': message})


if __name__ == '__main__':
    work(sys.argv[1])
