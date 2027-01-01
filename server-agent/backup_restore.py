"""Verified website restoration with account suspension and activation recovery."""
import hashlib
import importlib.util
import os
import secrets
import shutil
import subprocess
import tempfile
import json
from pathlib import Path, PurePosixPath
import re
import tarfile
import time

EXPORT = Path('/var/lib/asdesk-backups')


def backup_archive(agent, identifier):
    raw = agent.sql("SELECT account_username FROM account_operations WHERE id="+str(int(identifier))+" AND action='backup' AND status='succeeded'")
    if not raw:
        raise ValueError('Choose an available completed backup.')
    module_path = Path(__file__).with_name('account_backup_archive.py')
    agent.trusted_chain(module_path)
    spec = importlib.util.spec_from_file_location('asdig_account_backup_archive_resolver', module_path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module.resolve(agent, int(identifier), raw)


def digest(path):
    value = hashlib.sha256()
    with path.open('rb') as source:
        for block in iter(lambda: source.read(1024*1024), b''):
            value.update(block)
    return value.hexdigest()


def inspect_members(archive, max_members=200000, max_bytes=512*1024**3, timeout=120, directories=None):
    """Bounded metadata review only; no paths or links are materialized."""
    seen = set()
    files = 0
    links = 0
    size = 0
    started = time.monotonic()
    for member in archive:
        path = PurePosixPath(member.name)
        if path.is_absolute() or '..' in path.parts or '\\' in member.name or any(ord(char) < 32 for char in member.name):
            raise ValueError('Backup contains an unsafe archive path.')
        name = str(path)
        if name in seen:
            raise ValueError('Backup contains duplicate archive paths.')
        seen.add(name)
        if directories is not None and member.isdir():
            directories.add(name)
        if len(seen) > max_members or member.size < 0 or time.monotonic()-started > timeout:
            raise ValueError('Backup exceeds restore review limits.')
        size += member.size
        if size > max_bytes:
            raise ValueError('Backup exceeds expanded-size review limits.')
        if member.issym() or member.islnk():
            links += 1
        elif member.isfile():
            files += 1
        elif not member.isdir():
            raise ValueError('Backup contains device or special files.')
    return {'members': len(seen), 'files': files, 'links': links, 'expanded_bytes': size}


def missing_website_files(archive_path, spec, sites, limit=1000):
    """List bounded regular files that are absent beneath existing registered sites."""
    candidates = {}
    prefixes = {}
    for domain, root_value in sites.items():
        root = Path(root_value)
        if not root.is_relative_to(spec.home) or root.is_symlink() or not root.is_dir():
            continue
        relative = root.relative_to(spec.home)
        prefixes[str(relative)] = (domain, root)
        candidates[domain] = []
    if not prefixes:
        return {}
    started = time.monotonic()
    scanned = 0
    with tarfile.open(archive_path, 'r:gz') as outer:
        member = outer.getmember('asdig-account/home.tar.gz')
        with outer.extractfile(member) as stream, tarfile.open(fileobj=stream, mode='r|gz') as home:
            for item in home:
                scanned += 1
                if scanned > 200000 or time.monotonic() - started > 120:
                    raise ValueError('Website file inventory exceeds restore review limits.')
                if not item.isfile():
                    continue
                path = PurePosixPath(item.name)
                name = str(path)
                for prefix, (domain, root) in prefixes.items():
                    if not name.startswith(prefix + '/'):
                        continue
                    parts = path.parts[len(PurePosixPath(prefix).parts):]
                    if (not parts or any(part in ('.', '..') or not re.fullmatch(r'[A-Za-z0-9_.-]+', part) for part in parts)
                            or len(candidates[domain]) >= limit):
                        break
                    current = root
                    safe = True
                    for part in parts[:-1]:
                        current = current / part
                        try:
                            info = current.lstat()
                        except FileNotFoundError:
                            break
                        if not current.is_dir() or current.is_symlink():
                            safe = False
                            break
                    if not safe:
                        continue
                    target = root.joinpath(*parts)
                    if not os.path.lexists(target):
                        candidates[domain].append('/'.join(parts))
                    break
    return {domain: sorted(paths) for domain, paths in candidates.items() if paths}


def additional_sites(agent, spec):
    return agent.sql('SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id='+str(spec.account_id)) != '0'


def website_roots(agent, spec):
    rows = agent.sql("SELECT JSON_OBJECT('domain',name,'document_root',document_root) FROM hosting_domains WHERE hosting_account_id="+str(spec.account_id))
    return {**{item['domain']: item['document_root'] for item in map(json.loads, rows.splitlines())},
            spec.domain: spec.document_root}


def check_missing_website(spec, document, roots):
    relative = document.relative_to(spec.home)
    if not relative.parts or os.path.lexists(document):
        raise ValueError('Website recovery requires a missing document root.')
    if not document.parent.is_dir() or document.parent.resolve() != document.parent:
        raise ValueError('The website parent must exist without symlinks.')
    for root in roots.values():
        other = Path(root)
        if not other.is_absolute():
            raise ValueError('A registered website path requires review.')
        if other == document:
            continue
        other = other.resolve()
        if other == document or other in document.parents or document in other.parents:
            raise ValueError('Another registered site overlaps the website directory.')


def check_missing_primary(agent, spec):
    check_missing_website(spec, Path(spec.document_root), website_roots(agent, spec))


def archived_website_inventory(spec, sites, directories):
    """Read explicit site metadata, with path-based classification for older backups."""
    inventory = {}
    names = {site['domain'] for site in sites}
    for site in sites:
        domain = site['domain']
        root = Path(site['document_root'])
        if domain == spec.domain or not root.is_relative_to(spec.home):
            continue
        relative = root.relative_to(spec.home)
        kind = site.get('kind')
        parent = site.get('parent_domain')
        if kind is None:
            label, _, suffix = domain.partition('.')
            parent = suffix if suffix == spec.domain or suffix in names else None
            kind = 'subdomain' if parent else 'addon'
            expected_label = label if parent == spec.domain else domain
            # Legacy archives cannot distinguish a shared-root alias from a custom site.
            if relative.parts[:2] != ('domains', expected_label):
                continue
        if kind not in ('addon', 'subdomain') or str(relative) not in directories:
            continue
        inventory[domain] = {'kind': kind, 'parent_domain': parent, 'document_root': str(root),
                             'php_version': site['php_version'], 'ssl_requested': site['ssl_requested']}
    return inventory


def preflight_website_recreation(manager, spec, inventory):
    import domains
    import pwd
    agent = manager.agent
    actor = manager.operation.get('requested_by')
    if type(actor) is not int or agent.sql(
            "SELECT COUNT(*) FROM users WHERE is_admin=1 AND is_active=1 AND id="+str(actor)) != '1':
        raise ValueError('Only an active administrator can recreate websites.')
    if manager.row(spec.account_id)['status'] not in ('active', 'ssl_pending'):
        raise ValueError('The destination account must be active to recreate websites.')
    if not inventory or manager.dns is None:
        raise ValueError('Review a backup with recoverable website domains and an available DNS worker.')
    worker = domains.Domains(agent, manager.configuration, manager.dns, manager)
    user = pwd.getpwnam(spec.username)
    roots = website_roots(agent, spec)
    ordered = sorted(inventory, key=lambda domain: (inventory[domain]['kind'] != 'addon', domain.count('.'), domain))
    plans = []
    for domain in ordered:
        site = inventory[domain]
        candidate = {**site, 'id': 1, 'name': domain, 'hosting_account_id': spec.account_id, 'created_by': actor}
        domains.plan(candidate, spec, manager.configuration, user.pw_uid, user.pw_gid, allow_custom=True)
        if domain in roots and roots[domain] != site['document_root']:
            raise ValueError('Registered website path differs from the backup: '+domain)
        if domain not in roots:
            target = Path(site['document_root'])
            if os.path.lexists(target):
                raise ValueError('Unregistered website directory already exists: '+domain)
            if agent.sql('SELECT COUNT(*) FROM hosting_domains WHERE name='+agent.sql_text(domain)) != '0':
                raise ValueError('The hostname is registered to another hosting account: '+domain)
        plans.append(candidate)
    destinations = {**roots, **{site['name']: site['document_root'] for site in plans}}
    registered_primary = set(agent.sql('SELECT primary_domain FROM hosting_accounts').splitlines())
    for site in plans:
        if site['name'] in registered_primary:
            raise ValueError('The hostname belongs to a primary hosting account: '+site['name'])
        target = Path(site['document_root'])
        if target.parent.resolve() != target.parent:
            raise ValueError('The website parent path contains a symlink: '+site['name'])
        for name, root in destinations.items():
            if name == site['name']:
                continue
            other = Path(root).resolve()
            if other == target or other in target.parents or target in other.parents:
                raise ValueError('Website recovery paths overlap: '+site['name']+' and '+name)
    return worker, plans


def recreate_website(manager, spec, base, confirmation, worker, site):
    agent = manager.agent
    domain = site['name']
    name = agent.sql_text(domain)
    existing = agent.sql('SELECT id FROM hosting_domains WHERE name='+name)
    if existing:
        row = worker.record(int(existing))
        if (row['hosting_account_id'] != spec.account_id or row['kind'] != site['kind']
                or row['document_root'] != site['document_root']
                or row['status'] not in ('active', 'dns_pending', 'ssl_pending')):
            raise ValueError('Existing website requires administrator review: '+domain)
        if os.path.lexists(row['document_root']):
            return 'Website is already registered and its directory was preserved.'
        return restore_files(manager, spec, base, confirmation, missing_primary=True, website_domain=domain)

    columns = ('hosting_account_id', 'name', 'kind', 'parent_domain', 'document_root', 'php_version', 'ssl_requested', 'created_by')
    values = ','.join('NULL' if site[key] is None else agent.sql_text(str(int(site[key])) if key == 'ssl_requested' else str(site[key]))
                      for key in columns)
    agent.sql('INSERT INTO hosting_domains ('+','.join(columns)+',status,stage,ssl_status,created_at,updated_at) VALUES ('
              +values+",'provisioning','queued',"+agent.sql_text('pending' if site['ssl_requested'] else 'not_requested')
              +",UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    domain_id = int(agent.sql('SELECT id FROM hosting_domains WHERE name='+name))
    try:
        worker.create(worker.record(domain_id), restore_operation=manager.operation['id'],
                      restore_files=lambda _: restore_files(manager, spec, base, confirmation,
                                                            missing_primary=True, website_domain=domain))
    except Exception as error:
        worker.save(worker.state/(str(domain_id)+'-error.json'), {'error': str(error)})
        worker.update(domain_id, status='failed', stage='failed',
                      message='Website recovery stopped. Review the private domain journal.', next_attempt_at=None)
        raise
    return 'Website registered and files restored. Check DNS and HTTPS before cutover.'


def archived_custom_dns(manager, spec, outer, entries, domains):
    if manager.dns is None:
        return []
    manager.agent.trusted_chain(Path(__file__).with_name('dns_manager.py'))
    from dns_manager import account_dns_manager
    names = {spec.domain, *domains}
    if 'dns-custom.json' in entries:
        member = outer.getmember('asdig-account/dns-custom.json')
        if member.size > 5*1024*1024:
            raise ValueError('Archived custom DNS records exceed the restore review limit.')
        with outer.extractfile(member) as stream:
            records = json.load(stream)
        if not isinstance(records, list) or len(records) > 5000:
            raise ValueError('Invalid archived custom DNS record list.')
        return records

    worker = account_dns_manager(manager)
    records = []
    for zone in sorted(names):
        filename = 'dns-'+zone+'.zone'
        if filename not in entries:
            continue
        member = outer.getmember('asdig-account/'+filename)
        if member.size > 5*1024*1024:
            continue
        with outer.extractfile(member) as stream:
            try:
                rows = worker.archived_zone_records(zone, stream.read())
            except (ValueError, manager.agent.Refused):
                continue
        protected = worker.r.protected(rows, zone, manager.configuration.get('protected_domains', []))
        cuts = {row['name'].rstrip('.') for row in rows
                if row['type'] in ('NS', 'DNAME') and row['name'] != zone+'.'}
        for row in rows:
            name = row['name'].rstrip('.')
            if (worker.nearest_zone(name, names) == zone and not worker.nearest_zone(name, cuts)
                    and worker.custom_txt(row, zone, protected)):
                records.append({key: row[key] for key in ('name', 'type', 'ttl', 'value')})
    return records


def restore_custom_dns(manager, spec, records):
    from dns_manager import account_dns_manager
    count = account_dns_manager(manager).restore_account_txt(spec.account_id, records, manager.directory)
    return f'Restored {count} custom TXT records.' if count else 'The archived custom TXT records are already present.'


def custom_dns_for_domain(records, domain, domains):
    if not isinstance(domain, str):
        raise ValueError('Choose a reviewed DNS domain.')
    child_zones = [name for name in domains if name != domain and name.endswith('.' + domain)]
    scoped = []
    for record in records:
        name = record.get('name', '').rstrip('.').lower() if isinstance(record, dict) else ''
        if (name == domain or name.endswith('.' + domain)) and not any(
                name == child or name.endswith('.' + child) for child in child_zones):
            scoped.append(record)
    return scoped


def review(manager, spec, changes):
    if not isinstance(changes, dict) or set(changes) != {'backup_id'} or type(changes['backup_id']) is not int or changes['backup_id'] < 1:
        raise ValueError('Invalid source backup identity.')
    key = changes['backup_id']
    agent = manager.agent
    source = manager.get(key)
    if source['action'] != 'backup' or source['status'] != 'succeeded' or source['hosting_account_id'] != spec.account_id or source['account_username'] != spec.username:
        raise ValueError('Choose a completed backup belonging to this account.')
    source_payload = source['payload']
    if isinstance(source_payload, str):
        source_payload = json.loads(source_payload)
    deletion = source_payload.get('backup_deletion', {})
    if deletion.get('pending_operation_id') or deletion.get('local_deleted'):
        raise ValueError('Local backup was deleted or deletion is pending.')
    receipt = agent.STATE/'operations'/str(key)/'backup-result.json'
    agent.trusted_chain(receipt)
    agent.root_owned(receipt, True)
    recorded = json.loads(receipt.read_text())
    archive_path = backup_archive(agent, key)
    if not archive_path.is_file() or not re.fullmatch(r'[a-f0-9]{64}', recorded.get('sha256', '')):
        raise ValueError('Backup verification receipt is unavailable.')
    manager.progress('verification')
    actual = digest(archive_path)
    if archive_path.stat().st_size != recorded.get('bytes') or actual != recorded['sha256']:
        raise ValueError('Backup archive checksum changed. Restore review was refused.')
    report = {'source_backup_id': key, 'source_sha256': actual, 'target_account_id': spec.account_id,
              'target_username': spec.username, 'target_domain': spec.domain, 'target_document_root': spec.document_root, 'components': [],
              'restore_ready': False, 'mode': 'review_only',
              'limitations': [], 'next': 'Website-only restore is available for a primary-only account with automatic suspension and reactivation with its website inside the backed-up home. Verified SQL dumps can be restored into a new database. Mail recovery and automatic account recreation are separate.'}
    source_payload = source.get('payload') or {}
    if isinstance(source_payload, str):
        source_payload = json.loads(source_payload)
    report['staged_migration'] = bool(source_payload.get('asdig_migration'))
    website_directories = set()
    with tarfile.open(archive_path, 'r:gz') as outer:
        members = outer.getmembers()
        if len(members) > 10000:
            raise ValueError('Backup outer archive exceeds review limits.')
        names = [item.name for item in members]
        if len(names) != len(set(names)):
            raise ValueError('Duplicate outer backup members.')
        manifest_member = outer.getmember('asdig-account/manifest.json')
        if not manifest_member.isfile() or manifest_member.size > 1024*1024:
            raise ValueError('Invalid backup manifest.')
        manifest = json.load(outer.extractfile(manifest_member))
        if manifest.get('format') != 'asdig-account-backup' or manifest.get('version') != 1 or manifest.get('username') != spec.username or manifest.get('operation_id') != key:
            raise ValueError('Backup format or account identity changed.')
        entries = manifest.get('files')
        if not isinstance(entries, dict) or len(entries) > 9998 or 'home.tar.gz' not in entries:
            raise ValueError('Backup component list is incomplete.')
        expected = {'asdig-account', 'asdig-account/manifest.json'} | {'asdig-account/'+name for name in entries}
        if set(names) != expected:
            raise ValueError('Unexpected backup archive members.')
        for name, details in entries.items():
            if not isinstance(name, str) or PurePosixPath(name).name != name or '\\' in name:
                raise ValueError('Unsafe backup component name.')
            member = outer.getmember('asdig-account/'+name)
            if not member.isfile() or member.size != details.get('bytes'):
                raise ValueError('Invalid backup component size or type.')
            value = hashlib.sha256()
            with outer.extractfile(member) as stream:
                for block in iter(lambda: stream.read(1024*1024), b''):
                    value.update(block)
            if value.hexdigest() != details.get('sha256'):
                raise ValueError('Backup component checksum mismatch.')
            component = {'name': name, 'bytes': member.size, 'checksum': 'verified', 'sha256': details['sha256']}
            if name.endswith('.tar.gz'):
                with outer.extractfile(member) as stream, tarfile.open(fileobj=stream, mode='r|gz') as inner:
                    component.update(inspect_members(inner, directories=website_directories if name == 'home.tar.gz' else None))
            report['components'].append(component)
        archived_roots = {}
        archived_sites = []
        for name in ('account.json', 'domains.json'):
            if name not in entries or entries[name]['bytes'] > 1024*1024:
                continue
            with outer.extractfile('asdig-account/'+name) as stream:
                metadata = json.load(stream)
            if name == 'account.json':
                archived_roots[spec.domain] = metadata.get('account', {}).get('document_root')
            else:
                archived_sites = metadata
                archived_roots.update({item['domain']: item['document_root'] for item in archived_sites
                                       if item['domain'] != spec.domain})
        report['archived_websites'] = archived_website_inventory(spec, archived_sites, website_directories)
        custom_dns = archived_custom_dns(manager, spec, outer, entries, report['archived_websites'])
        report['custom_dns_record_count'] = len(custom_dns)
        report['custom_dns_by_domain'] = {
            domain: len(custom_dns_for_domain(custom_dns, domain, {spec.domain, *report['archived_websites'].keys()}))
            for domain in {spec.domain, *report['archived_websites'].keys()}
        }
        manager.write_private(manager.directory/'restore-custom-dns.json', custom_dns)
        roots = website_roots(agent, spec)
        report['backed_up_websites'] = []
        report['restorable_websites'] = {}
        file_restore_roots = {}
        for domain, root in roots.items():
            if archived_roots.get(domain) != root:
                continue
            document = Path(root)
            if not document.is_relative_to(spec.home) or str(document.relative_to(spec.home)) not in website_directories:
                continue
            report['backed_up_websites'].append(domain)
            file_restore_roots[domain] = root
            try:
                check_missing_website(spec, document, roots)
            except ValueError:
                continue
            report['restorable_websites'][domain] = root
        report['file_restore_websites'] = missing_website_files(
            archive_path, spec, file_restore_roots
        )
        report['file_restore_roots'] = {
            domain: file_restore_roots[domain] for domain in report['file_restore_websites']
        }
        report['limitations'] = manifest.get('limitations', [])
        report['consistency'] = manifest.get('consistency', 'Unknown snapshot consistency')
    if any(item['name'] in ('sql-users.json', 'mail.json') for item in report['components']):
        manager.agent.trusted_chain(Path(__file__).with_name('native_restore_resources.py'))
        import native_restore_resources
        report['resources'] = native_restore_resources.summary(archive_path, spec.username)
    if report['staged_migration']:
        report['next'] = ('Copy the primary domain first, then process each additional domain separately. Assign database dumps to the domain that uses them. '
                          'Review public DNS records and HTTPS for every domain before moving traffic.')
    if additional_sites(agent, spec):
        try:
            check_missing_primary(agent, spec)
        except ValueError:
            report['missing_primary_restore'] = False
        else:
            report['missing_primary_restore'] = True
    manager.write_private(manager.directory/'restore-review.json', report)
    # The panel receives this sanitized report, never account credentials or mail contents.
    agent.sql("UPDATE account_operations SET payload=JSON_SET(payload,'$.restore_review',JSON_EXTRACT("+agent.sql_text(json.dumps(report))+",'$')) WHERE id="+str(manager.operation['id']))
    return 'Backup checksums and archive paths reviewed. No account data was changed. Review component coverage and recovery limitations before proceeding.'


def validate_restore_request(manager, spec, changes, confirmation):
    if not isinstance(changes, dict) or set(changes) != {'backup_id', 'review_id', 'revision'} or confirmation != 'RESTORE':
        raise ValueError('Website restoration requires a reviewed source and RESTORE confirmation.')
    for key in ('backup_id', 'review_id'):
        if type(changes[key]) is not int or changes[key] < 1:
            raise ValueError('Invalid restore reference.')
    if not isinstance(changes['revision'], str) or not re.fullmatch(r'[a-f0-9]{64}', changes['revision']):
        raise ValueError('Invalid restore review revision.')
    previous = manager.get(changes['review_id'])
    if previous['action'] != 'restore_review' or previous['status'] != 'succeeded' or previous['hosting_account_id'] != spec.account_id:
        raise ValueError('Choose a completed restore review for this account.')
    path = manager.agent.STATE/'operations'/str(changes['review_id'])/'restore-review.json'
    manager.agent.trusted_chain(path)
    manager.agent.root_owned(path, True)
    previous_report = json.loads(path.read_text())
    if previous_report.get('source_backup_id') != changes['backup_id'] or previous_report.get('source_sha256') != changes['revision'] or previous_report.get('target_document_root') != spec.document_root:
        raise ValueError('Restore source or target changed. Run a new restore review.')
    return previous_report


def prepare_database_dump(source, target, name):
    """Remove the native dump's initial CREATE DATABASE and USE statements."""
    identifier = re.escape(name.encode())
    create = re.compile(rb'CREATE DATABASE /\*!32312 IF NOT EXISTS\*/ `' + identifier
                        + rb'`(?: /\*(?:M)?![0-9]+ [^*]*\*/)*;')
    use = b'USE `' + name.encode() + b'`;'
    marker = b'-- Current Database: `' + name.encode() + b'`'
    state = 0
    for _ in range(200):
        line = source.readline(16385)
        if not line or len(line) > 16384:
            break
        stripped = line.rstrip(b'\r\n')
        if state == 0:
            if stripped == marker:
                state = 1
            else:
                target.write(line)
        elif not stripped or stripped.rstrip() == b'--':
            continue
        elif state == 1 and create.fullmatch(stripped):
            state = 2
        elif state == 2 and stripped == use:
            shutil.copyfileobj(source, target, 1024 * 1024)
            target.seek(0)
            return
        else:
            break
    raise ValueError('This SQL dump does not have the expected native MariaDB database header.')


def restore_database(manager, row, spec, changes, confirmation):
    if not isinstance(changes, dict) or set(changes) != {'backup_id', 'review_id', 'revision', 'source_database', 'suffix'}:
        raise ValueError('Invalid database restore request.')
    validate_restore_request(manager, spec, {key: changes[key] for key in ('backup_id', 'review_id', 'revision')}, confirmation)
    name = changes['source_database']
    if not isinstance(name, str) or not re.fullmatch(re.escape(spec.username) + r'_[a-z0-9_]{1,48}', name):
        raise ValueError('Choose a database from the reviewed backup.')
    agent = manager.agent
    old_report = agent.STATE/'operations'/str(changes['review_id'])/'restore-review.json'
    components = json.loads(old_report.read_text())['components']
    filename = name + '.sql'
    component = next((item for item in components if item['name'] == filename), None)
    if component is None or not component.get('sha256'):
        raise ValueError('Run a new backup review and select a verified database dump.')
    review(manager, spec, {'backup_id': changes['backup_id']})
    current = json.loads((manager.directory/'restore-review.json').read_text())
    if current['source_sha256'] != changes['revision']:
        raise ValueError('The backup changed after review.')
    if component['bytes'] * 2 > shutil.disk_usage(manager.directory).free:
        raise ValueError('Insufficient staging space for the SQL dump.')
    with tempfile.TemporaryFile(dir=manager.directory) as dump:
        with tarfile.open(backup_archive(agent, changes['backup_id']), 'r:gz') as archive:
            member = archive.getmember('asdig-account/' + filename)
            if not member.isfile() or member.size != component['bytes']:
                raise ValueError('Database dump changed after review.')
            with archive.extractfile(member) as source:
                checksum = hashlib.sha256()
                with tempfile.TemporaryFile(dir=manager.directory) as original:
                    for block in iter(lambda: source.read(1024 * 1024), b''):
                        checksum.update(block)
                        original.write(block)
                    if checksum.hexdigest() != component['sha256']:
                        raise ValueError('Database dump checksum changed.')
                    original.seek(0)
                    prepare_database_dump(original, dump, name)
        owner = {'id': spec.account_id, 'username': spec.username, 'package_snapshot': row.get('package_snapshot')}
        outcome = import_new_database(agent, owner, changes['suffix'], name, dump, manager.progress,
                                      lambda data: manager.write_private(manager.directory/'database-restore.json', data))
    return f"Restored {outcome['tables']} tables into {outcome['database']}. Assign application access in SQL Manager."


def import_new_database(agent, owner, suffix, name, dump, progress, record, *, client_user=None):
    import sql_manager
    import sql_rules

    sql = sql_manager.Manager(agent, sql_rules)
    sql.server()
    database = sql.creation_preflight(owner, suffix)
    identifier = sql_rules.identifier(database)
    importer = 'asdig_imp_' + secrets.token_hex(10)
    login = sql_rules.user_literal(importer)
    password = secrets.token_hex(32)
    created = user_created = registered = False
    record({'source': name, 'database': database, 'importer': importer, 'phase': 'prepared'})
    progress('database')
    try:
        sql.sql('CREATE DATABASE ' + identifier + ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        created = True
        sql.sql("CREATE USER " + login + " IDENTIFIED BY '" + password + "'")
        user_created = True
        sql.sql('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, LOCK TABLES, REFERENCES ON '
                + sql_rules.grant_identifier(database) + '.* TO ' + login)
        progress('importing')
        command = [arg for arg in sql_manager.ADMIN if arg != '--user=root']
        command += ['--user=' + importer, '--binary-mode', '--local-infile=0', '--skip-reconnect', '--database=' + database]
        result = subprocess.run(command, stdin=dump, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8', 'MYSQL_PWD': password},
                                timeout=600, user=client_user, group=client_user,
                                extra_groups=[] if client_user else None)
        if result.returncode:
            raise ValueError('MariaDB rejected the import. This restore supports tables and data from compatible dumps.')
        progress('database_check')
        if sql.sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE ' + sql.condition('SCHEMA_NAME', database)) != '1':
            raise ValueError('The new database could not be verified.')
        tables = int(sql.sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_TYPE='BASE TABLE' AND "
                             + sql.condition('TABLE_SCHEMA', database)))
        sql.sql('DROP USER ' + login)
        user_created = False
        sql.registry['databases'][database] = {'owner': owner['id'], 'username': owner['username']}
        sql.save()
        registered = True
    except Exception as error:
        try:
            if user_created:
                sql.sql('DROP USER ' + login)
            if created and not registered:
                sql.sql('DROP DATABASE IF EXISTS ' + identifier)
        except Exception as cleanup_error:
            raise ValueError('Database restore stopped and cleanup requires administrator review. See the private database restore journal.') from cleanup_error
        raise ValueError('Database restore stopped. ' + (str(error) if isinstance(error, ValueError)
                         else 'MariaDB did not complete the restore.')) from error
    record({'source': name, 'database': database, 'tables': tables, 'phase': 'complete'})
    return {'database': database, 'tables': tables}


def available_migration_database_suffix(sql, owner, suffix):
    """Return the requested suffix or the first free migration suffix."""
    collision = 'Database already exists; nothing was overwritten.'
    try:
        sql.creation_preflight(owner, suffix)
    except ValueError as error:
        if str(error) != collision:
            raise
    else:
        return suffix

    base = suffix[:28].rstrip('_')
    for index in range(1, 1000):
        marker = '_mig' if index == 1 else '_mig' + str(index)
        candidate = base[:32 - len(marker)].rstrip('_') + marker
        try:
            sql.creation_preflight(owner, candidate)
        except ValueError as error:
            if str(error) == collision:
                continue
            raise
        return candidate
    raise ValueError('Could not find an available migration database suffix.')


def mailbox_destination(agent, account_id, username, address):
    import account_backups
    import sql_manager
    import mail_rules

    email = mail_rules.email(address)
    local, domain = email.split('@')
    registry = account_backups.owned_registry(agent, 'mail-manager', ('mailboxes',), account_id)
    mailbox = registry['mailboxes'].get(email)
    home = str(Path('/var/vmail/asdesk') / domain / local)
    if not mailbox or mailbox.get('username') != username or mailbox.get('home') != home or mailbox.get('enabled') is not True:
        raise ValueError('Choose an existing active mailbox managed by this hosting account.')
    raw = sql_manager.admin_sql(
        "SELECT JSON_OBJECT('home',m.home,'quota',m.quota_bytes) FROM asdesk_mail.mailboxes m "
        "JOIN asdesk_mail.mail_domains d ON d.name=m.domain WHERE m.email=" + agent.sql_text(email)
        + " AND m.enabled=1 AND d.enabled=1 AND d.hosting_account_id=" + str(account_id))
    actual = json.loads(raw) if raw else {}
    if actual.get('home') != home or type(actual.get('quota')) is not int or actual['quota'] != mailbox.get('quota_bytes'):
        raise ValueError('Mailbox ownership, quota or storage requires administrator review.')
    return domain, local, actual['quota']


class EmptyMailboxArchive(ValueError):
    pass


class ExistingMailboxRecovery(ValueError):
    pass


def recover_mail_payload(agent, payload, domain, local, token, quota):
    helper = Path(__file__).with_name('restore_mailbox.py')
    agent.trusted_chain(helper)
    agent.root_owned(helper)
    payload.seek(0)
    result = subprocess.run(['/usr/sbin/runuser', '-u', 'asdeskmail', '--', '/usr/bin/python3', str(helper),
                             domain, local, token, str(quota)],
                            stdin=payload, capture_output=True, text=True, timeout=600)
    try:
        outcome = json.loads(result.stdout)
    except ValueError as error:
        raise ValueError('Mailbox restore stopped. Inspect the private restore journal before retrying.') from error
    if result.returncode:
        if outcome.get('error') == 'This archive contains no recoverable messages.':
            raise EmptyMailboxArchive('Mailbox archive contains no recoverable messages.')
        if outcome.get('error') == 'This backup already has a recovery folder in the mailbox.':
            raise ExistingMailboxRecovery('This backup already has a recovery folder in the mailbox.')
        raise ValueError('Mailbox restore stopped. ' + outcome.get('error', 'The mail helper could not complete recovery.'))
    if outcome.get('folder') != 'ASDIG-Recovery-' + token or not isinstance(outcome.get('messages'), int):
        raise ValueError('Mailbox restore stopped. The recovery folder could not be verified.')
    return outcome


def restore_mailbox(manager, spec, changes, confirmation):
    if not isinstance(changes, dict) or set(changes) != {'backup_id', 'review_id', 'revision', 'mailbox'}:
        raise ValueError('Invalid mailbox restore request.')
    validate_restore_request(manager, spec, {key: changes[key] for key in ('backup_id', 'review_id', 'revision')}, confirmation)
    agent = manager.agent
    email = changes['mailbox']
    domain, local, quota = mailbox_destination(agent, spec.account_id, spec.username, email)
    previous = agent.STATE/'operations'/str(changes['review_id'])/'restore-review.json'
    filename = 'mail-' + email + '.tar.gz'
    component = next((item for item in json.loads(previous.read_text())['components'] if item['name'] == filename), None)
    if component is None or not component.get('sha256'):
        raise ValueError('Run a new backup review and select a verified mailbox archive.')
    review(manager, spec, {'backup_id': changes['backup_id']})
    current = json.loads((manager.directory/'restore-review.json').read_text())
    if current['source_sha256'] != changes['revision']:
        raise ValueError('The backup changed after review.')
    journal = manager.directory/'mailbox-restore.json'
    manager.write_private(journal, {'mailbox': email, 'backup': changes['backup_id'], 'phase': 'prepared'})
    with tempfile.TemporaryFile(dir=manager.directory) as payload:
        with tarfile.open(backup_archive(agent, changes['backup_id']), 'r:gz') as archive:
            member = archive.getmember('asdig-account/' + filename)
            if not member.isfile() or member.size != component['bytes']:
                raise ValueError('Mailbox archive changed after review.')
            if member.size > shutil.disk_usage(manager.directory).free:
                raise ValueError('Insufficient staging space for the mailbox archive.')
            checksum = hashlib.sha256()
            with archive.extractfile(member) as source:
                for block in iter(lambda: source.read(1024 * 1024), b''):
                    checksum.update(block)
                    payload.write(block)
            if checksum.hexdigest() != component['sha256']:
                raise ValueError('Mailbox archive checksum changed.')
        manager.progress('mail_import')
        outcome = recover_mail_payload(agent, payload, domain, local, str(changes['backup_id']), quota)
    manager.write_private(journal, {'mailbox': email, 'backup': changes['backup_id'], 'phase': 'complete', **outcome})
    return f"Recovered {outcome['messages']} messages to {email} in {outcome['folder']}."


def cancellation_message(reason):
    message = 'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated.'
    if reason == 'active_processes':
        return message+' Reason: Active account processes detected, such as an SSH session or background job. Exit the account SSH session and stop its background jobs, then retry restoration.'
    if reason == 'process_check_failed':
        return message+' Reason: Account process check could not be completed. Ask the administrator to inspect the private restore journal before retrying.'
    return message


def automatic_restore(manager, row, spec, journal, tls, changes, confirmation):
    """One confirmed operation pauses writes, restores, and resumes prior active accounts."""
    validate_restore_request(manager, spec, changes, confirmation)
    manager.shared_resources(
        spec,
        allow_managed_domains=manager.operation.get('action') == 'restore_components',
    )
    # Refuse invalid archives before taking an active website offline.
    review(manager, spec, {'backup_id': changes['backup_id']})
    lifecycle = {'account_id': spec.account_id, 'username': spec.username,
                 'previous_status': row['status'], 'reactivate': row['status'] in ('active', 'ssl_pending'),
                 'phase': 'prepared', 'original_website': website_identity(Path(spec.document_root))}
    path = manager.directory/'restore-lifecycle.json'
    manager.write_private(path, lifecycle)
    try:
        if lifecycle['reactivate']:
            manager.restore_phase = 'suspending'
            manager.progress('suspending')
            manager.suspend(row, spec, journal, tls)
        manager.restore_phase = None
        lifecycle['phase'] = 'suspended'
        manager.write_private(path, lifecycle)
        current = manager.row(spec.account_id)
        if current['status'] != 'suspended':
            raise ValueError('Account suspension could not be confirmed.')
        spec, journal, _, tls = manager.trusted_account(current, allow_missing_website=True)
        restore_files(manager, spec, changes, confirmation)
        lifecycle['phase'] = 'restored'
        manager.write_private(path, lifecycle)
        if lifecycle['reactivate']:
            manager.restore_phase = 'reactivating'
            manager.progress('reactivating')
            lifecycle['phase'] = 'reactivating'
            manager.write_private(path, lifecycle)
            current = manager.row(spec.account_id)
            spec, journal, _, tls = manager.trusted_account(current)
            manager.resume(current, spec, journal, tls)
        manager.restore_phase = None
        lifecycle['phase'] = 'complete'
        manager.write_private(path, lifecycle)
    except Exception as error:
        manager.restore_phase = None
        lifecycle['reason'] = 'active_processes' if str(error).startswith('Account processes are still active') else 'process_check_failed' if str(error).startswith('Account process check could not') else None
        manager.write_private(manager.directory/'restore-lifecycle-error.json', {'error': str(error)})
        # Suspension/resume may have been interrupted between config and DB writes.
        # Normalize only known managed artifacts; refuse customized files.
        try:
            ensure_paused(manager, spec.account_id, lifecycle)
        except Exception as pause_error:
            manager.write_private(manager.directory/'restore-pause-error.json', {'error': str(pause_error)})
            raise ValueError('Restore stopped. Automatic suspension needs administrator review; inspect the private restore journal.') from None
        if can_resume_unchanged(manager, spec, lifecycle):
            try:
                lifecycle['phase'] = 'cancelling'
                manager.write_private(path, lifecycle)
                current = manager.row(spec.account_id)
                spec, journal, _, tls = manager.trusted_account(current)
                if current['status'] != 'suspended' or journal.get('suspension', {}).get('previous_stage') != lifecycle['previous_status']:
                    raise ValueError('Prior account state changed during cancellation.')
                manager.restore_phase = 'reactivating'
                manager.progress('reactivating')
                manager.resume(current, spec, journal, tls)
                manager.restore_phase = None
                lifecycle['phase'] = 'cancelled_active'
                manager.write_private(path, lifecycle)
            except Exception as activation_error:
                manager.restore_phase = None
                manager.write_private(manager.directory/'restore-cancellation-error.json', {'error': str(activation_error)})
                ensure_paused(manager, spec.account_id, lifecycle)
            else:
                raise ValueError(cancellation_message(lifecycle.get('reason'))) from None
        raise ValueError('Restore stopped. The account is suspended. Inspect the private restore journal before retrying or reactivating.') from None
    return ('Website files restored and previous files preserved. '+
            ('Account automatically reactivated and PHP identity verified.' if lifecycle['reactivate'] else 'Account was already suspended and remains suspended.')+
            ' Databases, email, DNS and account settings were not restored.')


def website_identity(path):
    import stat
    try:
        info = path.lstat()
    except FileNotFoundError:
        return None
    if not stat.S_ISDIR(info.st_mode):
        return None
    return {'device': info.st_dev, 'inode': info.st_ino}


def can_resume_unchanged(manager, spec, lifecycle):
    """Only a positively identified original directory before cutover can resume."""
    intent = manager.directory/'restore-cutover-intent.json'
    try:
        return (lifecycle.get('reactivate') is True and lifecycle.get('phase') == 'suspended'
                and lifecycle.get('original_website') is not None
                and not intent.exists() and not intent.is_symlink()
                and website_identity(Path(spec.document_root)) == lifecycle['original_website'])
    except OSError:
        return False


def ensure_paused(manager, account_id, lifecycle):
    """Fail closed across a crash during activation, using only exact managed artifacts."""
    import dataclasses
    import os
    import pwd
    import stat
    agent = manager.agent
    row = manager.row(account_id)
    spec = agent.validate_spec(row, manager.configuration)
    if lifecycle['account_id'] != account_id or lifecycle['username'] != spec.username or row['status'] not in ('active', 'ssl_pending', 'suspended'):
        raise ValueError('Restore lifecycle account identity changed.')
    path = agent.STATE/(str(account_id)+'.json')
    agent.trusted_chain(path)
    agent.root_owned(path, True)
    journal = json.loads(path.read_text())
    if not agent.spec_matches(journal['spec'], spec):
        raise ValueError('Restore account specification changed.')
    user = pwd.getpwnam(spec.username)
    home = spec.home.lstat()
    pinned = {'uid': user.pw_uid, 'gid': user.pw_gid, 'home_device': home.st_dev, 'home_inode': home.st_ino}
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != str(spec.home) or home.st_uid != user.pw_uid or journal.get('linux_identity') != pinned:
        raise ValueError('Restore Linux identity changed.')
    for component in (spec.home, *spec.home.parents):
        if stat.S_ISLNK(component.lstat().st_mode):
            raise ValueError('Symlinked restore home refused.')
    tls = bool(journal.get('suspension', {}).get('tls')) if journal['stage'] == 'suspended' else journal['stage'] == 'active' and spec.ssl_requested
    disabled = Path(str(spec.pool_file)+'.suspended')
    agent.trusted_chain(spec.site_file)
    agent.root_owned(spec.site_file)
    if spec.site_file.read_text() not in (manager.suspended_site(spec, tls), agent.render_nginx(spec, tls)):
        raise ValueError('Website configuration changed during restore.')
    active_exists = spec.pool_file.exists() or spec.pool_file.is_symlink()
    disabled_exists = disabled.exists() or disabled.is_symlink()
    if active_exists == disabled_exists:
        raise ValueError('Restore PHP pool identity is ambiguous.')
    pool = spec.pool_file if active_exists else disabled
    agent.trusted_chain(pool)
    agent.root_owned(pool)
    if pool.read_text() != agent.render_pool(spec):
        raise ValueError('Restore PHP pool was customized.')
    manager.shared_resources(spec)
    manager.replace(spec.site_file, manager.suspended_site(spec, tls))
    if active_exists:
        os.replace(str(spec.pool_file), str(disabled))
    manager.reload([spec.php])
    manager.verify_suspended(spec, tls)
    agent.ssh_policy().apply(spec.username, False)
    if journal['stage'] != 'suspended':
        journal['suspension'] = {'tls': tls, 'previous_stage': journal['stage']}
    journal['stage'] = 'suspended'
    agent.save_state(account_id, journal)
    agent.update(account_id, 'suspended', row['ssl_status'])


def capture_recovery(manager, spec, document):
    """Preserve the current website as its account; never bypass unreadable files."""
    import os
    import subprocess
    target = manager.directory/'before-website.tar.gz'
    failure = None
    with target.open('xb') as out:
        os.chmod(target, 0o600)
        try:
            result = subprocess.run(['/usr/sbin/runuser', '-u', spec.username, '--', '/usr/bin/tar', '--one-file-system', '-czf', '-', '-C', str(document), '.'],
                                    stdout=out, stderr=subprocess.PIPE, timeout=1800,
                                    env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'})
            if result.returncode:
                failure = {'returncode': result.returncode, 'stderr': result.stderr.decode('utf-8', errors='replace')[-8192:]}
        except subprocess.TimeoutExpired as error:
            raw = error.stderr or b''
            failure = {'returncode': None, 'timeout_seconds': 1800, 'stderr': raw.decode('utf-8', errors='replace')[-8192:] if isinstance(raw, bytes) else raw[-8192:]}
        out.flush()
        os.fsync(out.fileno())
    if failure is None and not target.stat().st_size:
        failure = {'returncode': 0, 'stderr': 'The recovery capture returned an empty archive.'}
    if failure is not None:
        manager.write_private(manager.directory/'restore-recovery-error.json', failure)
        raise ValueError('Recovery backup failed. Inspect restore-recovery-error.json. The current website was not replaced.')
    return target


def restore_files(manager, spec, changes, confirmation, *, missing_primary=False, website_domain=None):
    import os
    import secrets
    import subprocess
    import shutil
    import pwd
    validate_restore_request(manager, spec, changes, confirmation)
    roots = website_roots(manager.agent, spec) if website_domain else {}
    document = Path(roots[website_domain] if website_domain else spec.document_root)
    try:
        relative = str(document.relative_to(spec.home))
    except ValueError:
        raise ValueError('This backup covers only website directories inside the account home.') from None
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        mount = Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match.group(1), 8)), line.split()[4]))
        if mount == document or document in mount.parents:
            raise ValueError('Mounted website directories require manual recovery.')
    agent = manager.agent
    if not missing_primary:
        deadline = time.monotonic()+10
        while True:
            processes = subprocess.run(['/usr/bin/pgrep', '-u', str(pwd.getpwnam(spec.username).pw_uid)], capture_output=True, text=True, timeout=10)
            if processes.returncode != 0 or time.monotonic() >= deadline:
                break
            time.sleep(.5)
        if processes.returncode == 0:
            raise ValueError('Account processes are still active. Exit account SSH sessions and stop background jobs before restoring.')
        if processes.returncode != 1:
            raise ValueError('Account process check could not be completed. Inspect the private restore journal before retrying.')
    for table in ('sql_operations', 'mail_operations'):
        if agent.sql('SELECT COUNT(*) FROM '+table+' WHERE hosting_account_id='+str(spec.account_id)+" AND status IN ('queued','running')") != '0':
            raise ValueError('Wait for pending account resource operations before restoring website files.')
    if missing_primary:
        check_missing_website(spec, document, roots or website_roots(agent, spec))
    elif additional_sites(agent, spec):
        raise ValueError('Additional domains need domain-aware recovery.')
    # Recheck every checksum and path immediately before restoring.
    review(manager, spec, {'backup_id': changes['backup_id']})
    latest = json.loads((manager.directory/'restore-review.json').read_text())
    if website_domain and latest['restorable_websites'].get(website_domain) != str(document):
        raise ValueError('The selected website is no longer eligible for recovery.')
    home_component = next(item for item in latest['components'] if item['name'] == 'home.tar.gz')
    if shutil.disk_usage(document.parent).free < home_component['expanded_bytes']+64*1024**2:
        raise ValueError('Insufficient website filesystem space for a separate restored directory.')
    helper = Path(__file__).with_name('restore_files.py')
    agent.trusted_chain(helper)
    source_archive = backup_archive(agent, changes['backup_id'])
    with tarfile.open(source_archive, 'r:gz') as outer:
        metadata_member = outer.getmember('asdig-account/account.json')
        if not metadata_member.isfile() or metadata_member.size > 1024*1024:
            raise ValueError('Source account metadata requires review.')
        metadata = json.load(outer.extractfile(metadata_member))
        if metadata.get('account', {}).get('document_root') != spec.document_root:
            raise ValueError('The website path changed since backup. Path-mapped restoration requires manual review.')
    compressed = manager.directory/('source-home.tar.gz' if not website_domain else 'source-home-'+hashlib.sha256(website_domain.encode()).hexdigest()+'.tar.gz')
    with tarfile.open(source_archive, 'r:gz') as outer, outer.extractfile('asdig-account/home.tar.gz') as source, compressed.open('xb') as out:
        os.chmod(compressed, 0o600)
        for block in iter(lambda: source.read(1024*1024), b''):
            out.write(block)
        out.flush()
        os.fsync(out.fileno())
    if digest(compressed) != home_component['sha256']:
        raise ValueError('Website archive checksum changed during staging.')

    def run(action, payload, source=None):
        result = subprocess.run(['/usr/sbin/runuser', '-u', spec.username, '--', '/usr/bin/python3', '-I', str(helper), action,
                                 str(spec.home), relative, json.dumps(payload)], stdin=source, stdout=subprocess.PIPE,
                                stderr=subprocess.PIPE, text=True, timeout=1800, env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'})
        if result.returncode:
            manager.write_private(manager.directory/('restore-'+action+'-error.json'), {'stderr': result.stderr[-4096:]})
            raise ValueError('Website restore '+action+' failed. Inspect its private recovery journal.')
        return json.loads(result.stdout)
    if missing_primary:
        with compressed.open('rb') as source:
            prepared = run('prepare', {'token': secrets.token_hex(16), 'before': None}, source)
        if (not isinstance(prepared, dict) or prepared.get('before') is not None
                or not re.fullmatch(r'\.asdig-restore-[a-f0-9]{32}', prepared.get('stage', ''))
                or not isinstance(prepared.get('prepared'), dict)):
            raise ValueError('Website restore staging could not be verified.')
        if website_domain:
            current_roots = website_roots(agent, spec)
            if current_roots.get(website_domain) != str(document):
                raise ValueError('The selected website path changed during restore.')
            check_missing_website(spec, document, current_roots)
        else:
            check_missing_primary(agent, spec)
        receipt = 'restore-website-'+hashlib.sha256(website_domain.encode()).hexdigest() if website_domain else 'restore-missing-primary'
        manager.write_private(manager.directory/(receipt+'-plan.json'), prepared)
        run('exchange', prepared)
        manager.write_private(manager.directory/(receipt+'-result.json'), {'applied': True, **prepared})
        compressed.unlink()
        return 'Missing website files restored.'

    try:
        info = document.lstat()
    except FileNotFoundError:
        # Restore is confirmed and the account is suspended. Recreate only the
        # missing leaf without root extraction or overwriting a raced-in path.
        initialized = run('initialize', {})
        manager.write_private(manager.directory/'restore-missing-website.json', initialized)
        info = document.lstat()
        if initialized.get('before') != {'device': info.st_dev, 'inode': info.st_ino}:
            raise ValueError('Recreated website directory identity changed.')
    before = {'device': info.st_dev, 'inode': info.st_ino}
    usage = subprocess.run(['/usr/sbin/runuser', '-u', spec.username, '--', '/usr/bin/du', '-sb', '--', str(document)], capture_output=True, text=True, timeout=60)
    usage_parts = usage.stdout.split()
    if usage.returncode or not usage_parts or not usage_parts[0].isdigit():
        raise ValueError('Current website recovery size could not be checked.')
    reserve = int(usage_parts[0])+home_component['bytes']+64*1024**2
    if shutil.disk_usage(manager.directory).free < reserve:
        raise ValueError('Insufficient recovery journal space; website was not replaced.')
    manager.progress('website')
    with compressed.open('rb') as source:
        prepared = run('prepare', {'token': secrets.token_hex(16), 'before': before}, source)
    if not isinstance(prepared, dict) or not re.fullmatch(r'\.asdig-restore-[a-f0-9]{32}', prepared.get('stage', '')) or prepared.get('before') != before:
        raise ValueError('Website restore staging could not be verified.')
    manager.progress('backup')
    recovery = capture_recovery(manager, spec, document)
    plan = dict(prepared, document_root=spec.document_root, username=spec.username, account_id=spec.account_id,
                source_backup_id=changes['backup_id'], recovery_sha256=digest(recovery))
    manager.write_private(manager.directory/'restore-plan.json', plan)
    manager.write_private(manager.directory/'restore-cutover-intent.json', {'account_id': spec.account_id, 'before': before, 'prepared': prepared['prepared']})
    try:
        run('exchange', prepared)
    except Exception:
        if reconcile(plan) != 'applied':
            raise
    manager.write_private(manager.directory/'restore-applied.json', {'applied': True, 'plan': plan})
    return 'Website files restored and previous files preserved. The account remains suspended. Databases, email, DNS and account settings were not restored. Verify the website before reactivating the account.'


def restore_selected_website_files(manager, spec, changes, confirmation, domain, paths=None):
    """Add missing website files from a reviewed archive without replacing live files."""
    import subprocess
    validate_restore_request(manager, spec, changes, confirmation)
    if not isinstance(domain, str) or (paths is not None and (not isinstance(paths, list) or not 1 <= len(paths) <= 1000)):
        raise ValueError('Choose missing website files from the verified backup.')
    review(manager, spec, {'backup_id': changes['backup_id']})
    report = json.loads((manager.directory / 'restore-review.json').read_text())
    if report['source_sha256'] != changes['revision']:
        raise ValueError('Backup changed after restore review.')
    reviewed_paths = report.get('file_restore_websites', {}).get(domain)
    previous_report = validate_restore_request(manager, spec, changes, confirmation)
    if paths is None and not reviewed_paths:
        root = website_roots(manager.agent, spec).get(domain)
        if (root and previous_report.get('file_restore_roots', {}).get(domain) == root
                and report.get('backed_up_websites', []).count(domain) == 1):
            return f'No missing website files remain for {domain}. Existing files were preserved.'
    if (not isinstance(reviewed_paths, list) or not reviewed_paths
            or previous_report.get('file_restore_websites', {}).get(domain) != reviewed_paths
            or (paths is not None and (len(set(paths)) != len(paths) or any(path not in reviewed_paths for path in paths)))):
        raise ValueError('Selected files changed or are no longer missing. Review the backup again.')
    root = website_roots(manager.agent, spec).get(domain)
    if (root is None or report.get('backed_up_websites', []).count(domain) != 1
            or report.get('file_restore_roots', {}).get(domain) != root
            or previous_report.get('file_restore_roots', {}).get(domain) != root):
        raise ValueError('Selected website is no longer registered in this account.')
    document = Path(root)
    if not document.is_relative_to(spec.home) or document.is_symlink() or not document.is_dir():
        raise ValueError('Selected website directory is unavailable or unsafe.')
    if manager.agent.sql('SELECT COUNT(*) FROM sql_operations WHERE hosting_account_id='+str(spec.account_id)+" AND status IN ('queued','running')") != '0':
        raise ValueError('Wait for pending database operations before restoring website files.')
    manager.agent.trusted_chain(Path(__file__).with_name('restore_files.py'))
    archive_path = backup_archive(manager.agent, changes['backup_id'])
    compressed = manager.directory / ('source-home-missing-'+hashlib.sha256(domain.encode()).hexdigest()+'.tar.gz')
    with tarfile.open(archive_path, 'r:gz') as outer, outer.extractfile('asdig-account/home.tar.gz') as source, compressed.open('xb') as out:
        os.chmod(compressed, 0o600)
        for block in iter(lambda: source.read(1024*1024), b''):
            out.write(block)
        out.flush()
        os.fsync(out.fileno())
    component = next(item for item in report['components'] if item['name'] == 'home.tar.gz')
    if digest(compressed) != component['sha256']:
        raise ValueError('Website archive checksum changed during staging.')
    relative = str(document.relative_to(spec.home))
    helper = Path(__file__).with_name('restore_files.py')
    with compressed.open('rb') as source:
        result = subprocess.run([
            '/usr/sbin/runuser', '-u', spec.username, '--', '/usr/bin/python3', '-I', str(helper),
            'restore-all-missing' if paths is None else 'restore-selected', str(spec.home), relative,
            json.dumps({} if paths is None else {'paths': paths}),
        ], stdin=source, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=1800,
           env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'})
    if result.returncode:
        manager.write_private(manager.directory/'restore-missing-files-error.json', {'stderr': result.stderr[-4096:]})
        raise ValueError('Missing website files could not be restored. Review the operation result before retrying.')
    restored = json.loads(result.stdout)
    return f"Restored {restored['files']} missing website files ({restored['bytes']} bytes) to {domain}. Existing files were preserved."


def reconcile(plan):
    """Inspect atomic exchange outcome without changing any account files."""
    import stat
    target = Path(plan['document_root'])
    stage = target.parent/plan['stage']
    def identity(path):
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode):
            return None
        return {'device': info.st_dev, 'inode': info.st_ino}
    try:
        current, previous = identity(target), identity(stage)
    except OSError:
        return 'unknown'
    if current == plan['prepared'] and previous == plan['before']:
        return 'applied'
    if current == plan['before'] and previous == plan['prepared']:
        return 'not_applied'
    return 'unknown'


def recover(manager, identifier):
    import pwd
    import subprocess
    operation = manager.get(identifier)
    if operation['action'] not in ('restore_files', 'restore_components') or operation['status'] != 'running':
        return
    directory = manager.agent.STATE/'operations'/str(identifier)
    lifecycle_path = directory/'restore-lifecycle.json'
    lifecycle = None
    if operation['action'] == 'restore_components' and not lifecycle_path.exists():
        manager.agent.sql("UPDATE account_operations SET status='failed',stage='complete',message="
                          + manager.agent.sql_text('Component restore was interrupted before website recovery. Inspect component receipts and destination resources before retrying.')
                          + ",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=" + str(identifier) + " AND status='running'")
        return
    if lifecycle_path.exists():
        manager.agent.trusted_chain(lifecycle_path)
        manager.agent.root_owned(lifecycle_path, True)
        lifecycle = json.loads(lifecycle_path.read_text())
        if lifecycle.get('account_id') != operation['hosting_account_id'] or lifecycle.get('username') != operation['account_username']:
            raise ValueError('Interrupted restore lifecycle identity changed.')
        if lifecycle.get('phase') not in ('complete', 'cancelled_active'):
            ensure_paused(manager, operation['hosting_account_id'], lifecycle)
    # Do not finalize while an orphaned unprivileged restore helper could still run.
    processes = subprocess.run(['/usr/bin/pgrep', '-u', str(pwd.getpwnam(operation['account_username']).pw_uid)], capture_output=True, timeout=10)
    if processes.returncode != 1 and not (lifecycle and lifecycle.get('phase') in ('complete', 'cancelled_active')):
        return
    directory = manager.agent.STATE/'operations'/str(identifier)
    path = directory/'restore-plan.json'
    status = 'failed'
    message = 'Website restore was interrupted before a verified cutover. Account remains suspended; inspect its private recovery journal.'
    if path.exists():
        manager.agent.trusted_chain(path)
        manager.agent.root_owned(path, True)
        plan = json.loads(path.read_text())
        if plan.get('account_id') != operation['hosting_account_id'] or plan.get('username') != operation['account_username']:
            raise ValueError('Interrupted restore identity requires administrator review.')
        if reconcile(plan) == 'applied':
            status = 'succeeded' if lifecycle is None or lifecycle.get('phase') == 'complete' else 'failed'
            message = 'Interrupted website restore finalized: restored files and previous files are both present. Account remains suspended. Databases and email were not restored.'
    if lifecycle is not None:
        if lifecycle.get('phase') == 'cancelled_active':
            row = manager.row(operation['hosting_account_id'])
            spec, _, _, tls = manager.trusted_account(row)
            if row['status'] != lifecycle['previous_status']:
                raise ValueError('Cancelled restore account state changed.')
            try:
                manager.verify(spec, tls)
                message = cancellation_message(lifecycle.get('reason'))
            except Exception:
                ensure_paused(manager, operation['hosting_account_id'], lifecycle)
                message = 'Restore cancellation activation could not be verified. Account is suspended; inspect the private restore journal.'
            status = 'failed'
        elif lifecycle.get('phase') == 'complete' and status == 'succeeded':
            row = manager.row(operation['hosting_account_id'])
            spec, _, _, tls = manager.trusted_account(row)
            expected = lifecycle['previous_status'] if lifecycle['reactivate'] else 'suspended'
            if row['status'] != expected:
                raise ValueError('Completed restore account status changed.')
            try:
                if lifecycle['reactivate']:
                    manager.verify(spec, tls)
                message = 'Website restore completed and prior account state verified after interruption.'
            except Exception:
                ensure_paused(manager, operation['hosting_account_id'], lifecycle)
                status = 'failed'
                message = 'Restore activation verification failed after interruption. Account is suspended; inspect the private restore journal.'
        else:
            message = 'Restore was interrupted. Account is suspended; restored files may already be present. Inspect the private restore journal before reactivating.'
    if operation['action'] == 'restore_components':
        status = 'failed'
        message = 'Component restore was interrupted. Review completed component receipts and the private recovery journal before retrying.'
    manager.agent.sql("UPDATE account_operations SET status="+manager.agent.sql_text(status)+",stage='complete',message="+manager.agent.sql_text(message)+",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(identifier)+" AND status='running'")


def plan_missing_mailboxes(agent, row, spec, backup_id, addresses, settings_component):
    import crypt
    import mail_manager
    import mail_rules
    import mail_scope

    mail = mail_manager.Manager(agent, mail_rules)
    if row['status'] not in ('active', 'ssl_pending') or not mail.foundation(True):
        raise ValueError('Mailbox recreation requires an active account and verified mail services.')
    with tarfile.open(backup_archive(agent, backup_id), 'r:gz') as archive:
        member = archive.getmember('asdig-account/mail.json')
        if (not settings_component or not member.isfile()
                or member.size != settings_component['bytes'] or member.size > 16 * 1024**2):
            raise ValueError('Archived mailbox settings require administrator review.')
        with archive.extractfile(member) as stream:
            settings = stream.read()
        if hashlib.sha256(settings).hexdigest() != settings_component['sha256']:
            raise ValueError('Archived mailbox settings checksum changed.')
        archived_mail = json.loads(settings)
    quotas = {item['email']: item['quota_bytes'] for item in archived_mail['resources']['mailboxes']}
    owner = {'id': spec.account_id, 'username': spec.username, 'primary_domain': spec.domain}
    snapshot = row.get('package_snapshot') or {}
    if isinstance(snapshot, str):
        snapshot = json.loads(snapshot)
    limit = snapshot.get('mailboxes_limit', 0)
    if type(limit) is not int or limit < 0:
        raise ValueError('Package mailbox limit requires review.')
    inventory = dict(mail.registry['mailboxes'])
    count = int(mail.sql('SELECT COUNT(*) FROM asdesk_mail.mailboxes m JOIN asdesk_mail.mail_domains d '
                         'ON d.name=m.domain WHERE d.hosting_account_id='+str(spec.account_id)))
    plans = []
    for address in addresses:
        name = mail_rules.email(address)
        local, domain = name.split('@')
        if name in inventory or mail.actual('mailbox', name):
            mailbox_destination(agent, spec.account_id, spec.username, name)
            continue
        mail.owned_domain(domain, owner)
        parent, _ = mail.trusted('domain', domain, owner)
        home = mail.mailbox_home(domain, local)
        if (parent['routing'] != 'local' or not parent['actual_enabled']
                or name in mail.registry['aliases'] or mail.actual('alias', name)
                or home.exists() or home.is_symlink()):
            raise ValueError('Cannot recreate mailbox safely: ' + name)
        quota = quotas.get(name)
        if type(quota) is not int or quota % 1048576:
            raise ValueError('Archived mailbox quota requires administrator review: ' + name)
        mail_scope.validate_client_quota({'mailboxes': inventory}, snapshot, spec.account_id, name, quota // 1048576)
        if limit and count + len(plans) >= limit:
            raise ValueError('The hosting package mailbox limit has been reached.')
        inventory[name] = {'owner': spec.account_id, 'quota_bytes': quota}
        salt = crypt.mksalt(crypt.METHOD_SHA512, rounds=100000)
        hashed = mail_rules.password_hash(crypt.crypt(secrets.token_urlsafe(48), salt))
        plans.append((owner, name, domain, local, hashed, quota))
    return mail, plans


def restore_components(manager, row, spec, journal, tls, changes, confirmation):
    """Restore explicitly selected verified components with a persistent checkpoint receipt."""
    keys = {'backup_id', 'review_id', 'revision', 'databases', 'mailboxes', 'website'}
    optional = {'restore_access', 'restore_mail_resources', 'replace_credentials', 'recreate_missing_mailboxes', 'website_domains', 'restore_website_domains', 'restore_custom_dns', 'website_file_domain', 'website_files', 'restore_missing_files', 'restore_domain', 'mail_domain_scope', 'restore_dns_domain', 'auto_suffix_databases'}
    if not isinstance(changes, dict) or not keys <= changes.keys() or set(changes) - keys - optional:
        raise ValueError('Invalid component restore plan.')
    base = {key: changes[key] for key in ('backup_id', 'review_id', 'revision')}
    previous_report = validate_restore_request(manager, spec, base, confirmation)
    databases, mailboxes, website = (changes[key] for key in ('databases', 'mailboxes', 'website'))
    automatic_databases = changes.get('auto_suffix_databases', [])
    restore_access = changes.get('restore_access', False)
    restore_mail_resources = changes.get('restore_mail_resources', False)
    replace_credentials = changes.get('replace_credentials', False)
    recreate_missing = changes.get('recreate_missing_mailboxes', False)
    restore_website_domains = changes.get('restore_website_domains', False)
    restore_dns = changes.get('restore_custom_dns', False)
    restore_missing_files = changes.get('restore_missing_files', False)
    domain_scope = changes.get('restore_domain')
    mail_domain_scope = changes.get('mail_domain_scope')
    dns_domain_scope = changes.get('restore_dns_domain')
    if any(type(value) is not bool for value in (restore_access, restore_mail_resources, replace_credentials, recreate_missing, restore_website_domains, restore_dns, restore_missing_files)):
        raise ValueError('Invalid resource recovery options.')
    if (not isinstance(databases, dict) or len(databases) > 100 or not isinstance(mailboxes, list)
            or len(mailboxes) > 100 or type(website) is not bool
            or not isinstance(automatic_databases, list) or len(automatic_databases) > 100
            or any(not isinstance(name, str) for name in automatic_databases)
            or len(set(automatic_databases)) != len(automatic_databases)
            or set(automatic_databases) - set(databases)
            or not (databases or mailboxes or website or restore_access or restore_mail_resources or restore_website_domains or restore_dns)
            or any(not isinstance(value, str) for value in mailboxes)
            or len(set(mailboxes)) != len(mailboxes)):
        raise ValueError('Choose supported restore components.')
    website_domains = changes.get('website_domains', [])
    if ('website_domains' in changes and
            (not website or not isinstance(website_domains, list) or not 1 <= len(website_domains) <= 100
             or any(not isinstance(domain, str) for domain in website_domains)
             or len(set(website_domains)) != len(website_domains))):
        raise ValueError('Choose verified websites from the backup review.')
    website_files = changes.get('website_files', [])
    website_file_domain = changes.get('website_file_domain')
    available_domains = {spec.domain, *(previous_report.get('archived_websites', {}).keys())}
    if domain_scope is not None and (not isinstance(domain_scope, str) or domain_scope not in available_domains):
        raise ValueError('Choose a domain from the verified backup.')
    if domain_scope is not None and (any(domain != domain_scope for domain in website_domains)
                                     or (website_file_domain is not None and website_file_domain != domain_scope)
                                     or any(not address.lower().endswith('@' + domain_scope.lower()) for address in mailboxes)):
        raise ValueError('Selected components must belong to the domain being copied.')
    if restore_mail_resources and domain_scope is not None and mail_domain_scope != domain_scope:
        raise ValueError('Choose mail resources belonging to the domain being copied.')
    if restore_dns and domain_scope is not None and dns_domain_scope != domain_scope:
        raise ValueError('Choose DNS records belonging to the domain being copied.')
    if restore_missing_files:
        if not website or not isinstance(website_files, list):
            raise ValueError('Choose missing website files from the verified backup.')
        if website_file_domain is not None and (
                not isinstance(website_file_domain, str) or len(website_files) > 1000
                or any(not isinstance(path, str) for path in website_files) or len(set(website_files)) != len(website_files)):
            raise ValueError('Choose missing website files from the verified backup.')
        if website_file_domain is None and website_files:
            raise ValueError('Choose missing website files from the verified backup.')
    elif website_files or website_file_domain is not None:
        raise ValueError('Choose missing website files from the verified backup.')
    missing_primary = website and not website_domains and not restore_missing_files and additional_sites(manager.agent, spec)
    if missing_primary and previous_report.get('missing_primary_restore') is not True:
        raise ValueError('The primary website directory already exists. For accounts with additional websites, use missing-file recovery to preserve existing site files.')
    if missing_primary:
        check_missing_primary(manager.agent, spec)
    elif website and not website_domains and not restore_missing_files:
        manager.shared_resources(spec, allow_managed_domains=True)
    review(manager, spec, {'backup_id': base['backup_id']})
    report = json.loads((manager.directory / 'restore-review.json').read_text())
    if report['source_sha256'] != base['revision']:
        raise ValueError('Backup changed after restore review.')
    if restore_missing_files:
        if website_file_domain is None:
            if (report.get('file_restore_websites') != previous_report.get('file_restore_websites')
                    or report.get('file_restore_roots') != previous_report.get('file_restore_roots')
                    or report.get('restorable_websites') != previous_report.get('restorable_websites')
                    or not (report.get('file_restore_websites') or report.get('restorable_websites'))):
                raise ValueError('Recoverable website files or folders changed. Review the backup again.')
        else:
            reviewed_paths = report.get('file_restore_websites', {}).get(website_file_domain)
            if (not isinstance(reviewed_paths, list)
                    or previous_report.get('file_restore_websites', {}).get(website_file_domain) != reviewed_paths
                    or previous_report.get('file_restore_roots', {}).get(website_file_domain) != report.get('file_restore_roots', {}).get(website_file_domain)
                    or any(path not in reviewed_paths for path in website_files)):
                raise ValueError('Selected website files changed or are no longer missing. Review the backup again.')
    if restore_dns:
        actor = manager.operation['requested_by']
        if type(actor) is not int or manager.agent.sql(
                'SELECT COUNT(*) FROM users WHERE is_admin=1 AND is_active=1 AND id='+str(actor)) != '1':
            raise ValueError('Only an active administrator can restore custom DNS records.')
        count = report.get('custom_dns_record_count')
        if not count or count != previous_report.get('custom_dns_record_count'):
            raise ValueError('Custom DNS coverage changed. Review the backup again.')
        records = json.loads((manager.directory/'restore-custom-dns.json').read_text())
        if dns_domain_scope is not None:
            records = custom_dns_for_domain(records, dns_domain_scope, available_domains)
            if not records:
                raise ValueError('The reviewed backup has no custom TXT records for this domain.')
    domain_plans = []
    if restore_website_domains:
        inventory = report['archived_websites']
        if inventory != previous_report.get('archived_websites'):
            raise ValueError('Website inventory changed. Review the backup again.')
        if domain_scope is not None:
            inventory = {domain: inventory[domain] for domain in website_domains if domain in inventory}
            if not inventory:
                raise ValueError('The selected domain is not available for website recreation.')
        domain_worker, domain_plans = preflight_website_recreation(manager, spec, inventory)
    website_paths = {}
    for domain in website_domains:
        if restore_website_domains:
            continue
        root = report['restorable_websites'].get(domain)
        if not root or previous_report.get('restorable_websites', {}).get(domain) != root:
            raise ValueError('A selected website changed or is no longer eligible. Review the backup again.')
        website_paths.setdefault(root, domain)
    if restore_missing_files and website_file_domain is None:
        for domain, root in report.get('restorable_websites', {}).items():
            if previous_report.get('restorable_websites', {}).get(domain) != root:
                raise ValueError('A website folder changed. Review the backup again.')
            website_paths.setdefault(root, domain)
        file_restore_domains = list(report.get('file_restore_websites', {}))
        if (report.get('file_restore_roots', {}) != previous_report.get('file_restore_roots', {})
                or any(not report.get('file_restore_roots', {}).get(domain) for domain in file_restore_domains)):
            raise ValueError('A website file path changed. Review the backup again.')
    elif restore_missing_files:
        file_root = report.get('file_restore_roots', {}).get(website_file_domain)
        if (not file_root or previous_report.get('file_restore_roots', {}).get(website_file_domain) != file_root
                or file_root in website_paths):
            raise ValueError('Choose a missing-file restore for a site not selected for whole-folder recovery.')
    components = {item['name']: item for item in report['components']}
    import sql_manager
    import sql_rules
    sql = sql_manager.Manager(manager.agent, sql_rules)
    owner = {'id': spec.account_id, 'username': spec.username, 'package_snapshot': row.get('package_snapshot')}
    destinations = set()
    required = 0
    for name, suffix in list(databases.items()):
        if (not isinstance(name, str) or not re.fullmatch(re.escape(spec.username) + r'_[a-z0-9_]{1,48}', name)
                or name + '.sql' not in components):
            raise ValueError('Choose a verified database component.')
        if name in automatic_databases:
            suffix = available_migration_database_suffix(sql, owner, suffix)
            databases[name] = suffix
        destination = sql.creation_preflight(owner, suffix)
        if destination in destinations:
            raise ValueError('Choose a unique destination suffix for each database.')
        destinations.add(destination)
        required += components[name + '.sql']['bytes'] * 2
    resources = None
    if restore_access or restore_mail_resources:
        manager.agent.trusted_chain(Path(__file__).with_name('native_restore_resources.py'))
        import native_restore_resources
        resources = native_restore_resources.ResourceRestore(
            manager, row, spec, backup_archive(manager.agent, base['backup_id']), databases,
            restore_access, restore_mail_resources, replace_credentials, mail_domain_scope)
    for address in mailboxes:
        if not restore_mail_resources and not recreate_missing:
            mailbox_destination(manager.agent, spec.account_id, spec.username, address)
        name = 'mail-' + address + '.tar.gz'
        if name not in components:
            raise ValueError('Choose a verified mailbox component.')
        required += components[name]['bytes']
    snapshot = owner.get('package_snapshot') or {}
    snapshot = json.loads(snapshot) if isinstance(snapshot, str) else snapshot
    limit = snapshot.get('databases_limit', 0)
    if limit and databases:
        current = int(sql.sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE '
                             + sql.condition('LEFT(SCHEMA_NAME,' + str(len(spec.username) + 1) + ')', spec.username + '_')))
        if current + len(databases) > limit:
            raise ValueError('The selected databases exceed the account package limit.')
    if required > shutil.disk_usage(manager.directory).free:
        raise ValueError('Insufficient space for the selected restore components.')
    if recreate_missing:
        if restore_mail_resources or not mailboxes:
            raise ValueError('Choose verified mailboxes for full mailbox restore.')
        mail, missing = plan_missing_mailboxes(manager.agent, row, spec, base['backup_id'], mailboxes, components.get('mail.json'))
    checkpoint = {'source_backup_id': base['backup_id'], 'review_id': base['review_id'], 'steps': {}}
    receipt = manager.directory / 'restore-components.json'

    def persist_checkpoint():
        manager.write_private(receipt, checkpoint)
        manager.agent.sql("UPDATE account_operations SET payload=JSON_SET(payload,'$.component_restore',JSON_EXTRACT("
                          + manager.agent.sql_text(json.dumps(checkpoint)) + ",'$')) WHERE id=" + str(manager.operation['id']))

    def checkpoint_step(key, action):
        checkpoint['steps'][key] = {'status': 'running'}
        persist_checkpoint()
        try:
            result = action()
        except (EmptyMailboxArchive, ExistingMailboxRecovery) as error:
            checkpoint['steps'][key] = {'status': 'skipped', 'message': str(error)}
        except Exception:
            checkpoint['steps'][key] = {'status': 'failed'}
            persist_checkpoint()
            raise
        else:
            checkpoint['steps'][key] = {'status': 'complete', 'message': result}
        persist_checkpoint()

    persist_checkpoint()
    if domain_plans:
        manager.progress('website')
        for site in domain_plans:
            checkpoint_step('website_domain:'+site['name'], lambda site=site:
                            recreate_website(manager, spec, base, confirmation, domain_worker, site))
    if resources:
        manager.progress('resource_preflight')
        checkpoint_step('resource_preflight', lambda: (
            resources.preflight(mailboxes if restore_mail_resources else [])
            or 'Selected access and mail resources passed preflight.'
        ))
    for name, suffix in databases.items():
        checkpoint_step('database:' + name, lambda name=name, suffix=suffix:
                        restore_database(manager, row, spec, {**base, 'source_database': name, 'suffix': suffix}, confirmation))
    if restore_access:
        manager.progress('sql_access')
        checkpoint_step('sql_access', resources.restore_sql)
    if restore_mail_resources:
        manager.progress('mail_resources')
        checkpoint_step('mail_resources', resources.restore_mail)
    if recreate_missing and missing:
        manager.progress('mail_import')
        for plan in missing:
            checkpoint_step('recreate_mailbox:' + plan[1], lambda plan=plan: (
                mail.create_mailbox(*plan) or 'Mailbox recreated. Set a new password before signing in.'
            ))
        mail.snapshot()
        if not mail.ready:
            raise ValueError('Recreated mailboxes require administrator verification.')
    for address in mailboxes:
        checkpoint_step('mailbox:' + address, lambda address=address:
                        restore_mailbox(manager, spec, {**base, 'mailbox': address}, confirmation))
    if restore_missing_files and website_file_domain is not None:
        checkpoint_step('website_files:'+website_file_domain, lambda:
                        restore_selected_website_files(manager, spec, base, confirmation,
                                                       website_file_domain, website_files or None))
    elif restore_missing_files:
        for domain in report.get('file_restore_websites', {}):
            checkpoint_step('website_files:'+domain, lambda domain=domain:
                            restore_selected_website_files(manager, spec, base, confirmation, domain))
    for domain in website_paths.values():
        checkpoint_step('website:'+domain, lambda domain=domain:
                        restore_files(manager, spec, base, confirmation, missing_primary=True, website_domain=domain))
    if missing_primary:
        checkpoint_step('website', lambda: restore_files(manager, spec, base, confirmation, missing_primary=True))
    elif website and not website_domains and not restore_missing_files:
        checkpoint_step('website', lambda:
                        automatic_restore(manager, row, spec, journal, tls, base, confirmation)
                        .partition(' Databases, email, DNS and account settings were not restored.')[0])
    if restore_dns:
        dns_step = 'custom_dns:' + dns_domain_scope if dns_domain_scope else 'custom_dns'
        checkpoint_step(dns_step, lambda: restore_custom_dns(manager, spec, records))
    checks = resources.verify() if resources else {}
    if restore_missing_files or website_domains:
        checks['website_files'] = 'verified'
    manager.progress('final_verification')
    if website_domains:
        checks['website_files'] = 'verified'
    if (website and not website_domains and not restore_missing_files) or resources:
        current = manager.row(spec.account_id)
        if current['status'] in ('active', 'ssl_pending'):
            current_spec, _, _, current_tls = manager.trusted_account(current)
            manager.verify(current_spec, current_tls)
            checks['website_runtime'] = 'verified'
        else:
            checks['website_runtime'] = 'account_suspended'
    checks['application_data'] = 'manual_check_required'
    checks['mail_delivery'] = 'manual_check_required'
    checks['public_dns_and_ssl'] = 'cutover_check_required'
    checkpoint['verification'] = checks
    persist_checkpoint()
    skipped = sum(step['status'] == 'skipped' for step in checkpoint['steps'].values())
    if skipped:
        completed = sum(step['status'] == 'complete' for step in checkpoint['steps'].values())
        return f'Restore finished. {completed} steps completed. {skipped} mailbox imports skipped. See the restore results for details.'
    return 'Selected backup components and access resources restored. Review verification results and complete the application, mail delivery, public DNS, and SSL cutover checks.'
