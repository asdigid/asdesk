"""Bounded, read-only Postfix journal event statistics; never exports message content."""
from collections import deque
import datetime
import json
import re
import resource
import subprocess
import tempfile
import time

LIMIT = 50000
MAX_BYTES = 32 * 1024 * 1024
KINDS = ('received', 'sent', 'deferred', 'rejected')
DELIVERY_EVENT_LIMIT = 250
QUEUE_ID = re.compile(r'^([A-Za-z0-9]{5,32}): ')
RECIPIENT = re.compile(r'\bto=<[^<>\s@]+@([A-Za-z0-9.-]{1,253})>')
DELIVERY_STATUS = re.compile(r',\s+status=(sent|deferred|bounced)(?:\s|$)')
DELIVERY_DSN = re.compile(r',\s+dsn=([245]\.[0-9]{1,3}\.[0-9]{1,3}),\s+status=')


def stamp(epoch):
    return datetime.datetime.fromtimestamp(epoch, datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S UTC')


def summarize(lines, end, domains):
    start = end - 86400
    allowed = set(domains)
    periods = {str(hours): {'all': dict.fromkeys(KINDS, 0), 'domains': {name: dict.fromkeys(KINDS, 0) for name in sorted(allowed)}} for hours in (1, 6, 24)}
    events = deque(maxlen=DELIVERY_EVENT_LIMIT)
    event_count = 0
    first = last = None
    scanned = invalid = matched = 0
    for line in lines:
        if scanned >= LIMIT:
            break
        scanned += 1
        try:
            row = json.loads(line)
            epoch = int(row['__REALTIME_TIMESTAMP']) / 1000000
            message = row['MESSAGE']
            identifier = row.get('SYSLOG_IDENTIFIER', '')
            if not isinstance(message, str) or not isinstance(identifier, str):
                raise ValueError('Unsupported journal field')
        except (KeyError, ValueError, TypeError):
            invalid += 1
            continue
        if not start <= epoch <= end:
            continue
        first = epoch if first is None else min(first, epoch)
        last = epoch if last is None else max(last, epoch)
        if not re.fullmatch(r'postfix(?:-[a-zA-Z0-9_-]+)?/[a-zA-Z0-9_-]+', identifier):
            continue
        kind = None
        if identifier.endswith('/smtpd'):
            if re.match(r'NOQUEUE: reject:', message):
                kind = 'rejected'
            elif re.match(r'[A-Za-z0-9]+: client=', message):
                kind = 'received'
        elif identifier.endswith(('/smtp', '/lmtp', '/local', '/virtual')):
            outcome = DELIVERY_STATUS.search(message)
            if outcome:
                kind = outcome.group(1)
        if kind is None:
            continue
        recipient = RECIPIENT.search(message)
        queue_id = QUEUE_ID.match(message)
        dsn = DELIVERY_DSN.search(message)
        events.append({
            'time': stamp(epoch), 'queue_id': queue_id[1] if queue_id and queue_id[1] != 'NOQUEUE' else None,
            'transport': identifier.rsplit('/', 1)[-1], 'outcome': kind,
            'domain': recipient[1].lower() if recipient else None, 'dsn': dsn[1] if dsn else None,
        })
        event_count += 1
        if kind not in KINDS:
            continue
        matched += 1
        # Received SMTP records contain no recipient; do not guess domain attribution.
        recipients = re.findall(r'\bto=<[^<>\s@]+@([^<>\s@]+)>', message)
        domain = recipients[0].lower() if recipients else None
        for hours, bucket in periods.items():
            if epoch < end - int(hours) * 3600:
                continue
            bucket['all'][kind] += 1
            if domain in allowed:
                bucket['domains'][domain][kind] += 1
    return {'status': 'available', 'collected_at': stamp(end), 'window_start': stamp(start), 'window_end': stamp(end),
            'first_observed': stamp(first) if first is not None else None, 'last_observed': stamp(last) if last is not None else None,
            'records_scanned': scanned, 'invalid_records': invalid, 'matched_events': matched, 'limited': False,
            'delivery_events': list(reversed(events)), 'delivery_events_limited': event_count > DELIVERY_EVENT_LIMIT,
            'periods': periods, 'source': 'systemd journal / mail facility / Postfix'}


def limit_output():
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_BYTES, MAX_BYTES))


def collect(domains, end=None):
    end = int(time.time()) if end is None else end
    try:
        with tempfile.TemporaryFile() as output, tempfile.TemporaryFile() as errors:
            result = subprocess.run(['/usr/bin/journalctl', 'SYSLOG_FACILITY=2', '--since=@' + str(end - 86400),
                                     '--until=@' + str(end), '--no-pager', '-n', str(LIMIT + 1), '-o', 'json',
                                     '--output-fields=__REALTIME_TIMESTAMP,SYSLOG_IDENTIFIER,MESSAGE'],
                                    stdout=output, stderr=errors, timeout=20, preexec_fn=limit_output,
                                    env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'})
            if result.returncode:
                raise ValueError('Journal command failed')
            if output.tell() > MAX_BYTES:
                raise ValueError('Journal snapshot exceeds 32 MiB')
            output.seek(0)
            lines = output.read().decode('utf-8').splitlines()
            # journalctl returns the newest N rows; keep the newest LIMIT if capped.
            data = summarize(lines[-LIMIT:], end, domains)
            errors.seek(0)
            data['journal_warning'] = bool(errors.read(1))
            data['limited'] = len(lines) > LIMIT
            return data
    except (OSError, ValueError, UnicodeError, subprocess.TimeoutExpired):
        return {'status': 'unavailable', 'collected_at': stamp(end),
                'message': 'Statistics collection failed or exceeded its safety bound. Inspect the mail journal as root, then run Check Server. No zero totals are assumed.'}
