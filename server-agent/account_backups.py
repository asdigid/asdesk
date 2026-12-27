"""Account-scoped online backups, loaded only by the trusted account worker."""
import datetime
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tarfile

EXPORT = Path('/var/lib/asdesk-backups')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}


def digest(path):
    value = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024*1024), b''):
            value.update(block)
    return value.hexdigest()


def capture(command, target, timeout=1800):
    failure = None
    with target.open('xb') as stream:
        os.chmod(target, 0o600)
        try:
            result = subprocess.run(command, stdout=stream, stderr=subprocess.PIPE, timeout=timeout, env=ENV)
            if result.returncode:
                failure = {'returncode': result.returncode, 'stderr': result.stderr.decode('utf-8', errors='replace')[-8192:]}
        except subprocess.TimeoutExpired as error:
            raw = error.stderr or b''
            failure = {'returncode': None, 'stderr': raw.decode('utf-8', errors='replace')[-8192:] if isinstance(raw, bytes) else raw[-8192:], 'timeout_seconds': timeout}
        stream.flush()
        os.fsync(stream.fileno())
    if failure is None and not target.stat().st_size:
        failure = {'returncode': 0, 'stderr': 'The capture command returned an empty archive.'}
    if failure is not None:
        error_path = target.with_name(target.name+'.error.json')
        with error_path.open('x') as journal:
            os.chmod(error_path, 0o600)
            json.dump(dict(failure, component=target.name), journal, indent=2)
            journal.flush()
            os.fsync(journal.fileno())
        raise ValueError('Backup capture failed for '+target.name+'. Inspect the private '+error_path.name+' journal. No downloadable backup was published.')


def owned_registry(agent, name, groups, owner):
    path = agent.STATE/name/'registry.json'
    if not path.exists():
        return {group: {} for group in groups}
    agent.trusted_chain(path.parent)
    agent.root_owned(path, True)
    value = json.loads(path.read_text())
    if value.get('version') != 1 or any(not isinstance(value.get(group), dict) for group in groups):
        raise ValueError('Backup registry requires administrator review.')
    return {group: {key: row for key, row in value[group].items() if row.get('owner') == owner} for group in groups}


def sql_user_identity(name, username):
    if not isinstance(name, str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,31}', name) or not name.startswith(username+'_'):
        raise ValueError('Registered SQL user identity requires review.')
    # Account-name grammar requires a literal here, not a SQL value expression.
    return "'"+name+"'@'localhost'"


def prepare_export_directory(agent, group):
    agent.trusted_chain(EXPORT.parent)
    if not EXPORT.exists():
        EXPORT.mkdir(mode=0o750)
        os.chown(EXPORT, 0, group)
        # The root worker uses umask 0077, so set the intended mode explicitly.
        os.chmod(EXPORT, 0o750)
    agent.root_owned(EXPORT)
    info = EXPORT.stat()
    if not EXPORT.is_dir() or info.st_gid != group:
        raise ValueError('Backup download directory requires review.')
    if stat.S_IMODE(info.st_mode) == 0o700:
        os.chmod(EXPORT, 0o750)
    elif stat.S_IMODE(info.st_mode) != 0o750:
        raise ValueError('Backup download directory requires review.')


def load_storage(agent):
    storage_path = Path(__file__).with_name('backup_storage.py')
    agent.trusted_chain(storage_path)
    storage_loader = importlib.util.spec_from_file_location('asdig_account_backup_storage', storage_path)
    storage = importlib.util.module_from_spec(storage_loader)
    storage_loader.loader.exec_module(storage)
    return storage


def create(manager, row, spec, journal, user):
    agent = manager.agent
    storage = load_storage(agent)
    settings = storage.read(agent)
    archive_filename = storage.backup_filename(spec.username, manager.operation['id'], manager.operation['created_at'])
    manager.progress('backup')
    owner = str(spec.account_id)
    query = "SELECT COUNT(*) FROM domain_operations WHERE hosting_domain_id IN (SELECT id FROM hosting_domains WHERE hosting_account_id="+owner+") AND status IN ('queued','running')"
    if agent.sql(query) != '0' or agent.sql("SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id="+owner+" AND status IN ('queued','provisioning')") != '0':
        raise ValueError('Wait for pending domain operations before creating a backup.')
    for table in ('sql_operations', 'mail_operations'):
        if agent.sql('SELECT COUNT(*) FROM '+table+' WHERE hosting_account_id='+owner+" AND status IN ('queued','running')") != '0':
            raise ValueError('Wait for pending database and mail operations before creating a backup.')
    sql = owned_registry(agent, 'sql-manager', ('databases', 'users'), spec.account_id)
    mail = owned_registry(agent, 'mail-manager', ('domains', 'mailboxes', 'aliases'), spec.account_id)
    storage_scopes = [spec.home] + [Path(item['home']) for item in mail['mailboxes'].values()]
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        mount = Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match.group(1), 8)), line.split()[4]))
        if any(scope in mount.parents for scope in storage_scopes):
            raise ValueError('Nested account or mailbox mounts require a separate backup plan.')
    if shutil.disk_usage(manager.directory).free < 1024**3:
        raise ValueError('At least 1 GiB free staging space is required for backup.')
    work = manager.directory/'account-backup'
    work.mkdir(mode=0o700)
    # Read account-controlled files with the account identity, never as root.
    capture(['/usr/sbin/runuser', '-u', spec.username, '--', '/usr/bin/tar', '--one-file-system', '--exclude=./.asdig-file-trash', '--exclude=./.asdesk-file-trash', '-czf', '-', '-C', str(spec.home), '.'], work/'home.tar.gz')
    module_path = Path(__file__).with_name('sql_manager.py')
    agent.trusted_chain(module_path)
    loader = importlib.util.spec_from_file_location('asdig_backup_sql', module_path)
    module = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(module)
    for name in sql['databases']:
        if not re.fullmatch(re.escape(spec.username)+r'_[a-z0-9_]{1,48}', name):
            raise ValueError('Registered database identity requires review.')
        if module.admin_sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA="+agent.sql_text(name)+" AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'") != '0':
            raise ValueError('Non-transactional tables require an offline backup; nothing was published.')
        capture(['/usr/bin/mariadb-dump', '--no-defaults', '--protocol=socket', '--socket=/var/lib/mysql/mysql.sock', '--user=root', '--single-transaction', '--skip-lock-tables', '--hex-blob', '--routines', '--events', '--triggers', '--databases', name], work/(name+'.sql'))
    statements = []
    for name, metadata in sql['users'].items():
        if not re.fullmatch(re.escape(spec.username)+r'_[a-z0-9_]{1,48}', name):
            raise ValueError('Registered SQL user identity requires review.')
        identity = sql_user_identity(name, spec.username)
        statements.append({'user': name, 'create': module.admin_sql('SHOW CREATE USER '+identity), 'grants': module.admin_sql('SHOW GRANTS FOR '+identity), 'registry': metadata})
    manager.write_private(work/'sql-users.json', statements)
    resources = {}
    definitions = [('domains', 'mail_domains', 'name', ['name', 'hosting_account_id', 'enabled']),
                   ('mailboxes', 'mailboxes', 'email', ['email', 'domain', 'local_part', 'password', 'home', 'quota_bytes', 'enabled']),
                   ('aliases', 'mail_aliases', 'source', ['source', 'domain', 'destination', 'enabled'])]
    for group, table, column, fields in definitions:
        resources[group] = []
        for name, metadata in mail[group].items():
            if metadata.get('username') != spec.username:
                raise ValueError('Mail ownership identity requires review.')
            pairs = ','.join("'"+field+"',"+field for field in fields)
            raw = module.admin_sql('SELECT JSON_OBJECT('+pairs+') FROM asdesk_mail.'+table+' WHERE '+column+'='+agent.sql_text(name))
            if not raw:
                raise ValueError('Registered mail resource is missing.')
            current = json.loads(raw)
            resources[group].append(current)
            if group == 'mailboxes':
                local, domain = name.split('@')
                if not re.fullmatch(r'[a-z0-9][a-z0-9._+-]*', local) or not re.fullmatch(r'[a-z0-9.-]+', domain):
                    raise ValueError('Invalid registered mail address.')
                home = Path('/var/vmail/asdesk')/domain/local
                if metadata.get('home') != str(home) or current['home'] != str(home):
                    raise ValueError('Mailbox storage changed; review required.')
                for component in (home, *home.parents):
                    if component.is_symlink():
                        raise ValueError('Symlinked mailbox storage requires review.')
                capture(['/usr/sbin/runuser', '-u', 'asdeskmail', '--', '/usr/bin/tar', '--one-file-system', '-czf', '-', '-C', '/var/vmail/asdesk', domain+'/'+local], work/('mail-'+name+'.tar.gz'))
    manager.write_private(work/'mail.json', {'registry': mail, 'resources': resources})
    raw = agent.sql("SELECT JSON_OBJECT('domain',name,'kind',kind,'parent_domain',parent_domain,'document_root',document_root,'status',status,'php_version',php_version,'ssl_requested',ssl_requested) FROM hosting_domains WHERE hosting_account_id="+owner)
    domains = [json.loads(line) for line in raw.splitlines() if line]
    manager.write_private(work/'domains.json', domains)
    manager.write_private(work/'account.json', {'account': row, 'journal': journal, 'uid': user.pw_uid, 'gid': user.pw_gid})
    if manager.dns is not None:
        names = {spec.domain} | {item['domain'] for item in domains}
        agent.trusted_chain(Path(__file__).with_name('dns_manager.py'))
        from dns_manager import account_dns_manager
        custom_dns = account_dns_manager(manager).account_txt_snapshot(spec.account_id)
        if custom_dns:
            manager.write_private(work/'dns-custom.json', custom_dns)
        dns_module = __import__(manager.dns.__class__.__module__, fromlist=['zone_chain'])
        for zone, zone_filename in manager.dns.zones.items():
            if zone not in names:
                continue
            path = Path(zone_filename)
            dns_module.zone_chain(agent, path)
            agent.root_owned(path)
            agent.create_file(work/('dns-'+zone+'.zone'), path.read_text(), 0o600)
    for name in ('nginx.conf', 'php.conf', 'php.suspended.conf'):
        source = manager.directory/name
        if source.exists():
            agent.create_file(work/name, source.read_text(), 0o600)
    manager.progress('verification')
    files = {path.name: {'bytes': path.stat().st_size, 'sha256': digest(path)} for path in sorted(work.iterdir())}
    manifest = {'format': 'asdig-account-backup', 'version': 1, 'operation_id': manager.operation['id'], 'username': spec.username,
                'created_at': datetime.datetime.now(datetime.timezone.utc).isoformat(),
                'consistency': 'Online backup: files, mail and databases are captured separately; not an atomic snapshot.',
                'limitations': ['External resources, calendar/address-book data, mail ACL/send-as mappings, DKIM keys and custom service configuration are not included.', 'Certificates must be reissued and DNS reviewed on another server.'], 'files': files}
    manager.write_private(work/'manifest.json', manifest)
    archive = manager.directory/'account.tar.gz'
    with tarfile.open(archive, 'x:gz') as output:
        output.add(work, arcname='asdig-account', recursive=True)
    os.chmod(archive, 0o600)
    with tarfile.open(archive, 'r:gz') as check:
        if set(check.getnames()) != {'asdig-account', 'asdig-account/manifest.json'} | {'asdig-account/'+name for name in files}:
            raise ValueError('Archive verification failed.')
        for name, entry in files.items():
            value = hashlib.sha256()
            with check.extractfile('asdig-account/'+name) as stream:
                for block in iter(lambda: stream.read(1024*1024), b''):
                    value.update(block)
            if value.hexdigest() != entry['sha256']:
                raise ValueError('Archive checksum verification failed.')
    storage.local_directory(agent, settings['local_directory'])
    archive_module_path = Path(__file__).with_name('account_backup_archive.py')
    agent.trusted_chain(archive_module_path)
    archive_loader = importlib.util.spec_from_file_location('asdig_account_backup_archive', archive_module_path)
    archive_module = importlib.util.module_from_spec(archive_loader)
    archive_loader.loader.exec_module(archive_module)
    storage_class = manager.operation['backup_storage_class']
    target = archive_module.publish(agent, settings, spec.username, manager.operation['id'], archive, storage_class, archive_filename)
    checksum = digest(target)
    if checksum != digest(archive):
        target.unlink(missing_ok=True)
        raise ValueError('Published backup checksum failed.')
    size = target.stat().st_size
    manager.write_private(manager.directory/'backup-result.json', {
        'bytes': size, 'sha256': checksum, 'filename': archive_filename,
        'archive_path': str(target), 'storage': storage_class, 'manifest': manifest,
    })
    # The verified archive and its receipt are durable. Only the private archive
    # is still needed for optional remote delivery.
    try:
        shutil.rmtree(work)
        delivery, message = storage.deliver(agent, settings, archive, manager.operation['id'],
                                            filename=archive_filename, primary_path=target)
        manager.write_private(manager.directory/'backup-delivery.json', delivery)
        archive_metadata = agent.sql_text(json.dumps({'archive_path': str(target), 'storage': storage_class}))
        agent.sql("UPDATE account_operations SET payload=JSON_SET(COALESCE(payload,JSON_OBJECT()),'$.backup_storage',JSON_EXTRACT("+archive_metadata+",'$')) WHERE id="+str(manager.operation['id']))
        return message
    finally:
        archive.unlink(missing_ok=True)
