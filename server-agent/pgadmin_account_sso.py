"""Synchronize an unprivileged pgAdmin login with verified ASDIG account ownership."""
import base64
import hashlib
import hmac
import json
import os
import re
import secrets

RESOURCE = re.compile(r'[a-z][a-z0-9_]{0,62}')


def identifier(name):
    if not isinstance(name, str) or not RESOURCE.fullmatch(name):
        raise ValueError('Invalid PostgreSQL identifier.')
    return '"' + name + '"'


def literal(value):
    return "'" + value.replace("'", "''") + "'"


def verifier(password):
    salt = os.urandom(16)
    salted = hashlib.pbkdf2_hmac('sha256', password.encode('ascii'), salt, 4096)
    stored = hashlib.sha256(hmac.digest(salted, b'Client Key', 'sha256')).digest()
    server = hmac.digest(salted, b'Server Key', 'sha256')
    fields = [base64.b64encode(value).decode('ascii') for value in [salt, stored, server]]
    return 'SCRAM-SHA-256$4096:' + fields[0] + '$' + fields[1] + ':' + fields[2]


def initialize(state, account):
    changed = False
    keys = ['pg_role', 'pg_password', 'pg_verifier']
    if not any(key in state for key in keys):
        state['pg_role'] = 'asg_pga_' + str(account) + '_' + secrets.token_hex(8)
        state['pg_password'] = secrets.token_urlsafe(36)
        state['pg_verifier'] = verifier(state['pg_password'])
        changed = True
    if not all(key in state for key in keys):
        raise ValueError('Incomplete PostgreSQL SSO state.')
    if not re.fullmatch(r'asg_pga_' + str(account) + r'_[a-f0-9]{16}', state['pg_role']):
        raise ValueError('PostgreSQL SSO state does not match this account.')
    if not isinstance(state['pg_password'], str) or not re.fullmatch(r'[A-Za-z0-9_-]{48}', state['pg_password']):
        raise ValueError('Invalid PostgreSQL SSO credential.')
    if not isinstance(state['pg_verifier'], str) or not re.fullmatch(r'SCRAM-SHA-256\$4096:[A-Za-z0-9+/=]+\$[A-Za-z0-9+/=]+:[A-Za-z0-9+/=]+', state['pg_verifier']):
        raise ValueError('Invalid PostgreSQL SSO verifier.')
    return changed


def verify_memberships(roles, edges):
    allowed = set(roles)
    graph = {}
    for edge in edges:
        graph.setdefault(edge['member'], set()).add(edge['parent'])
    visited = set()
    pending = list(allowed)
    while pending:
        child = pending.pop()
        if child in visited:
            continue
        visited.add(child)
        for parent in graph.get(child, []):
            if parent not in allowed:
                raise ValueError('An account SQL role inherits permissions outside its verified scope.')
            pending.append(parent)


def scope(query, account, username):
    marker = literal('ASDIG hosting account ' + str(account))
    databases = json.loads(query("""SELECT COALESCE(json_agg(row_to_json(t)), '[]') FROM (
        SELECT d.datname AS name, r.rolname AS owner
        FROM pg_database d JOIN pg_roles r ON r.oid=d.datdba
        WHERE NOT d.datistemplate AND d.datallowconn
        AND shobj_description(d.oid, 'pg_database')=""" + marker + ' ORDER BY d.datname) t;'))
    databases = [row for row in databases if isinstance(row.get('name'), str)
                 and RESOURCE.fullmatch(row['name']) and row['name'].startswith(username + '_')]
    roles = json.loads(query("""SELECT COALESCE(json_agg(row_to_json(t)), '[]') FROM (
        SELECT rolname AS name, (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls) AS privileged
        FROM pg_roles WHERE shobj_description(oid, 'pg_authid')=""" + marker + ' ORDER BY rolname) t;'))
    allowed = []
    for row in roles:
        if not isinstance(row.get('name'), str) or not RESOURCE.fullmatch(row['name']) or not row['name'].startswith(username + '_'):
            continue
        if row['privileged']:
            raise ValueError('An account SQL role has server-level privileges; administrator review is required.')
        allowed.append(row['name'])
    if any(row['owner'] not in allowed and row['owner'] != 'postgres' for row in databases):
        raise ValueError('A managed database owner does not match its hosting account.')
    edges = json.loads(query("""SELECT COALESCE(json_agg(row_to_json(t)), '[]') FROM (
        SELECT c.rolname AS member, p.rolname AS parent, m.admin_option AS admin
        FROM pg_auth_members m JOIN pg_roles c ON c.oid=m.member
        JOIN pg_roles p ON p.oid=m.roleid) t;"""))
    verify_memberships(allowed, edges)
    return databases, sorted(allowed), edges


def role_details(query, role):
    result = query("""SELECT row_to_json(t) FROM (
        SELECT a.rolname AS name, a.rolcanlogin AS login, a.rolinherit AS inherit,
        (a.rolsuper OR a.rolcreatedb OR a.rolcreaterole OR a.rolreplication OR a.rolbypassrls) AS privileged,
        a.rolpassword AS password, shobj_description(a.oid, 'pg_authid') AS marker
        FROM pg_authid a WHERE a.rolname=""" + literal(role) + ') t;')
    return json.loads(result) if result else None


def object_grants(role, owners):
    owners_array = 'ARRAY[' + ','.join(literal(owner) for owner in sorted(set(owners))) + ']::text[]'
    return 'GRANT CONNECT, TEMPORARY ON DATABASE CURRENT_DATABASE_PLACEHOLDER TO ' + identifier(role) + ';\n' + """
DO $asdig$
DECLARE schema_name text; owner_name text;
BEGIN
    FOR schema_name IN SELECT nspname FROM pg_namespace
        WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'
    LOOP
        EXECUTE format('GRANT USAGE, CREATE ON SCHEMA %I TO %I', schema_name, ROLE);
        EXECUTE format('GRANT ALL PRIVILEGES ON ALL TABLES IN SCHEMA %I TO %I', schema_name, ROLE);
        EXECUTE format('GRANT ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA %I TO %I', schema_name, ROLE);
        EXECUTE format('GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA %I TO %I', schema_name, ROLE);
        FOREACH owner_name IN ARRAY OWNERS
        LOOP
            EXECUTE format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA %I GRANT ALL PRIVILEGES ON TABLES TO %I', owner_name, schema_name, ROLE);
            EXECUTE format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA %I GRANT ALL PRIVILEGES ON SEQUENCES TO %I', owner_name, schema_name, ROLE);
            EXECUTE format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA %I GRANT EXECUTE ON FUNCTIONS TO %I', owner_name, schema_name, ROLE);
        END LOOP;
    END LOOP;
END;
$asdig$;
""".replace('ROLE);', literal(role) + ');').replace('OWNERS', owners_array)


def sync(query, account, username, state):
    initialize(state, account)
    databases, roles, edges = scope(query, account, username)
    role = state['pg_role']
    quoted = identifier(role)
    marker = 'ASDIG client pgAdmin account ' + str(account) + ' ' + role
    existing = role_details(query, role)
    if existing and (existing['marker'] != marker or existing['privileged']):
        raise ValueError('The PostgreSQL SSO role requires administrator review.')
    names = [row['name'] for row in databases]
    schemas = {name: json.loads(query("SELECT COALESCE(json_agg(nspname ORDER BY nspname), '[]') FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema';", database=name)) for name in names}
    current = sorted((edge['parent'], edge['admin']) for edge in edges if edge['member'] == role)
    expected = [(parent, False) for parent in roles]
    fingerprint = hashlib.sha256(json.dumps([databases, roles, schemas], sort_keys=True).encode()).hexdigest()
    unchanged = (state.get('_pg_sync_fingerprint') == fingerprint and existing
                 and existing['login'] and existing['inherit']
                 and existing['password'] == state['pg_verifier'] and current == expected)
    state['_pg_legacy_hba'] = [{'database': name, 'role': sql_role} for name in names for sql_role in roles]
    if unchanged:
        return [{'database': name, 'role': role} for name in names]
    commands = ['BEGIN;', "SET LOCAL lock_timeout='5s';"]
    if not existing:
        commands += ['CREATE ROLE ' + quoted + ' LOGIN INHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 30 PASSWORD ' + literal(state['pg_verifier']) + ';',
                     'COMMENT ON ROLE ' + quoted + ' IS ' + literal(marker) + ';']
    else:
        commands.append('ALTER ROLE ' + quoted + ' LOGIN INHERIT CONNECTION LIMIT 30 PASSWORD ' + literal(state['pg_verifier']) + ';')
    for parent, admin in current:
        commands.append('REVOKE ' + identifier(parent) + ' FROM ' + quoted + ';')
    for parent in roles:
        commands.append('GRANT ' + identifier(parent) + ' TO ' + quoted + ';')
    if not names:
        commands.append('ALTER ROLE ' + quoted + ' NOLOGIN;')
    commands.append('COMMIT;')
    query('\n'.join(commands))
    allowed = ','.join(literal(name) for name in names)
    condition = ' AND datname NOT IN (' + allowed + ')' if names else ''
    query('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename=' + literal(role) + ' AND pid <> pg_backend_pid()' + condition + ';')
    for row in databases:
        statement = object_grants(role, roles + [row['owner']]).replace('CURRENT_DATABASE_PLACEHOLDER', identifier(row['name']))
        query(statement, database=row['name'])
    state['_pg_sync_fingerprint'] = fingerprint
    return [{'database': name, 'role': role} for name in names]


def credential_config(account, state, rows):
    return {'identity': 'account-' + str(account) + '@manage.asdesk.web.id', 'role': state['pg_role'],
            'password': state['pg_password'], 'databases': [row['database'] for row in rows]}


def deactivate(query, account, state):
    role = state.get('pg_role')
    if not role:
        return
    initialize(state, account)
    existing = role_details(query, role)
    marker = 'ASDIG client pgAdmin account ' + str(account) + ' ' + role
    if existing is None:
        return
    if existing['marker'] != marker or existing['privileged']:
        raise ValueError('Cannot deactivate an unverified SSO role.')
    query("BEGIN; SET LOCAL lock_timeout='3s'; ALTER ROLE " + identifier(role) + ' NOLOGIN; COMMIT;')
    query('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename=' + literal(role) + ' AND pid <> pg_backend_pid();')


def connection_probe():
    return r'''
import json,os,subprocess
from pathlib import Path
try:
    import psycopg
except ImportError:
    import psycopg2 as psycopg
configuration=json.loads(Path('/asdig-config/account.json').read_text())
import config
assert config.MASTER_PASSWORD_REQUIRED is False
assert config.ALLOW_SAVE_PASSWORD is False
assert config.SERVER_PASSEXEC_COMMANDS['asdig_account']==['/venv/bin/python3','/asdig-config/password.py']
environment=dict(os.environ,PGADMIN_PASSEXEC_PGADMIN_USER=configuration['identity'],
    PGADMIN_PASSEXEC_AUTH_SOURCE='webserver',PGADMIN_PASSEXEC_HOST='/run/asdig-postgresql',
    PGADMIN_PASSEXEC_PORT='5432',PGADMIN_PASSEXEC_USERNAME=configuration['role'],
    PGADMIN_PASSEXEC_DATABASE=configuration['databases'][0])
result=subprocess.run(config.SERVER_PASSEXEC_COMMANDS['asdig_account'],env=environment,capture_output=True,text=True,check=True)
password=result.stdout.strip()
assert password==configuration['password']
with psycopg.connect(host='/run/asdig-postgresql',port=5432,dbname=configuration['databases'][0],
    user=configuration['role'],password=password,connect_timeout=5) as connection:
    with connection.cursor() as cursor:
        cursor.execute('SELECT current_user')
        assert cursor.fetchone()[0]==configuration['role']
try:
    connection=psycopg.connect(host='/run/asdig-postgresql',port=5432,dbname='postgres',
        user=configuration['role'],password=password,connect_timeout=5)
except psycopg.OperationalError as error:
    assert 'rejects connection' in str(error)
else:
    connection.close()
    raise RuntimeError('Foreign database access was not rejected')
print('Account SSO verified; foreign database access rejected.')
'''
