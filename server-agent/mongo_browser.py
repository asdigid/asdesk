"""Authorize MongoDB browser requests independently of the panel routes."""

import fcntl
import os
import re
import subprocess

import agent
import mongodb_manager

OPERATIONS = {'databases', 'collections', 'documents', 'insert', 'replace', 'delete'}


def dispatch(request):
    actor = request.get('actor')
    account = request.get('account')
    admin = request.get('admin')
    operation = request.get('operation')
    if (type(actor) is not int or not 1 <= actor < 10**18
            or type(account) is not int or not 1 <= account < 10**18
            or type(admin) is not bool or not isinstance(operation, str) or operation not in OPERATIONS):
        raise ValueError('Invalid MongoDB browser request.')

    # Mirror User::clientAccounts, including the unlinked reseller fallback.
    access = 'u.is_admin = 1' if admin else f"""u.is_admin = 0 AND (
        h.login_user_id = {actor} OR (h.login_user_id IS NULL AND EXISTS (
            SELECT 1 FROM resellers r WHERE r.hosting_account_id = h.id
                AND r.login_user_id = {actor} AND r.is_active = 1
        )))"""
    username = agent.sql(f"""SELECT h.username FROM hosting_accounts h
        JOIN users u ON u.id = {actor} AND u.is_active = 1
        WHERE h.id = {account} AND h.status IN ('active','ssl_pending') AND ({access})""")
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username) or username in agent.RESERVED:
        raise ValueError('This hosting account is unavailable.')

    prefix = username + '_'
    payload = {'account': account, 'prefix': prefix}
    if operation != 'databases':
        for field in ('database', 'username'):
            value = request.get(field)
            if not isinstance(value, str) or not value.startswith(prefix) or not mongodb_manager.SUFFIX.fullmatch(value[len(prefix):]):
                raise ValueError('Choose a database and MongoDB user belonging to this hosting account.')
            payload[field] = value
        payload['secret'] = mongodb_manager.password(request.get('password'))
    if operation in {'documents', 'insert', 'replace', 'delete'}:
        collection = request.get('collection')
        if (not isinstance(collection, str) or not 1 <= len(collection) <= 255
                or '\x00' in collection or collection.startswith('system.') or collection == 'asdig_database_marker'):
            raise ValueError('Choose an application collection.')
        payload['collection'] = collection
    if operation == 'documents':
        page = request.get('page')
        field = request.get('field') or ''
        value = request.get('value')
        if type(page) is not int or not 1 <= page <= 500 or not isinstance(field, str) or (
                field and (not re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]{0,63}', field)
                           or (value is not None and (not isinstance(value, str) or len(value) > 4096)))):
            raise ValueError('Use a valid page and a top-level field name.')
        payload.update(page=page, field=field, value=value if value is not None else '')
    for field, operations in (('document', {'insert', 'replace'}), ('original', {'replace', 'delete'})):
        if operation in operations:
            value = request.get(field)
            if not isinstance(value, str) or not 1 <= len(value.encode('utf-8')) <= 240000:
                raise ValueError('The document exceeds the browser input limit.')
            payload[field] = value
    if operation == 'delete' and request.get('confirmation') != 'DELETE':
        raise ValueError('Type DELETE to confirm.')

    # Coordinate identity checks and writes with managed lifecycle operations.
    fd = os.open('/run/asdesk-server-tools.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    with os.fdopen(fd, 'r+') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('Another maintenance operation is running. Try again shortly.') from None
        try:
            credentials = mongodb_manager.read_json(mongodb_manager.CREDENTIALS)
            return mongodb_manager.shell('browser-' + operation, credentials, **payload)
        except (OSError, RuntimeError, subprocess.SubprocessError, agent.Refused):
            raise ValueError('The MongoDB browser is unavailable. Check MongoDB management and retry.') from None
