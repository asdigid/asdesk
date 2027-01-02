"""Verify a pinned SSH source and fetch its eligible Linux account inventory."""
import ipaddress
import hashlib
import json
import os
from pathlib import Path
import re
import socket
import stat
import subprocess
import tempfile
import time
import traceback
import secrets
import shutil
import sys
import shlex

import agent

IDENTITIES = Path('/etc/asdesk-migration/ssh-keys')
JOBS = Path('/var/lib/asdesk-agent/server-migration-jobs')
INBOX = Path('/var/lib/asdesk-migration-inbox')
JOB_TOKEN = re.compile(r'[a-f0-9]{32}')
USERNAME = re.compile(r'[a-z_][a-z0-9_-]{0,31}')
IDENTITY = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')
FINGERPRINT = re.compile(r'SHA256:[A-Za-z0-9+/]{43}')
DOMAIN = re.compile(r'(?=.{1,253}\Z)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\Z')
SOURCE_KNOWN_HOSTS = {}
REMOTE_INVENTORY = (
    "python3 -c 'import json,os,subprocess,sys; "
    "q=\"SELECT a.username,a.primary_domain,a.status,COALESCE(p.name,\\\"Unassigned\\\"),a.contact_name,a.contact_email,a.php_version "
    "FROM hosting_accounts a LEFT JOIN hosting_packages p ON p.id=a.hosting_package_id "
    "WHERE a.status IN (\\\"active\\\",\\\"ssl_pending\\\",\\\"suspended\\\") "
    "AND LOWER(a.username) <> \\\"asdesk\\\" "
    "ORDER BY a.username LIMIT 501\"; "
    "args=[\"/usr/bin/mariadb\",\"--defaults-extra-file=/root/asdesk/database.cnf\","
    "\"--batch\",\"--raw\",\"--skip-column-names\",\"asdesk_panel\",\"-e\",q]; "
    "r=subprocess.run(args,capture_output=True,text=True,timeout=15); "
    "r=r if r.returncode==0 or os.geteuid()==0 else subprocess.run([\"/usr/bin/sudo\",\"-n\"]+args,capture_output=True,text=True,timeout=15); "
    "r.returncode and sys.exit(2); "
    "print(json.dumps([dict(zip([\"username\",\"domain\",\"status\",\"package\",\"contact_name\",\"contact_email\",\"php_version\"],line.split(chr(9)))) for line in r.stdout.splitlines()]))'"
)


def resolved_address(host):
    try:
        address = ipaddress.ip_address(host)
        candidates = [address]
    except ValueError:
        if not re.fullmatch(r'(?=.{1,253}\.?$)[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?\.?', host):
            raise ValueError('Enter a valid source hostname or IP address.') from None
        try:
            candidates = [ipaddress.ip_address(item[4][0])
                          for item in socket.getaddrinfo(host, None, type=socket.SOCK_STREAM)]
        except (OSError, ValueError):
            raise ValueError('The source hostname could not be resolved.') from None
    candidates = list(dict.fromkeys(candidates))
    if not candidates or len(candidates) > 16 or any(
            address.is_loopback or address.is_link_local or address.is_multicast or address.is_unspecified
            for address in candidates):
        raise ValueError('The source hostname resolves to an address that cannot be used.')
    candidates.sort(key=lambda address: address.version != 4)
    return str(candidates[0])


def key_file(name):
    if not isinstance(name, str) or not IDENTITY.fullmatch(name):
        raise ValueError('Choose a dedicated SSH identity file from the migration key directory.')
    path = IDENTITIES / name
    try:
        agent.trusted_chain(IDENTITIES)
        agent.root_owned(IDENTITIES, True)
        agent.root_owned(path, True)
        info = path.lstat()
    except (OSError, agent.Refused):
        raise ValueError('The dedicated migration SSH key is unavailable or has unsafe permissions.') from None
    if not stat.S_ISREG(info.st_mode):
        raise ValueError('The migration SSH identity must be a regular file.')
    return path


def command(args, *, timeout, input_data=None, extra_env=None):
    options = {} if input_data is not None else {'stdin': subprocess.DEVNULL}
    return subprocess.run(args, input=input_data, capture_output=True, text=True, timeout=timeout,
                          env={**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C', **(extra_env or {})},
                          check=False, **options)


def write_json(path, value):
    temporary = path.with_name('.' + path.name + '.' + os.urandom(8).hex())
    descriptor = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            json.dump(value, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        try:
            temporary.unlink()
        except FileNotFoundError:
            pass


def read_json(path):
    agent.trusted_chain(path)
    agent.root_owned(path, True)
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077:
        raise ValueError('The migration job file is not private.')
    value = json.loads(path.read_text())
    if not isinstance(value, dict):
        raise ValueError('The migration job file is invalid.')
    return value


def job_directory(token):
    if not isinstance(token, str) or not JOB_TOKEN.fullmatch(token):
        raise ValueError('Invalid migration job reference.')
    return JOBS / token


def owned_job(token, actor):
    directory = job_directory(token)
    metadata = read_json(directory / 'metadata.json')
    if metadata.get('actor') != actor:
        raise ValueError('Migration job was not found.')
    return directory, metadata


def start_job(request):
    actor = request.get('actor')
    if type(actor) is not int or actor < 1 or agent.sql(
            f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
        raise ValueError('An active administrator is required to start migration.')
    host = request.get('host')
    port = request.get('port')
    username = request.get('username')
    auth_method = request.get('auth_method')
    fingerprint = request.get('fingerprint')
    accounts = request.get('accounts')
    if (not isinstance(host, str) or not 1 <= len(host) <= 253 or type(port) is not int or not 1 <= port <= 65535
            or not isinstance(username, str) or not USERNAME.fullmatch(username)
            or auth_method not in ('key', 'password') or not isinstance(fingerprint, str)
            or not FINGERPRINT.fullmatch(fingerprint) or not isinstance(accounts, list) or not 1 <= len(accounts) <= 50):
        raise ValueError('The migration request is incomplete or invalid.')
    if auth_method == 'key':
        identity = key_file(request.get('identity'))
    else:
        password = request.get('password')
        if (not isinstance(password, str) or not password or len(password) > 256
                or any(ord(char) < 32 or ord(char) == 127 for char in password)):
            raise ValueError('Enter the source SSH password again to start migration.')
        identity = None
    normalized = []
    seen = set()
    for item in accounts:
        if (not isinstance(item, dict) or not isinstance(item.get('username'), str)
                or not USERNAME.fullmatch(item['username']) or type(item.get('destination_account_id')) is not int
                or item['destination_account_id'] < 1 or item['username'] in seen):
            raise ValueError('The selected migration accounts are invalid.')
        seen.add(item['username'])
        normalized.append({'username': item['username'], 'destination_account_id': item['destination_account_id']})

    agent.trusted_chain(JOBS.parent)
    JOBS.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(JOBS, True)
    token = secrets.token_hex(16)
    directory = job_directory(token)
    directory.mkdir(mode=0o700)
    secret_file = None
    try:
        if auth_method == 'password':
            secret_file = Path('/run/asdesk-migration-secret-' + secrets.token_hex(16))
            descriptor = os.open(secret_file, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            with os.fdopen(descriptor, 'w') as stream:
                stream.write(password)
                stream.flush()
                os.fsync(stream.fileno())
        metadata = {'actor': actor, 'host': host, 'port': port, 'username': username,
                    'auth_method': auth_method, 'identity': str(identity) if identity else None,
                    'fingerprint': fingerprint, 'accounts': normalized, 'phase': 'queued'}
        write_json(directory / 'metadata.json', metadata)
        write_json(directory / 'request.json', {'metadata': metadata, 'secret_file': str(secret_file) if secret_file else None})
        write_json(directory / 'status.json', {'state': 'queued', 'accounts': []})
        subprocess.run(['/usr/bin/systemd-run', '--quiet', '--unit=asdesk-migration-' + token,
                        '--property=Type=exec', '--property=RuntimeMaxSec=28830', '--property=UMask=0077',
                        '--', '/usr/bin/python3', __file__, 'work', token],
                       check=True, capture_output=True, timeout=10)
    except (OSError, subprocess.SubprocessError):
        shutil.rmtree(directory, ignore_errors=True)
        if secret_file:
            secret_file.unlink(missing_ok=True)
        raise ValueError('The migration job could not be queued. No source backup was started.') from None
    return {'job': token, 'state': 'queued'}


def migration_status(request):
    actor = request.get('actor')
    directory, metadata = owned_job(request.get('job'), actor)
    status = read_json(directory / 'status.json')
    return {'job': request['job'], 'phase': metadata.get('phase'), **status}


def retry_candidates(request):
    actor = request.get('actor')
    if type(actor) is not int or actor < 1 or agent.sql(
            f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
        raise ValueError('An active administrator is required to inspect migration re-runs.')
    accounts = request.get('accounts')
    host, port, username = request.get('host'), request.get('port'), request.get('username')
    auth_method, identity, fingerprint = (request.get('auth_method'), request.get('identity'),
                                           request.get('fingerprint'))
    if (not isinstance(accounts, list) or not accounts or any(not isinstance(item, str) or not USERNAME.fullmatch(item)
            for item in accounts) or len(set(accounts)) != len(accounts) or not isinstance(host, str)
            or type(port) is not int or not isinstance(username, str) or auth_method not in ('key', 'password')):
        raise ValueError('The migration re-run request is invalid.')
    if not JOBS.exists():
        return {'accounts': []}

    requested_usernames = set(accounts)
    latest = None
    latest_updated_at = -1
    for directory in JOBS.iterdir():
        if not directory.is_dir() or not JOB_TOKEN.fullmatch(directory.name):
            continue
        try:
            metadata = read_json(directory / 'metadata.json')
            status = read_json(directory / 'status.json')
        except (OSError, ValueError, KeyError):
            continue
        job_accounts = metadata.get('accounts')
        job_usernames = {
            item.get('username') for item in job_accounts if isinstance(item, dict)
        } if isinstance(job_accounts, list) else set()
        if (metadata.get('actor') != actor or metadata.get('host') != host or metadata.get('port') != port
                or metadata.get('username') != username or metadata.get('auth_method') != auth_method
                or metadata.get('identity') != identity or metadata.get('fingerprint') != fingerprint
                or not isinstance(job_accounts, list)
                or not requested_usernames.issubset(job_usernames)):
            continue
        updated_at = status.get('updated_at', 0)
        if type(updated_at) is int and updated_at > latest_updated_at:
            latest = (metadata, status)
            latest_updated_at = updated_at

    if latest is None:
        return {'accounts': []}
    metadata, status = latest
    staged_usernames = {
        item.get('username') for item in status.get('accounts', [])
        if isinstance(item, dict) and item.get('state') == 'staged'
    }
    if status.get('state') == 'complete' and requested_usernames.issubset(staged_usernames):
        return {
            'accounts': [item for item in metadata['accounts'] if item['username'] in requested_usernames],
        }
    if status.get('state') != 'failed':
        return {'accounts': []}

    return {
        'accounts': [item for item in metadata['accounts'] if item['username'] in requested_usernames],
    }


def source_connection(metadata, password, reuse_host_key=False):
    address = resolved_address(metadata['host'])
    cache_key = (metadata['host'], metadata['port'], metadata['fingerprint'])
    known_hosts = SOURCE_KNOWN_HOSTS.get(cache_key) if reuse_host_key else None
    if known_hosts is None or not known_hosts.is_file():
        scan = command(['/usr/bin/ssh-keyscan', '-T', '5', '-p', str(metadata['port']), '-t',
                        'ed25519,rsa,ecdsa', address], timeout=8)
        keys = [line for line in scan.stdout.splitlines() if line and not line.startswith('#')]
        pinned = []
        for line in keys:
            checked = command(['/usr/bin/ssh-keygen', '-lf', '-'], timeout=5, input_data=line + '\n')
            fields = checked.stdout.split()
            if checked.returncode == 0 and len(fields) >= 2 and fields[1] == metadata['fingerprint']:
                pinned.append(line)
        if not pinned:
            raise ValueError('The source host-key fingerprint changed or no longer matches. Verify it before retrying.')
        known_hosts = Path('/run/asdesk-migration-host-' + os.urandom(16).hex())
        descriptor = os.open(known_hosts, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        with os.fdopen(descriptor, 'w') as stream:
            stream.write('\n'.join(pinned) + '\n')
        if reuse_host_key:
            SOURCE_KNOWN_HOSTS[cache_key] = known_hosts
    arguments = ['/usr/bin/ssh', '-F', '/dev/null', '-p', str(metadata['port']),
                 '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' + str(known_hosts),
                 '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'ConnectTimeout=8',
                 '-o', 'ConnectionAttempts=1', '-o', 'ClearAllForwardings=yes',
                 '-o', 'ForwardAgent=no', '-o', 'PermitLocalCommand=no', '-o', 'LogLevel=ERROR']
    askpass_directory = None
    extra_env = {}
    if metadata['auth_method'] == 'key':
        arguments += ['-i', metadata['identity'], '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes']
    else:
        askpass_directory = Path(tempfile.mkdtemp(prefix='asdesk-migration-askpass-', dir='/run'))
        askpass = askpass_directory / 'askpass'
        descriptor = os.open(askpass, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o700)
        with os.fdopen(descriptor, 'w') as stream:
            stream.write('#!/bin/sh\nprintf \'%s\\n\' "$ASDESK_SSH_PASSWORD"\n')
        arguments += ['-o', 'BatchMode=no', '-o', 'PubkeyAuthentication=no',
                      '-o', 'PreferredAuthentications=keyboard-interactive,password', '-o', 'NumberOfPasswordPrompts=1']
        extra_env = {'DISPLAY': 'asdesk:0', 'SSH_ASKPASS': str(askpass),
                     'SSH_ASKPASS_REQUIRE': 'force', 'ASDESK_SSH_PASSWORD': password}

    return address, known_hosts, arguments, extra_env, askpass_directory


def source_call(metadata, password, remote_command, timeout=30, read_only_retries=0, context='source command'):
    address, known_hosts, arguments, extra_env, askpass_directory = source_connection(metadata, password, reuse_host_key=True)
    try:
        result = None
        for attempt in range(read_only_retries + 1):
            result = command(arguments + [metadata['username'] + '@' + address, remote_command],
                             timeout=timeout, extra_env=extra_env)
            if result.returncode == 0 or attempt == read_only_retries:
                break
            time.sleep(0.5 * (attempt + 1))
        if result.returncode != 0:
            error = result.stderr.lower()
            if 'permission denied' in error or 'authentication failed' in error:
                message = 'Source SSH authentication failed. Re-enter the current root SSH password or verify the configured migration key.'
            elif any(detail in error for detail in ('connection timed out', 'no route to host', 'connection refused',
                                                     'could not resolve hostname', 'name or service not known')):
                message = 'The source SSH server could not be reached. Check the source host, port, and firewall.'
            elif 'failed to start' in error or 'unit ' in error and 'not found' in error:
                message = 'The source backup queue could not be started. Check the source account backup service.'
            elif 'access denied' in error or 'command denied' in error:
                message = 'The source rejected the migration command. Check root SSH permissions and source database access.'
            else:
                message = 'The source server rejected a migration command. Check SSH access, source database access, and account backup services.'
            database_error = re.search(r'ERROR (\d{4})(?: \([^)]+\))?(?: at line \d+)?: (.+)', result.stderr, re.IGNORECASE)
            if database_error:
                detail = database_error.group(2).strip()[:180]
                message += f' Source database error {database_error.group(1)}: {detail}'
            elif result.stderr.strip():
                detail = re.sub(r'\s+', ' ', result.stderr).strip()[:180]
                message += f' Source command detail: {detail}'
            else:
                message += f' Source command exit code: {result.returncode}.'
            raise ValueError(f'{message} Failed during {context}.')
        return result.stdout.strip()
    finally:
        if askpass_directory:
            shutil.rmtree(askpass_directory, ignore_errors=True)


def source_sql(metadata, password, query, timeout=30, read_only_retries=0, context='source database query'):
    remote = shlex.join(['/usr/bin/mariadb', '--defaults-extra-file=/root/asdesk/database.cnf', '--batch',
                         '--raw', '--skip-column-names', 'asdesk_panel', '-e', query])
    return source_call(metadata, password, remote, timeout, read_only_retries, context)


def update_job(directory, state, **values):
    current = read_json(directory / 'status.json')
    updated_at = int(time.time())
    next_status = {**current, 'state': state, **values}
    event = {
        'timestamp': updated_at,
        'state': state,
        'phase': next_status.get('phase'),
        'account': next_status.get('current_account'),
        'message': next_status.get('message'),
    }
    previous_event = {
        'state': current.get('state'),
        'phase': current.get('phase'),
        'account': current.get('current_account'),
        'message': current.get('message'),
    }
    if any(event[key] != previous_event[key] for key in previous_event):
        next_status['events'] = [*(current.get('events') or []), event][-40:]
    write_json(directory / 'status.json', {**next_status, 'updated_at': updated_at})


def queue_source_backup(metadata, password, source_username):
    before = ("JSON_OBJECT('id',a.id,'username',a.username,'primary_domain',a.primary_domain,'php_version',a.php_version,"
              "'document_root',a.document_root,'ssl_requested',a.ssl_requested,'contact_email',a.contact_email,"
              "'status',a.status,'php_max_children',a.php_max_children,'request_timeout',a.request_timeout,"
              "'open_files',a.open_files,'ssh_enabled',a.ssh_enabled,'php_ini',a.php_ini,'contact_name',a.contact_name,"
              "'ssl_status',a.ssl_status,'hosting_package_id',a.hosting_package_id,'package_snapshot',a.package_snapshot")
    has_reseller_column = source_sql(
        metadata,
        password,
        "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() "
        "AND table_name='hosting_accounts' AND column_name='reseller_id';",
        read_only_retries=2,
        context='source account schema check',
    ).strip()
    if has_reseller_column == '1':
        before += ", 'reseller_id',a.reseller_id"
    elif has_reseller_column != '0':
        raise ValueError('Could not verify the source account schema before creating its backup.')
    before += ')'
    query = ("INSERT INTO account_operations (hosting_account_id,account_username,action,payload,status,stage,message,requested_by,created_at,updated_at) "
             "SELECT a.id,a.username,'backup',JSON_OBJECT('before'," + before + ",'changes',JSON_OBJECT(),'confirmation',''),"
             "'queued','queued','Migration source backup queued.', "
             "(SELECT id FROM users WHERE is_admin=1 AND is_active=1 ORDER BY id LIMIT 1),UTC_TIMESTAMP(),UTC_TIMESTAMP() "
             "FROM hosting_accounts a WHERE a.username='" + source_username + "' AND a.status IN ('active','ssl_pending','suspended') "
             "AND NOT EXISTS (SELECT 1 FROM account_operations o WHERE o.hosting_account_id=a.id AND o.status IN ('queued','running')); "
             'SELECT LAST_INSERT_ID();')
    output = source_sql(metadata, password, query, context='source backup request for ' + source_username)
    try:
        operation_id = int(output.splitlines()[-1])
    except (ValueError, IndexError):
        raise ValueError('Could not queue a fresh backup on the source. Check for another pending account operation.') from None
    if operation_id < 1:
        raise ValueError('Could not queue a fresh backup on the source. Check for another pending account operation.')
    source_call(metadata, password, '/usr/bin/systemctl start --no-block asdesk-queue@accounts.service', timeout=20,
                context='source backup queue start for ' + source_username)
    return operation_id


def wait_source_backup(metadata, password, operation_id, directory, source_username):
    deadline = time.monotonic() + 6 * 60 * 60
    while time.monotonic() < deadline:
        query = "SELECT status FROM account_operations WHERE id=" + str(operation_id) + " AND account_username='" + source_username + "' AND action='backup';"
        state = source_sql(metadata, password, query, timeout=25, read_only_retries=2,
                           context='source backup status check for ' + source_username).strip()
        update_job(directory, 'running', phase='source_backup', current_account=source_username,
                   message='Waiting for the fresh source backup to complete.', source_backup_id=operation_id)
        if state == 'succeeded':
            return
        if state == 'failed':
            raise ValueError('Fresh source backup failed for ' + source_username + '. Review its source account operation.')
        if state not in ('queued', 'running'):
            raise ValueError('The source backup operation could not be found for ' + source_username + '.')
        time.sleep(10)
    raise ValueError('Fresh source backup timed out for ' + source_username + '.')


def fetch_source_archive(metadata, password, operation_id, directory, source_username):
    archive_query = (
        "SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.backup_storage.archive_path')),'') "
        "FROM account_operations WHERE id=" + str(operation_id) + " AND account_username='" + source_username + "' "
        "AND action='backup' AND status='succeeded';"
    )
    archive = source_sql(metadata, password, archive_query, read_only_retries=2,
                         context='source archive lookup for ' + source_username).strip()
    if not re.fullmatch(r'/(?:backup|mnt|srv/backups|var/backups/asdesk|var/lib/asdesk-backups)(?:/[A-Za-z0-9_-]+)*/[A-Za-z0-9_.-]{1,255}', archive):
        raise ValueError('The completed source backup does not contain a valid archive path.')

    size_text = source_call(
        metadata,
        password,
        shlex.join(['/usr/bin/stat', '--format=%s', '--', archive]),
        timeout=30,
        read_only_retries=2,
        context='source archive size check for ' + source_username,
    )
    try:
        archive_size = int(size_text)
    except ValueError:
        raise ValueError('The source backup archive size could not be verified.') from None
    if archive_size < 1 or archive_size > 512 * 1024**3:
        raise ValueError('The source backup archive size is outside the supported range.')

    checksum_text = source_call(
        metadata,
        password,
        shlex.join(['/usr/bin/sha256sum', '--', archive]),
        timeout=90,
    )
    checksum_fields = checksum_text.split()
    digest = checksum_fields[0] if checksum_fields else ''
    if not re.fullmatch(r'[a-f0-9]{64}', digest):
        raise ValueError('The source backup archive checksum could not be verified.')

    agent.trusted_chain(INBOX.parent)
    INBOX.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(INBOX, True)
    archive_path = INBOX / (directory.name + '-' + source_username + '.tar.gz')
    address, known_hosts, arguments, extra_env, askpass_directory = source_connection(metadata, password, reuse_host_key=True)
    descriptor = os.open(archive_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(descriptor, 'wb') as output:
            process = subprocess.Popen(arguments + [metadata['username'] + '@' + address,
                                         shlex.join(['/usr/bin/cat', archive])],
                                       stdin=subprocess.DEVNULL, stdout=output, stderr=subprocess.PIPE,
                                       env={**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C', **extra_env})
            _, error = process.communicate(timeout=6 * 60 * 60)
            output.flush()
            os.fsync(output.fileno())
        if process.returncode != 0 or archive_path.stat().st_size != archive_size:
            raise ValueError('The source backup transfer was interrupted or its size did not match.')
        digest = hashlib.sha256()
        with archive_path.open('rb') as stream:
            for block in iter(lambda: stream.read(1024 * 1024), b''):
                digest.update(block)
        if digest.hexdigest() != checksum_fields[0]:
            raise ValueError('The transferred source backup checksum does not match its receipt.')
        return archive_path, digest.hexdigest()
    except Exception:
        archive_path.unlink(missing_ok=True)
        raise
    finally:
        if askpass_directory:
            shutil.rmtree(askpass_directory, ignore_errors=True)


def run_destination_stage(archive_path, digest, account_id, actor):
    executable = shutil.which('asdesk-server-migration', path='/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin')
    if not executable:
        raise ValueError('The destination ASDesk migration CLI is unavailable.')
    agent.trusted_chain(Path(executable))
    for phase, arguments in (
        ('preflight', []),
        ('stage', ['--admin-id', str(actor)]),
    ):
        result = subprocess.run([executable, phase, '--archive', str(archive_path), '--sha256', digest,
                                 '--account-id', str(account_id), *arguments], capture_output=True, text=True,
                                timeout=4 * 60 * 60, check=False)
        if result.returncode != 0:
            detail = result.stderr.strip().removeprefix('Migration stopped: ')
            raise ValueError(detail[:500] or 'Destination backup staging failed.')
        if phase == 'stage':
            try:
                report = json.loads(result.stdout)
            except json.JSONDecodeError:
                raise ValueError('The destination staging worker returned an invalid report.') from None
            return report
    raise ValueError('Destination staging did not complete.')


def work(token):
    directory = job_directory(token)
    request_path = directory / 'request.json'
    request = read_json(request_path)
    metadata = request['metadata']
    password = None
    secret_path = Path(request['secret_file']) if request.get('secret_file') else None
    completed = []
    try:
        if secret_path:
            agent.trusted_chain(secret_path)
            agent.root_owned(secret_path, True)
            password = secret_path.read_text()
        update_job(directory, 'running', phase='destination_provisioning', message='Waiting for destination accounts to finish provisioning.')
        for item in metadata['accounts']:
            username = item['username']
            destination_id = item['destination_account_id']
            update_job(directory, 'running', phase='destination_provisioning', current_account=username,
                       message='Waiting for the destination account to become active.', accounts=completed)
            deadline = time.monotonic() + 30 * 60
            while time.monotonic() < deadline:
                account = agent.sql("SELECT status FROM hosting_accounts WHERE id=" + str(destination_id)
                                    + " AND username=" + agent.sql_text(username))
                if account == 'active':
                    break
                if account in ('failed', ''):
                    raise ValueError('Destination provisioning failed for ' + username + '.')
                time.sleep(10)
            else:
                raise ValueError('Destination provisioning timed out for ' + username + '.')

            backup_id = queue_source_backup(metadata, password, username)
            wait_source_backup(metadata, password, backup_id, directory, username)
            update_job(directory, 'running', phase='transferring', current_account=username,
                       message='Transferring and verifying the fresh full backup.', source_backup_id=backup_id,
                       accounts=completed)
            archive_path, digest = fetch_source_archive(metadata, password, backup_id, directory, username)
            report = run_destination_stage(archive_path, digest, destination_id, metadata['actor'])
            archive_path.unlink(missing_ok=True)
            completed.append({'username': username, 'destination_account_id': destination_id,
                              'source_backup_id': backup_id, 'destination_backup_id': report.get('destination_backup_id'),
                              'sha256': digest, 'state': 'staged'})
            update_job(directory, 'running', phase='staged', current_account=username,
                       message='Fresh backup transferred and staged for restore review.', accounts=completed)
        metadata['phase'] = 'complete'
        write_json(directory / 'metadata.json', metadata)
        update_job(directory, 'complete', phase='complete', current_account=None,
                   message='Fresh backups are staged. Review each destination restore before applying it.', accounts=completed)
    except (OSError, ValueError, subprocess.SubprocessError, agent.Refused) as error:
        metadata['phase'] = 'failed'
        write_json(directory / 'metadata.json', metadata)
        message = str(error) if isinstance(error, ValueError) else 'Migration stopped. Review source and destination worker logs.'
        update_job(directory, 'failed', phase='failed', message=message, accounts=completed)
    except Exception:
        metadata['phase'] = 'failed'
        write_json(directory / 'metadata.json', metadata)
        traceback.print_exc()
        update_job(directory, 'failed', phase='failed',
                   message='Migration worker stopped unexpectedly. Review its service log, then retry.',
                   accounts=completed)
    finally:
        request_path.unlink(missing_ok=True)
        if secret_path:
            secret_path.unlink(missing_ok=True)
        for known_hosts in SOURCE_KNOWN_HOSTS.values():
            known_hosts.unlink(missing_ok=True)
        SOURCE_KNOWN_HOSTS.clear()


def dispatch(request):
    operation = request.get('operation')
    if operation == 'start':
        return start_job(request)
    if operation == 'migration-status':
        return migration_status(request)
    if operation == 'retry-candidates':
        return retry_candidates(request)
    if operation in ('preflight', 'stage', 'status'):
        import asdesk_server_migration
        if operation == 'status':
            return asdesk_server_migration.status(request)
        return asdesk_server_migration.queue(request, operation)
    if operation != 'connect':
        raise ValueError('Unknown ASDesk migration SSH operation.')
    actor = request.get('actor')
    if type(actor) is not int or actor < 1 or agent.sql(
            f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1':
        raise ValueError('An active administrator is required to connect to a source server.')

    host = request.get('host')
    port = request.get('port')
    username = request.get('username')
    auth_method = request.get('auth_method')
    fingerprint = request.get('fingerprint')
    if (not isinstance(host, str) or not 1 <= len(host) <= 253 or type(port) is not int or not 1 <= port <= 65535
            or not isinstance(username, str) or not USERNAME.fullmatch(username)
            or auth_method not in ('key', 'password')
            or not isinstance(fingerprint, str) or not FINGERPRINT.fullmatch(fingerprint)):
        raise ValueError('Enter a valid host, SSH port, username, and SHA-256 host-key fingerprint.')
    address = resolved_address(host)
    identity = key_file(request.get('identity')) if auth_method == 'key' else None
    password = request.get('password') if auth_method == 'password' else None
    if auth_method == 'password' and (
            not isinstance(password, str) or not password or len(password) > 256
            or any(ord(char) < 32 or ord(char) == 127 for char in password)):
        raise ValueError('Enter a valid SSH password.')
    try:
        scan = command(['/usr/bin/ssh-keyscan', '-T', '5', '-p', str(port), '-t', 'ed25519,rsa,ecdsa', address], timeout=8)
    except subprocess.TimeoutExpired:
        raise ValueError('The source SSH host-key check timed out.') from None
    keys = [line for line in scan.stdout.splitlines() if line and not line.startswith('#')]
    if scan.returncode != 0 or not keys:
        raise ValueError('Could not read the source SSH host key. Check the host and SSH port.')

    pinned = []
    for line in keys:
        try:
            checked = command(['/usr/bin/ssh-keygen', '-lf', '-'], timeout=5, input_data=line+'\n')
        except subprocess.TimeoutExpired:
            raise ValueError('The source SSH host key could not be verified.') from None
        fields = checked.stdout.split()
        if checked.returncode == 0 and len(fields) >= 2 and fields[1] == fingerprint:
            pinned.append(line)
    if not pinned:
        raise ValueError('The source host-key fingerprint does not match. Verify it on the source server.')

    known_hosts = '/run/asdesk-migration-host-' + os.urandom(16).hex()
    descriptor = os.open(known_hosts, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            stream.write('\n'.join(pinned)+'\n')
        ssh_args = [
            '/usr/bin/ssh', '-F', '/dev/null', '-p', str(port),
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile='+known_hosts, '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'ConnectTimeout=8', '-o', 'ConnectionAttempts=1', '-o', 'ClearAllForwardings=yes',
            '-o', 'ForwardAgent=no', '-o', 'PermitLocalCommand=no', '-o', 'LogLevel=ERROR',
        ]
        askpass_directory = None
        extra_env = {}
        if auth_method == 'key':
            ssh_args += ['-i', str(identity), '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes']
        else:
            askpass_directory = Path(tempfile.mkdtemp(prefix='asdesk-migration-askpass-', dir='/run'))
            askpass = askpass_directory / 'askpass'
            descriptor = os.open(askpass, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o700)
            with os.fdopen(descriptor, 'w') as stream:
                stream.write('#!/bin/sh\nprintf \'%s\\n\' "$ASDESK_SSH_PASSWORD"\n')
            ssh_args += ['-o', 'BatchMode=no', '-o', 'PubkeyAuthentication=no',
                         '-o', 'PreferredAuthentications=keyboard-interactive,password',
                         '-o', 'NumberOfPasswordPrompts=1']
            extra_env = {'DISPLAY': 'asdesk:0', 'SSH_ASKPASS': str(askpass),
                         'SSH_ASKPASS_REQUIRE': 'force', 'ASDESK_SSH_PASSWORD': password}
        try:
            result = command(ssh_args + [username+'@'+address, REMOTE_INVENTORY], timeout=18,
                             extra_env=extra_env)
        finally:
            if askpass_directory is not None:
                for item in askpass_directory.iterdir():
                    item.unlink()
                askpass_directory.rmdir()
    except subprocess.TimeoutExpired:
        raise ValueError('The SSH connection timed out while reading source accounts.') from None
    finally:
        try:
            os.unlink(known_hosts)
        except FileNotFoundError:
            pass

    if result.returncode == 255:
        diagnostic = result.stderr.lower()
        if 'permission denied' in diagnostic:
            raise ValueError('SSH reached the source, but it rejected this login. Check the username and authentication method; root password login may be disabled.')
        if 'connection refused' in diagnostic:
            raise ValueError('The source refused the SSH connection. Check the SSH port and source firewall.')
        raise ValueError('SSH could not complete the connection. Check the source SSH service, network access, and selected credentials.')
    if result.returncode != 0:
        raise ValueError('SSH login succeeded, but the ASDesk account inventory query failed. Check MariaDB and /root/asdesk/database.cnf on the source; a non-root SSH user needs passwordless sudo access to the MariaDB command.')
    try:
        accounts = json.loads(result.stdout)
    except json.JSONDecodeError:
        raise ValueError('The source returned an unreadable account inventory.') from None
    if (not isinstance(accounts, list) or len(accounts) > 501 or any(
            not isinstance(item, dict) or not isinstance(item.get('username'), str)
            or not USERNAME.fullmatch(item['username']) or not isinstance(item.get('domain'), str)
            or not DOMAIN.fullmatch(item['domain'].lower())
            or item.get('status') not in ('active', 'ssl_pending', 'suspended')
            or not isinstance(item.get('package'), str) or len(item['package']) > 80
            or not isinstance(item.get('contact_name'), str) or not item['contact_name'].strip()
            or len(item['contact_name']) > 120 or not isinstance(item.get('contact_email'), str)
            or len(item['contact_email']) > 254 or '@' not in item['contact_email']
            or not isinstance(item.get('php_version'), str) or not re.fullmatch(r'[0-9.]{1,3}', item['php_version'])
            for item in accounts)):
        raise ValueError('The source returned an invalid account inventory.')
    if len(accounts) > 500:
        raise ValueError('The source has more than 500 eligible accounts. Narrow the source selection before fetching.')
    return {'accounts': accounts}


if __name__ == '__main__':
    if len(sys.argv) == 3 and sys.argv[1] == 'work' and JOB_TOKEN.fullmatch(sys.argv[2]):
        work(sys.argv[2])
    else:
        raise SystemExit('Migration job worker requires a valid job reference.')
