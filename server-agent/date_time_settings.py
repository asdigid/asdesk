"""Server clock inventory and timezone changes with guarded recovery."""
import datetime
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from zoneinfo import ZoneInfo

ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


class ClockCommandError(ValueError):
    def __init__(self, args, result):
        super().__init__('Date and time service command failed. Inspect the private operation journal.')
        self.details = {'command': args, 'returncode': result.returncode, 'stderr': result.stderr[-8192:]}


def command(args):
    result = subprocess.run(args, capture_output=True, text=True, timeout=30, env=ENV)
    if result.returncode:
        raise ClockCommandError(args, result)
    return result.stdout.strip()


def zones():
    values = set(command(['/usr/bin/timedatectl', 'list-timezones']).splitlines()) | {'UTC'}
    if any(not re.fullmatch(r'[A-Za-z0-9_+/-]{1,100}', value) or '..' in value or value.startswith('/') for value in values):
        raise ValueError('Unexpected system timezone inventory.')
    return sorted(values)


def inventory():
    raw = command(['/usr/bin/timedatectl', 'show', '--property=Timezone', '--property=NTPSynchronized', '--property=NTP', '--property=LocalRTC'])
    properties = dict(line.split('=', 1) for line in raw.splitlines() if '=' in line)
    if any(properties.get(key) not in ('yes', 'no') for key in ('NTPSynchronized', 'NTP', 'LocalRTC')):
        raise ValueError('Clock synchronization status is unavailable.')
    choices = zones()
    zone = properties.get('Timezone', '')
    if zone not in choices:
        raise ValueError('Current server timezone requires administrator review.')
    now = datetime.datetime.now(datetime.timezone.utc)
    state = {'timezone': zone, 'ntp_enabled': properties['NTP'] == 'yes', 'synchronized': properties['NTPSynchronized'] == 'yes', 'local_rtc': properties['LocalRTC'] == 'yes'}
    state['revision'] = hashlib.sha256(json.dumps({'timezone': zone, 'local_rtc': state['local_rtc']}, sort_keys=True).encode()).hexdigest()
    return dict(state, timezones=choices, utc_time=now.isoformat(), local_time=now.astimezone(ZoneInfo(zone)).isoformat(), checked_at=now.isoformat())


def publish(agent, value=None):
    value = inventory() if value is None else value
    expression = "JSON_EXTRACT("+agent.sql_text(json.dumps(value))+",'$')"
    agent.sql("INSERT INTO server_settings_states (id,facts,checked_at) VALUES (1,JSON_OBJECT('date_time',"+expression+",'timezone',"+agent.sql_text(value['timezone'])+"),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE facts=JSON_SET(JSON_REMOVE(facts,'$.date_time_error'),'$.date_time',"+expression+",'$.timezone',"+agent.sql_text(value['timezone'])+")")
    return value


def restore_before(before):
    current = inventory()
    if current['timezone'] not in (before['previous'], before['proposed']) or current['local_rtc'] != before['local_rtc']:
        raise ValueError('Clock settings changed outside this operation. Automatic rollback refused.')
    if current['timezone'] != before['previous']:
        command(['/usr/bin/timedatectl', 'set-timezone', before['previous']])
    if inventory()['timezone'] != before['previous']:
        raise ValueError('Timezone rollback needs administrator review.')


def apply(worker, payload):
    if not isinstance(payload, dict) or set(payload) != {'timezone', 'revision'}:
        raise ValueError('Invalid timezone change request.')
    current = inventory()
    if not isinstance(payload['timezone'], str) or payload['timezone'] not in current['timezones'] or current['revision'] != payload['revision']:
        raise ValueError('Timezone changed or the selected timezone is unavailable. Refresh before applying.')
    if current['timezone'] == payload['timezone']:
        return {'message': 'The server already uses this timezone.'}
    before = {'previous': current['timezone'], 'proposed': payload['timezone'], 'local_rtc': current['local_rtc'], 'phase': 'prepared'}
    journal = worker.root/str(worker.operation['id'])/'date-time-before.json'
    worker.save(journal, before)
    worker.progress('backup', 'Saved the current timezone for recovery.')
    try:
        worker.progress('apply', 'Changing the system timezone.')
        command(['/usr/bin/timedatectl', 'set-timezone', payload['timezone']])
        worker.progress('verification', 'Verifying the selected system timezone.')
        verified = inventory()
        if verified['timezone'] != payload['timezone'] or verified['local_rtc'] != current['local_rtc']:
            raise ValueError('Timezone verification failed.')
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(worker.root/str(worker.operation['id'])/'date-time-error.json', getattr(error, 'details', {'error': str(error)}))
        try:
            restore_before(before)
        except Exception as rollback_error:
            worker.save(worker.root/str(worker.operation['id'])/'date-time-rollback-error.json', getattr(rollback_error, 'details', {'error': str(rollback_error)}))
            raise
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
        try:
            publish(worker.a)
        except Exception:
            pass
        raise ValueError('Timezone change failed and was rolled back.') from None
    message = 'System timezone changed to '+payload['timezone']+'. PHP and application timezone settings are configured separately.'
    try:
        publish(worker.a, verified)
    except Exception:
        message += ' Refresh clock status to update the panel.'
    return {'message': message}


def recover(worker, identifier):
    journal = worker.root/str(identifier)/'date-time-before.json'
    if not journal.exists():
        return False, 'Date and time operation interrupted before changes were recorded. Refresh before retrying.'
    worker.a.trusted_chain(journal)
    worker.a.root_owned(journal, True)
    before = json.loads(journal.read_text())
    if before['phase'] == 'committed':
        publish(worker.a)
        return True, 'Timezone change was committed and verified before interruption.'
    restore_before(before)
    before['phase'] = 'rolled_back'
    worker.save(journal, before)
    publish(worker.a)
    return False, 'Interrupted timezone change rolled back. Refresh before retrying.'


if __name__ == '__main__':
    if os.geteuid() or sys.argv[1:] != ['--publish']:
        raise SystemExit('Run as root with --publish.')
    path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid or info.st_mode & 0o022:
            raise SystemExit('Untrusted agent path.')
    spec = importlib.util.spec_from_file_location('asdig_time_agent', path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    publish(agent)
    print('Date and time inventory published.')
