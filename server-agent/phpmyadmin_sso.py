#!/usr/bin/python3
"""Panel-signed, peer-restricted, expiring MariaDB credentials for client phpMyAdmin."""
import base64
import fcntl
import hashlib
import hmac
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import socket
import struct
import sys
import tempfile
import time

import agent
from database_scope import authorized_actor
from sql_manager import admin_sql
from sql_rules import grant_identifier

STATE = Path('/var/lib/asdesk-agent/phpmyadmin-sso')
KEY = Path('/etc/asdesk-client-pma-sso/key')
TTL = 900

def verify_token(token, key, now):
    if not isinstance(token, str) or len(token) > 4096 or token.count('.') != 1:
        raise ValueError('Invalid token.')
    encoded, signature = token.split('.')
    if not hmac.compare_digest(hmac.new(key, encoded.encode(), hashlib.sha256).hexdigest(), signature):
        raise ValueError('Invalid token.')
    data = json.loads(base64.b64decode(encoded, validate=True))
    if set(data) != {'actor', 'accounts', 'session', 'expires'}:
        raise ValueError('Invalid token fields.')
    if type(data['actor']) is not int or data['actor'] < 1 or type(data['expires']) is not int or not now < data['expires'] <= now + 120:
        raise ValueError('Expired token.')
    if not isinstance(data['session'], str) or not re.fullmatch('[a-f0-9]{64}', data['session']):
        raise ValueError('Invalid session.')
    if not isinstance(data['accounts'], list) or not 1 <= len(data['accounts']) <= 100 or any(type(n) is not int or n < 1 for n in data['accounts']):
        raise ValueError('Invalid accounts.')
    return data

def scope(data):
    if agent.sql('SELECT COUNT(*) FROM panel_maintenance_settings WHERE id=1 AND enabled=1') != '0':
        raise ValueError('Maintenance.')
    result = []
    for account in sorted(set(data['accounts'])):
        if not authorized_actor(agent, data['actor'], account, client_only=True):
            raise ValueError('Account unavailable.')
        raw = agent.sql('SELECT JSON_OBJECT(\'name\',d.name,\'owner\',a.username) FROM sql_databases d JOIN hosting_accounts a ON a.id=d.hosting_account_id WHERE d.managed=1 AND d.present=1 AND a.id='+str(account))
        for line in raw.splitlines():
            row = json.loads(line)
            name = row['name']
            if isinstance(name, str) and re.fullmatch('[a-z][a-z0-9_]{0,63}', name) and name.startswith(row['owner']+'_'):
                result.append(name)
    if not result or len(result) > 500:
        raise ValueError('No managed databases.')
    return sorted(set(result))

def save(path, data):
    fd, temporary = tempfile.mkstemp(dir=STATE, prefix='.lease-')
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(data, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temporary, 0o600)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)

def destroy(path, lease):
    name = lease['username']
    if not re.fullmatch('asg_pma_[a-f0-9]{20}', name) or not re.fullmatch(r'\*[A-F0-9]{40}', lease['hash']):
        raise ValueError('Invalid lease.')
    # Do not drop an unrelated identity even if a state file is damaged.
    actual = admin_sql("SELECT authentication_string FROM mysql.user WHERE BINARY User=BINARY '"+name+"' AND Host='localhost'")
    if actual and not hmac.compare_digest(actual, lease['hash']):
        raise ValueError('Lease ownership changed.')
    if actual:
        sessions = admin_sql("SELECT ID FROM information_schema.PROCESSLIST WHERE BINARY USER=BINARY '"+name+"'")
        for identifier in sessions.splitlines():
            if identifier.isdigit():
                admin_sql('KILL CONNECTION '+identifier)
        admin_sql("DROP USER '"+name+"'@'localhost'")
    path.unlink(missing_ok=True)

def clean(now):
    for path in STATE.glob('*.json'):
        lease = json.loads(path.read_text())
        if lease['expires'] <= now:
            destroy(path, lease)

def issue(data, databases, now):
    lease_id = hashlib.sha256((str(data['actor'])+':'+data['session']).encode()).hexdigest()
    path = STATE/(lease_id+'.json')
    if path.exists():
        lease = json.loads(path.read_text())
        if lease['databases'] == databases and lease['expires'] > now + 30:
            return {'username': lease['username'], 'password': lease['password']}
        destroy(path, lease)
    others = [json.loads(p.read_text()) for p in STATE.glob('*.json')]
    if sum(lease['actor'] == data['actor'] for lease in others) >= 4:
        raise ValueError('Too many active sessions.')
    name = 'asg_pma_'+secrets.token_hex(10)
    password = secrets.token_urlsafe(32)
    hashed = '*'+hashlib.sha1(hashlib.sha1(password.encode()).digest()).hexdigest().upper()
    lease = {'actor': data['actor'], 'username': name, 'password': password, 'hash': hashed, 'databases': databases, 'expires': now+TTL}
    save(path, lease)
    try:
        admin_sql("CREATE USER '"+name+"'@'localhost' IDENTIFIED VIA mysql_native_password USING '"+hashed+"' WITH MAX_USER_CONNECTIONS 8")
        for database in databases:
            admin_sql('GRANT ALL PRIVILEGES ON '+grant_identifier(database)+".* TO '"+name+"'@'localhost'")
    except Exception:
        destroy(path, lease)
        raise
    return {'username': name, 'password': password}

def main():
    global diagnostic_stage
    diagnostic_stage = 'trusted-paths'
    agent.trusted_chain(STATE)
    agent.root_owned(STATE, True)
    agent.trusted_chain(KEY)
    agent.root_owned(KEY, False)
    diagnostic_stage = 'worker-lock'
    global_lock = open('/var/lib/asdesk-agent/agent.lock', 'a')
    deadline = time.monotonic() + 60
    while True:
        try:
            fcntl.flock(global_lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            break
        except BlockingIOError:
            if time.monotonic() >= deadline:
                raise
            time.sleep(0.2)
    with open(STATE/'lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        now = int(time.time())
        diagnostic_stage = 'lease-cleanup'
        clean(now)
        if sys.argv[1:] == ['--cleanup']:
            return
        with socket.socket(fileno=os.dup(0)) as connection:
            credentials = connection.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize('3i'))
            if struct.unpack('3i', credentials)[1] != pwd.getpwnam('asdigpma').pw_uid:
                raise ValueError('Invalid peer.')
        line = sys.stdin.buffer.readline(8193)
        if len(line) > 8192 or not line.endswith(b'\n'):
            raise ValueError('Invalid request.')
        diagnostic_stage = 'token-verification'
        data = verify_token(json.loads(line)['token'], KEY.read_bytes(), now)
        diagnostic_stage = 'account-scope'
        databases = scope(data)
        diagnostic_stage = 'temporary-user'
        result = issue(data, databases, now)
        print(json.dumps({'ok': True, **result}), flush=True)

if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('SSO failure at '+globals().get('diagnostic_stage', 'startup')+': '+type(error).__name__, file=sys.stderr, flush=True)
        # Never send SQL errors, tokens, passwords or private paths to the client/log.
        print(json.dumps({'ok': False}), flush=True)
        sys.exit(1)
