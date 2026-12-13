#!/usr/bin/env python3
"""Check local ASDIG services and publish a dashboard snapshot."""
import argparse
from datetime import datetime, timezone
from email.message import EmailMessage
from email.utils import format_datetime
import fcntl
import json
import os
from pathlib import Path
import re
import socket
import ssl
import stat
import subprocess
import tempfile
import time
import uuid

ROOT = Path('/var/lib/asdesk-health')
CONFIG = Path('/etc/asdesk/service-health.json')
CHECKS = {
    'http': 'HTTP',
    'https': 'HTTPS',
    'database': 'MariaDB',
    'dns': 'DNS',
    'smtp': 'SMTP',
    'imap': 'IMAP',
}
THRESHOLD = 3
PORT_DEFAULTS = {'http_port': 80, 'https_port': 2087, 'smtp_port': 25, 'imap_port': 143}
ADDRESS = re.compile(r'[A-Za-z0-9][A-Za-z0-9._+%-]{0,63}@[A-Za-z0-9.-]+\.[A-Za-z0-9-]+')
HOST = re.compile(r'(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?')


def now():
    return datetime.now(timezone.utc).replace(microsecond=0)


def config():
    settings = json.loads(CONFIG.read_text())
    settings.setdefault('http_host', settings['web_host'])
    imap_tls_host = settings.get('imap_tls_host')
    if imap_tls_host is not None and (not isinstance(imap_tls_host, str) or not HOST.fullmatch(imap_tls_host)):
        raise ValueError('Invalid imap_tls_host. Enter a fully qualified DNS name.')
    for key in ('web_host', 'http_host', 'dns_zone'):
        if not isinstance(settings[key], str) or not HOST.fullmatch(settings[key]):
            raise ValueError(f'Invalid {key}. Enter a fully qualified DNS name.')
    for key, default in PORT_DEFAULTS.items():
        port = settings.setdefault(key, default)
        if type(port) is not int or not 1 <= port <= 65535:
            raise ValueError(f'Invalid {key}. Enter a port from 1 to 65535.')
    disabled = settings.setdefault('disabled_checks', [])
    if not isinstance(disabled, list) or any(not isinstance(key, str) or key not in CHECKS for key in disabled):
        raise ValueError('disabled_checks must be a list of probe names: ' + ', '.join(CHECKS))
    if type(settings['alerts_enabled']) is not bool:
        raise ValueError('alerts_enabled must be true or false.')
    for key in ('recipient', 'sender'):
        if settings[key] is not None and not ADDRESS.fullmatch(settings[key]):
            raise ValueError(f'Invalid {key} email address.')
    if settings['alerts_enabled'] and not settings['recipient']:
        raise ValueError('Set a recipient before enabling alerts.')
    return settings


def command(args, timeout=5, **kwargs):
    return subprocess.run(args, capture_output=True, text=True, timeout=timeout, **kwargs)


def web(settings, secure):
    scheme = 'https' if secure else 'http'
    port = settings[scheme + '_port']
    host = settings['web_host' if secure else 'http_host']
    result = command(['/usr/bin/curl', '-q', '--noproxy', '*', '--max-time', '4',
                      '--connect-to', f'{host}:{port}:127.0.0.1:{port}',
                      '-sS', '-o', '/dev/null', '-w', '%{http_code}', f'{scheme}://{host}:{port}/'])
    if result.returncode == 60:
        return False, 'Certificate verification failed.'
    if result.returncode:
        return False, f'Connection check failed (curl {result.returncode}).'
    code = result.stdout.strip()
    return code.isdigit() and 200 <= int(code) < 400, f'HTTP {code}'


def database():
    result = command(['/usr/bin/mariadb', '--defaults-extra-file=/root/asdesk/database.cnf',
                      '--connect-timeout=3', '--batch', '--skip-column-names',
                      'asdesk_panel', '-e', 'SELECT 1'])
    if result.returncode == 0 and result.stdout.strip() == '1':
        return True, 'Authenticated query succeeded.'
    return False, 'Authenticated query failed.'


def dns(zone):
    result = command(['/usr/bin/dig', '-r', '@127.0.0.1', zone + '.', 'SOA',
                      '+norecurse', '+time=2', '+tries=1', '+noall', '+answer', '+comments'])
    if result.returncode == 0 and 'status: NOERROR' in result.stdout and re.search(
            r'^' + re.escape(zone) + r'\.\s+\d+\s+IN\s+SOA\s', result.stdout, re.MULTILINE | re.IGNORECASE):
        return True, 'Local SOA query succeeded.'
    return False, 'Local resolver returned no matching SOA.'


def read_greeting(connection, expected, deadline):
    response = bytearray()
    while len(response) < len(expected):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise TimeoutError('Protocol greeting timed out.')
        connection.settimeout(remaining)
        block = connection.recv(len(expected) - len(response))
        if not block:
            break
        response.extend(block)
    return response == expected


def greeting(port, expected, tls_host=None):
    deadline = time.monotonic() + 3
    with socket.create_connection(('127.0.0.1', port), timeout=3) as connection:
        if tls_host is None:
            healthy = read_greeting(connection, expected, deadline)
        else:
            context = ssl.create_default_context()
            with context.wrap_socket(connection, server_hostname=tls_host) as encrypted:
                healthy = read_greeting(encrypted, expected, deadline)
    if healthy:
        return True, 'Verified TLS and IMAP greeting.' if tls_host else 'Protocol greeting received.'
    return False, 'Unexpected protocol greeting.'


def sample(settings):
    probes = {
        'http': lambda: web(settings, False),
        'https': lambda: web(settings, True),
        'database': database,
        'dns': lambda: dns(settings['dns_zone']),
        'smtp': lambda: greeting(settings['smtp_port'], b'220'),
        'imap': lambda: greeting(settings['imap_port'], b'* OK', settings.get('imap_tls_host')),
    }
    readings = {}
    for name, probe in probes.items():
        if name in settings['disabled_checks']:
            continue
        try:
            readings[name] = probe()
        except (TimeoutError, subprocess.TimeoutExpired):
            readings[name] = (False, 'Probe timed out.')
        except ssl.SSLCertVerificationError:
            readings[name] = (False, 'IMAPS certificate verification failed.')
        except ssl.SSLError:
            readings[name] = (False, 'IMAPS TLS handshake failed.')
        except OSError:
            readings[name] = (False, 'Listener or probe command unavailable.')
    return readings


def targets(settings):
    return {
        'http': f'{settings["http_host"]}:{settings["http_port"]} (loopback)',
        'https': f'{settings["web_host"]}:{settings["https_port"]} (loopback)',
        'database': 'asdesk_panel · local MariaDB client',
        'dns': f'{settings["dns_zone"]} SOA · 127.0.0.1:53',
        'smtp': f'127.0.0.1:{settings["smtp_port"]}',
        'imap': f'127.0.0.1:{settings["imap_port"]}' + (' (TLS)' if settings.get('imap_tls_host') else ''),
    }


def reconcile_targets(state, endpoints, disabled, timestamp):
    for key, endpoint in endpoints.items():
        current = state['checks'].get(key)
        if current is None:
            continue
        previous = current.get('target', endpoint)
        if key not in disabled and previous == endpoint:
            continue
        status = 'Disabled' if key in disabled else 'Target changed'
        for incident in state['incidents']:
            if incident['check'] == key and incident['closed_at'] is None:
                incident.update(closed_at=timestamp, outcome=status)
        state['outbox'] = [event for event in state['outbox'] if event['check'] != key]
        del state['checks'][key]


def save(path, data, mode):
    fd, temporary = tempfile.mkstemp(dir=path.parent)
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(data, stream)
            os.fchmod(stream.fileno(), mode)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        Path(temporary).unlink(missing_ok=True)


def maintenance_checks(epoch):
    path = ROOT / 'maintenance/windows.json'
    try:
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError:
        return set()
    with os.fdopen(descriptor, 'rb') as stream:
        if not stat.S_ISREG(os.fstat(stream.fileno()).st_mode):
            raise ValueError('Maintenance schedule must be a regular file.')
        content = stream.read(65537)
    if len(content) > 65536:
        raise ValueError('Maintenance schedule is too large.')
    windows = json.loads(content)
    if not isinstance(windows, list) or len(windows) > 50:
        raise ValueError('Invalid maintenance schedule.')
    active = set()
    for window in windows:
        starts, ends, checks = window['starts'], window['ends'], window['checks']
        if type(starts) is not int or type(ends) is not int or not isinstance(checks, list):
            raise ValueError('Invalid maintenance window.')
        if starts <= epoch < ends:
            active.update(check for check in checks if isinstance(check, str) and check in CHECKS)
    return active


def update(state, readings, timestamp, alert, maintenance=frozenset()):
    muted_events = [event for event in state['outbox'] if event['check'] in maintenance]
    muted_down_ids = {event['id'] for event in muted_events if event['event'] == 'down'}
    state['outbox'] = [event for event in state['outbox'] if event['check'] not in maintenance]
    for check, (healthy, detail) in readings.items():
        current = state['checks'].setdefault(check, {'failures': 0})
        incident = next((row for row in state['incidents']
                         if row['check'] == check and row['closed_at'] is None), None)
        muted = check in maintenance
        if incident and muted and incident['id'] + '.down' in muted_down_ids:
            incident.update(alert_recipient=None, maintenance_deferred=True)
        current['failures'] = 0 if healthy else current['failures'] + 1
        current.update(detail=detail, status='Healthy' if healthy else 'Down' if current['failures'] >= THRESHOLD else 'Degraded')
        if healthy:
            current.pop('first_failure', None)
            if incident:
                incident['closed_at'] = timestamp
                if muted or incident.get('maintenance_deferred'):
                    incident['outcome'] = 'Recovered during maintenance' if muted else 'Recovered'
                elif alert and incident['alert_recipient'] == alert:
                    enqueue(state, incident, 'recovered', alert, timestamp, detail)
        else:
            current.setdefault('first_failure', timestamp)
            if incident is None and current['failures'] >= THRESHOLD:
                incident = {'id': uuid.uuid4().hex, 'check': check, 'opened_at': current['first_failure'],
                            'closed_at': None, 'reason': detail, 'alert_recipient': None}
                state['incidents'].insert(0, incident)
                if muted:
                    incident['maintenance_deferred'] = True
                elif alert:
                    incident['alert_recipient'] = alert
                    enqueue(state, incident, 'down', alert, timestamp, detail)
            elif incident and not muted and incident.pop('maintenance_deferred', False) and alert:
                incident['alert_recipient'] = alert
                enqueue(state, incident, 'down', alert, timestamp, detail)
    active = [row for row in state['incidents'] if row['closed_at'] is None]
    resolved = [row for row in state['incidents'] if row['closed_at'] is not None]
    state['incidents'] = active + resolved[:50]


def enqueue(state, incident, event, recipient, timestamp, detail):
    state['outbox'].append({'id': incident['id'] + '.' + event, 'check': incident['check'],
                            'event': event, 'recipient': recipient, 'at': timestamp, 'detail': detail})


def send(settings, recipient, event, subject, body):
    sender = settings['sender'] or 'root@' + settings['web_host']
    message = EmailMessage()
    message['From'] = sender
    message['To'] = recipient
    message['Subject'] = subject
    message['Date'] = format_datetime(now())
    message['Message-ID'] = f'<{event}@{settings["web_host"]}>'
    message.set_content(body)
    result = command(['/usr/sbin/sendmail', '-i', '-f', sender, '--', recipient], 10,
                     input=message.as_string())
    if result.returncode:
        raise RuntimeError(f'Local mail submission failed (exit {result.returncode}).')


def deliver(state, state_path, settings):
    recipient = settings['recipient'] if settings['alerts_enabled'] else None
    if recipient is None:
        if state['outbox']:
            state['outbox'].clear()
            save(state_path, state, 0o600)
        return
    for event in state['outbox'][:10]:
        if event['recipient'] == recipient:
            title = f'{CHECKS[event["check"]]} {event["event"]}'
            try:
                send(settings, recipient, event['id'], f'ASDIG {settings["web_host"]}: {title}',
                     f'{title}\n{event["at"]}\n{event["detail"]}')
            except (RuntimeError, OSError, subprocess.TimeoutExpired):
                print('Local mail submission failed. Pending alerts will retry.', flush=True)
                return
        state['outbox'].remove(event)
        save(state_path, state, 0o600)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--validate', action='store_true')
    parser.add_argument('--test-email', action='store_true')
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Run as root.')
    settings = config()
    if args.validate:
        return
    if args.test_email:
        if not settings['recipient']:
            parser.error('Set recipient in /etc/asdesk/service-health.json first.')
        send(settings, settings['recipient'], uuid.uuid4().hex, 'ASDIG Service Health test',
             'This message verifies the ASDIG health alert delivery path.')
        print('Test email accepted by local mail transport. Verify it arrived in your inbox.')
        return
    state_path = ROOT / 'private/state.json'
    with (ROOT / 'private/lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state = json.loads(state_path.read_text()) if state_path.exists() else {
            'checks': {}, 'incidents': [], 'outbox': []}
        readings = sample(settings)
        timestamp = now().isoformat()
        recipient = settings['recipient'] if settings['alerts_enabled'] else None
        endpoints = targets(settings)
        reconcile_targets(state, endpoints, settings['disabled_checks'], timestamp)
        maintenance = maintenance_checks(int(datetime.fromisoformat(timestamp).timestamp()))
        update(state, readings, timestamp, recipient, maintenance)
        for key in readings:
            state['checks'][key]['target'] = endpoints[key]
        save(state_path, state, 0o600)
        deliver(state, state_path, settings)
        snapshot = {
            'checked_at': timestamp,
            'checked_at_epoch': int(datetime.fromisoformat(timestamp).timestamp()),
            'checks': [
                {'label': label, 'target': endpoints[key], **state['checks'].get(
                    key, {'status': 'Disabled', 'detail': 'Excluded from monitoring.'})}
                for key, label in CHECKS.items()
            ],
            'incidents': [{'label': CHECKS[row['check']], **{key: row[key] for key in
                           ('opened_at', 'closed_at', 'reason')},
                           'outcome': row.get('outcome')} for row in state['incidents'][:20]],
            'alerts_enabled': settings['alerts_enabled'],
            'alerts_pending': len(state['outbox']),
        }
        save(ROOT / 'snapshot.json', snapshot, 0o640)


if __name__ == '__main__':
    main()
