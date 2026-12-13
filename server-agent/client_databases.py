"""Narrow client database gateway. Server maintenance is never delegated."""
import fcntl
import json
import os
import re
import subprocess
import agent
from database_scope import authorized_actor

PG_ACTIONS = {
    'create-postgresql-database', 'create-postgresql-user', 'change-postgresql-password',
    'grant-postgresql-connect', 'revoke-postgresql-connect',
    'backup-postgresql-database', 'delete-postgresql-database', 'delete-postgresql-user',
}
MONGO_ACTIONS = {
    'create-database', 'create-database-with-user', 'create-user', 'change-password',
    'set-access', 'revoke-access', 'delete-database', 'delete-user', 'backup',
}

def account(request):
    identifier = request.get('hosting_account_id')
    if not authorized_actor(agent, request.get('actor'), identifier, client_only=True):
        raise ValueError('This hosting account is not available to your login.')
    name = agent.sql("SELECT username FROM hosting_accounts WHERE id=" + str(identifier))
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', name) or name in agent.RESERVED:
        raise ValueError('The hosting account is unavailable.')
    return identifier, name

def inventory(tools, request, identifier, username):
    result = tools.database_inventory({
        'engine': request['engine'], 'tab': request.get('tab', 'databases'),
        'search': request.get('search', ''),
        'filters': {'account': str(identifier), 'state': 'managed', 'sort': 'name'},
    })
    rows = []
    for row in result.get('rows', []):
        if str(row.get('account_id')) != str(identifier) or not str(row.get('name', '')).startswith(username + '_'):
            continue
        # Never expose foreign roles, service identities or database names from ACLs.
        access = [item for item in row.get('access', []) if isinstance(item, str) and item.startswith(username + '_')]
        rows.append({'name': row['name'], 'size': row.get('size'), 'bytes_used': row.get('bytes_used'),
                     'connections': row.get('connections'), 'access': access})
    return {'rows': rows, 'limited': bool(result.get('limited')), 'available': result.get('service') == 'active'
            and not result.get('read_error') and not result.get('configuration_required'),
            'message': 'Database management is unavailable. Contact your administrator.'
            if result.get('read_error') or result.get('configuration_required') or result.get('service') != 'active' else ''}

def processes(identifier, username):
    import sql_manager
    names = agent.sql('SELECT name FROM sql_users WHERE hosting_account_id=' + str(identifier)
                      + ' AND managed=1 AND present=1 AND access_verified=1 AND host=\'localhost\'')
    names = [n for n in names.splitlines() if re.fullmatch(r'[a-z][a-z0-9_]{0,31}', n) and n.startswith(username + '_')]
    if not names:
        return {'rows': []}
    # Client process listings deliberately omit SQL query text and remote hosts.
    query = "SELECT JSON_OBJECT('id',ID,'name',USER,'command',COMMAND,'seconds',TIME) FROM information_schema.PROCESSLIST WHERE USER IN (" + ','.join("'" + n + "'" for n in names) + ') ORDER BY ID LIMIT 100'
    return {'rows': [json.loads(line) for line in sql_manager.admin_sql(query).splitlines() if line]}

def dispatch(request):
    identifier, username = account(request)
    engine = request.get('engine')
    if engine not in {'mysql', 'postgresql', 'mongodb'}:
        raise ValueError('Choose a database engine.')
    operation = request.get('operation')
    if not isinstance(operation, str):
        raise ValueError('Choose a database operation.')
    if engine != 'mysql':
        selected = agent.sql("SELECT database_engines FROM asdig_general_settings_revisions WHERE database_engines IS NOT NULL ORDER BY id DESC LIMIT 1")
        if engine not in json.loads(selected or '[]'):
            raise ValueError('This database engine is not enabled.')
    if engine == 'mysql':
        if operation != 'processes':
            raise ValueError('Unsupported database request.')
        return processes(identifier, username)
    if operation == 'inventory':
        if request.get('tab') not in {'databases', 'users'} or not isinstance(request.get('search', ''), str) or len(request.get('search', '')) > 253:
            raise ValueError('Invalid database filters.')
    elif engine == 'postgresql' and operation not in PG_ACTIONS:
        raise ValueError('Unsupported PostgreSQL operation.')
    elif engine == 'mongodb' and operation not in MONGO_ACTIONS | {'job'}:
        raise ValueError('Unsupported MongoDB operation.')
    if operation != 'inventory' and not (engine == 'mongodb' and operation == 'job'):
        suffix_fields = ['suffix'] if engine == 'postgresql' else (['database_suffix'] if operation in {'create-database', 'create-database-with-user', 'set-access', 'revoke-access', 'delete-database', 'backup'} else []) + (['user_suffix'] if operation in {'create-user', 'change-password', 'set-access', 'revoke-access', 'delete-user'} else [])
        for field in suffix_fields:
            if not isinstance(request.get(field), str) or not re.fullmatch(r'[a-z][a-z0-9_]{0,31}', request[field]):
                raise ValueError('Enter a valid account resource suffix.')
    import server_tools
    account_fd = None
    fd = os.open('/run/asdesk-server-tools.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if operation == 'inventory':
            return inventory(server_tools, request, identifier, username)
        if operation != 'job':
            account_fd = os.open(agent.STATE / 'agent.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
            fcntl.flock(account_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            account(request)
        if agent.sql("SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=" + str(identifier) + " AND status IN ('queued','running')") != '0':
            raise ValueError('An account operation is pending. Try again after it completes.')
        if operation in {'create-postgresql-database', 'create-database', 'create-database-with-user'}:
            try:
                encoded = agent.sql("SELECT HEX(COALESCE(package_snapshot, '{}')) FROM hosting_accounts WHERE id=" + str(identifier))
                snapshot = json.loads(bytes.fromhex(encoded).decode('utf-8'))
                if isinstance(snapshot, str):
                    snapshot = json.loads(snapshot)
                if not isinstance(snapshot, dict):
                    raise ValueError('Invalid package snapshot')
            except (ValueError, TypeError, UnicodeError):
                raise ValueError('The package database allowance requires administrator review.') from None
            limit = snapshot.get('databases_limit', 0)
            if type(limit) is not int or limit < 0:
                raise ValueError('The package database allowance requires administrator review.')
            if limit:
                current = inventory(server_tools, {'engine': engine, 'tab': 'databases'}, identifier, username)
                if not current['available'] or current['limited'] or len(current['rows']) >= limit:
                    raise ValueError('The database allowance is reached or could not be verified.')
        if engine == 'postgresql':
            result = server_tools.create_postgresql_resource(request)
            return {'message': result.get('message', 'PostgreSQL operation completed.')}
        mongo = server_tools.mongodb_manager
        if operation == 'job':
            token = request.get('job')
            if not isinstance(token, str) or not re.fullmatch(r'[a-f0-9]{32}', token):
                raise ValueError('Invalid database job.')
            payload = mongo.read_json(mongo.STATE / (token + '.client-owner'))
            if payload.get('account') != identifier or payload.get('prefix') != username + '_':
                raise ValueError('This database job is unavailable.')
            status = mongo.job_status(token)
            return {'pending': bool(status.get('pending')), 'failed': bool(status.get('failed')),
                    'message': 'Database job is running.' if status.get('pending') else
                    'Database job needs administrator review.' if status.get('failed') else 'Database job completed.'}
        result = mongo.dispatch(dict(request, operation='mongodb-' + operation, _client_actor=request['actor']), lambda value: username if value == identifier else '')
        if result.get('job'):
            mongo.write_json(mongo.STATE / (result['job'] + '.client-owner'), {'account': identifier, 'prefix': username + '_'})
        return {'message': 'Database job started.' if result.get('job') else 'Database operation completed.', **({'job': result['job']} if result.get('job') else {})}
    except BlockingIOError:
        raise ValueError('Another database request is running. Please retry.') from None
    except (OSError, subprocess.SubprocessError):
        raise ValueError('The database worker could not complete this request. Contact your administrator.') from None
    finally:
        if account_fd is not None:
            os.close(account_fd)
        os.close(fd)
