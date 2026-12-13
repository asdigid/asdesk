"""Postfix RCPT policy for the rolling per-login submission limit."""
import concurrent.futures
import json
import os
from pathlib import Path
import re
import socket
import sqlite3
import tempfile
import threading
import time

CONFIG = Path('/etc/asdesk-sending-limits.json')
OVERRIDES = Path('/etc/asdesk-sending-limits-mailboxes.json')
WINDOW = 3600
MAX_LIMIT = 100000
MAX_FIELDS = 96
MAX_LINE = 4096
ALLOW = 'DUNNO'
RETRY = '451 4.7.1 ASDIG submission quota is temporarily unavailable'
LIMITED = '451 4.7.1 ASDIG hourly recipient limit reached; try again later'


def validate_limit(limit):
    if type(limit) is not int or not 0 <= limit <= MAX_LIMIT:
        raise ValueError('Choose an integer recipient limit from 0 to 100000.')
    return limit


def read_overrides():
    try:
        overrides = json.loads(OVERRIDES.read_text())
    except FileNotFoundError:
        return {}
    if not isinstance(overrides, dict):
        raise ValueError('Invalid mailbox sending limits.')
    return overrides


def read_limit(login):
    overrides = read_overrides()
    if login in overrides:
        return validate_limit(overrides[login])
    return validate_limit(json.loads(CONFIG.read_text())['recipients_per_hour'])


def save_policy(path, value):
    fd, temporary = tempfile.mkstemp(prefix='.' + path.name + '-', dir=path.parent)
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(value, stream, sort_keys=True)
            stream.write('\n')
            os.fchmod(stream.fileno(), 0o644)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        Path(temporary).unlink(missing_ok=True)


def consume(database, login, limit, now):
    with sqlite3.connect(database, timeout=3) as conn:
        conn.execute('BEGIN IMMEDIATE')
        conn.execute('DELETE FROM counters WHERE second <= ?', (now - WINDOW,))
        (total,) = conn.execute('SELECT coalesce(sum(count), 0) FROM counters WHERE login = ?', (login,)).fetchone()
        if total >= limit:
            return LIMITED
        conn.execute('INSERT INTO counters VALUES (?, ?, 1) ON CONFLICT(login, second) DO UPDATE SET count = count + 1',
                     (login, now))
        return ALLOW


def action(database, fields):
    if fields.get('request') != 'smtpd_access_policy' or fields.get('protocol_state') != 'RCPT':
        return ALLOW
    login = fields.get('sasl_username', '').strip().lower()
    if not login:
        return ALLOW
    if not re.fullmatch(r'[^\s\x00-\x1f\x7f]{1,320}', login):
        return RETRY
    try:
        limit = read_limit(login)
        return consume(database, login, limit, int(time.time())) if limit else ALLOW
    except (OSError, sqlite3.Error, ValueError, KeyError, TypeError):
        return RETRY


def handle(client, database, capacity):
    try:
        with client, client.makefile('rb') as stream:
            client.settimeout(30)
            while True:
                fields = {}
                for _ in range(MAX_FIELDS):
                    line = stream.readline(MAX_LINE + 1)
                    if not line or len(line) > MAX_LINE or not line.endswith(b'\n'):
                        return
                    if line == b'\n':
                        break
                    key, separator, value = line[:-1].partition(b'=')
                    if not separator:
                        return
                    fields[key.decode('ascii')] = value.decode('utf-8')
                else:
                    return
                client.sendall(('action='+action(database, fields)+'\n\n').encode('ascii'))
    except (OSError, UnicodeError):
        pass
    finally:
        capacity.release()


def initialize(database):
    with sqlite3.connect(database) as conn:
        conn.execute('PRAGMA journal_mode=WAL')
        conn.execute('CREATE TABLE IF NOT EXISTS counters (login TEXT, second INTEGER, count INTEGER, PRIMARY KEY(login, second))')
        conn.execute('CREATE INDEX IF NOT EXISTS counters_second ON counters(second)')


def main():
    if int(os.environ.get('LISTEN_PID', '0')) != os.getpid() or os.environ.get('LISTEN_FDS') != '1':
        raise SystemExit('Start the daemon with its systemd socket.')
    database = Path(os.environ['STATE_DIRECTORY']) / 'counts.sqlite3'
    initialize(database)
    capacity = threading.BoundedSemaphore(64)
    with socket.socket(fileno=3) as listener, concurrent.futures.ThreadPoolExecutor(max_workers=64) as pool:
        while True:
            capacity.acquire()
            try:
                client, _ = listener.accept()
                pool.submit(handle, client, database, capacity)
            except BaseException:
                capacity.release()
                raise


if __name__ == '__main__':
    main()
