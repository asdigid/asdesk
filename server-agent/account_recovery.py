"""Review account archives and prepare private recovery or migration staging."""
import argparse
import gzip
import hashlib
import ipaddress
import json
import os
from pathlib import Path, PurePosixPath
import pwd
import re
import shutil
import secrets
import subprocess
import stat
import sys
import tarfile
import tempfile
import time

import agent
import restore_files

MAX_MEMBERS = 200000
MAX_BYTES = 128 * 1024**3
BLOCK = 1024 * 1024


def member_path(name):
    path = PurePosixPath(name)
    if path.is_absolute() or '..' in path.parts or '\\' in name or any(ord(char) < 32 for char in name):
        raise ValueError('Archive contains an unsafe path.')
    if any(len(part.encode()) > 255 for part in path.parts) or len(path.parts) > 64:
        raise ValueError('Archive contains an unsupported path length.')
    return path


def digest(stream):
    value = hashlib.sha256()
    for block in iter(lambda: stream.read(BLOCK), b''):
        value.update(block)
    stream.seek(0)
    return value.hexdigest()


def archive_source(path):
    if not path.is_absolute():
        raise ValueError('Use an absolute archive path.')
    agent.trusted_chain(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    info = os.fstat(fd)
    if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o077 or info.st_size > MAX_BYTES:
        os.close(fd)
        raise ValueError('Use a private, root-owned archive of at most 128 GiB.')
    return os.fdopen(fd, 'rb')


def members(archive):
    seen = set()
    size = 0
    deadline = time.monotonic() + 1800
    for item in archive:
        path = member_path(item.name)
        if path in seen or len(seen) >= MAX_MEMBERS:
            raise ValueError('Archive contains duplicate paths or too many members.')
        seen.add(path)
        size += item.size
        if item.size < 0 or size > MAX_BYTES or time.monotonic() > deadline:
            raise ValueError('Archive exceeds the review limits.')
        if not (item.isfile() or item.isdir() or item.issym() or item.islnk()):
            raise ValueError('Archive contains a special file.')
        yield item, path


def native_components(source, output=None):
    """Verify the native manifest and checksum every flat component."""
    manifest = None
    observed = {}
    with tarfile.open(fileobj=source, mode='r|*') as archive:
        for item, path in members(archive):
            if path == PurePosixPath('asdig-account') and item.isdir():
                continue
            if len(path.parts) != 2 or path.parts[0] != 'asdig-account' or not item.isfile():
                raise ValueError('Unexpected native backup member.')
            name = path.name
            if name == 'manifest.json':
                if item.size > BLOCK:
                    raise ValueError('Backup manifest is too large.')
                manifest = json.load(archive.extractfile(item))
                continue
            value = hashlib.sha256()
            with archive.extractfile(item) as stream:
                if output is None:
                    for block in iter(lambda: stream.read(BLOCK), b''):
                        value.update(block)
                else:
                    fd = os.open(output / name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
                    with os.fdopen(fd, 'wb') as target:
                        for block in iter(lambda: stream.read(BLOCK), b''):
                            value.update(block)
                            target.write(block)
            observed[name] = {'bytes': item.size, 'sha256': value.hexdigest()}
    if not isinstance(manifest, dict) or manifest.get('format') != 'asdig-account-backup' or manifest.get('version') != 1:
        raise ValueError('Unsupported native backup manifest.')
    if observed != manifest.get('files') or not {'home.tar.gz', 'account.json'} <= observed.keys():
        raise ValueError('Backup component checksums or coverage do not match.')
    if output is not None:
        (output / 'manifest.json').write_text(json.dumps(manifest, indent=2) + '\n')
        os.chmod(output / 'manifest.json', 0o600)
    return manifest


def migration(source, prefix, destination=None):
    prefix = member_path(prefix)
    if not prefix.parts:
        raise ValueError('Choose the archive path that contains the website files.')
    categories = set()
    counts = {'files': 0, 'directories': 0, 'links_skipped': 0, 'bytes': 0}
    root = os.open(destination, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW) if destination else None
    try:
        with tarfile.open(fileobj=source, mode='r|*') as archive:
            for item, path in members(archive):
                normalized = {part.lower() for part in path.parts}
                if any(part.endswith('.sql') for part in normalized) or normalized & {'mysql', 'databases'}:
                    categories.add('database')
                if normalized & {'mail', 'mailboxes', 'vmail'}:
                    categories.add('mail')
                if normalized & {'dns', 'dnszones', 'named'}:
                    categories.add('dns')
                if path.parts[:len(prefix.parts)] != prefix.parts:
                    continue
                relative = path.parts[len(prefix.parts):]
                if item.issym() or item.islnk():
                    counts['links_skipped'] += 1
                    continue
                if item.isdir():
                    counts['directories'] += 1
                    if root is not None and relative:
                        os.close(restore_files.descend(root, relative))
                    continue
                if not relative:
                    raise ValueError('The chosen website prefix must be a directory.')
                counts['files'] += 1
                counts['bytes'] += item.size
                if root is None:
                    continue
                fd = restore_files.descend(root, relative[:-1])
                try:
                    target = os.open(relative[-1], os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640, dir_fd=fd)
                    with os.fdopen(target, 'wb') as output, archive.extractfile(item) as content:
                        shutil.copyfileobj(content, output, BLOCK)
                finally:
                    os.close(fd)
    finally:
        if root is not None:
            os.close(root)
    if not counts['files']:
        raise ValueError('No regular website files matched the selected prefix.')
    return {'website': counts, 'other_components_detected': sorted(categories)}


def cwp_component_kind(path):
    if not path.parts or any(part.lower() == 'public_html' for part in path.parts):
        return None
    lower = path.name.lower()
    if lower.endswith(('.sql', '.sql.gz')):
        return 'database'
    if lower.endswith('.zone') or (lower.endswith('.db') and any(
            part.lower() in ('dns', 'dnszones', 'named') for part in path.parts[:-1])):
        return 'dns'
    return None


def cwp_maildir(path):
    parts = path.parts
    if len(parts) > 2 and parts[-2] in ('cur', 'new') and 'Maildir' in parts[:-2]:
        return PurePosixPath(*parts[:parts.index('Maildir')+1])
    return None


def stage_cwp_component(source, destination, kind, selected, maildir_for=cwp_maildir, require_maildir=True):
    selected = member_path(selected)
    if not selected.parts or (kind == 'mail' and require_maildir and selected.name != 'Maildir'):
        raise ValueError('Choose an exact component path from the migration plan.')
    if kind != 'mail' and cwp_component_kind(selected) != kind:
        raise ValueError('Selected path does not match the requested component type.')
    counts = {'files': 0, 'bytes': 0, 'links_skipped': 0}
    available = shutil.disk_usage(destination).free
    root = os.open(destination, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        with tarfile.open(fileobj=source, mode='r|*') as archive:
            for item, path in members(archive):
                if kind == 'mail':
                    if maildir_for(path) != selected:
                        continue
                    relative = ('Maildir', *path.parts[len(selected.parts):])
                else:
                    if path != selected:
                        continue
                    relative = (path.name,)
                if item.issym() or item.islnk():
                    counts['links_skipped'] += 1
                    continue
                if not item.isfile():
                    continue
                if counts['bytes'] + item.size > available:
                    raise ValueError('Insufficient private staging space.')
                fd = restore_files.descend(root, relative[:-1])
                try:
                    target = os.open(relative[-1], os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                                     0o600, dir_fd=fd)
                    checksum = hashlib.sha256() if kind != 'mail' else None
                    with os.fdopen(target, 'wb') as output, archive.extractfile(item) as content:
                        for block in iter(lambda: content.read(BLOCK), b''):
                            output.write(block)
                            if checksum is not None:
                                checksum.update(block)
                        if kind == 'mail' and not require_maildir:
                            output.flush()
                            os.utime(output.fileno(), (item.mtime, item.mtime))
                    if checksum is not None:
                        counts['component_sha256'] = checksum.hexdigest()
                finally:
                    os.close(fd)
                counts['files'] += 1
                counts['bytes'] += item.size
    finally:
        os.close(root)
    if not counts['files']:
        raise ValueError('No regular files matched the selected component.')
    return {'kind': kind, 'archive_path': str(selected), **counts}


def cwp_inventory(source, website_prefix=None):
    explicit = member_path(website_prefix) if website_prefix else None
    if explicit is not None and not explicit.parts:
        raise ValueError('Use a nonempty website prefix.')
    websites, databases, zones, maildirs = {}, [], [], {}
    with tarfile.open(fileobj=source, mode='r|*') as archive:
        for item, path in members(archive):
            parts = path.parts
            if not parts:
                continue
            prefixes = {PurePosixPath(*parts[:i+1]) for i, name in enumerate(parts) if name.lower() == 'public_html'}
            if explicit is not None and parts[:len(explicit.parts)] == explicit.parts:
                prefixes.add(explicit)
            for prefix in prefixes:
                if prefix == path and not item.isdir():
                    continue
                stats = websites.setdefault(str(prefix), {'files': 0, 'bytes': 0, 'links_skipped': 0})
                if item.isfile():
                    stats['files'] += 1
                    stats['bytes'] += item.size
                elif item.issym() or item.islnk():
                    stats['links_skipped'] += 1
            if not item.isfile():
                continue
            entry = {'path': str(path), 'bytes': item.size}
            kind = cwp_component_kind(path) if not prefixes else None
            if kind == 'database':
                databases.append(entry)
            elif kind == 'dns':
                zones.append(entry)
            mailbox = cwp_maildir(path)
            if mailbox is not None:
                stats = maildirs.setdefault(str(mailbox), {'messages': 0, 'bytes': 0})
                stats['messages'] += 1
                stats['bytes'] += item.size
    websites = {key: value for key, value in websites.items() if value['files']}
    if explicit is not None and str(explicit) not in websites:
        raise ValueError('No regular website files matched the selected prefix.')
    return {
        'selected_website_prefix': str(explicit) if explicit is not None else next(iter(websites)) if len(websites) == 1 else None,
        'website_candidates': [{'path': name, **websites[name]} for name in sorted(websites)[:100]],
        'database_candidates': sorted(databases, key=lambda item: item['path'])[:100],
        'dns_candidates': sorted(zones, key=lambda item: item['path'])[:100],
        'maildir_candidates': [{'path': name, **maildirs[name]} for name in sorted(maildirs)[:100]],
        'candidate_totals': {'websites': len(websites), 'databases': len(databases), 'dns': len(zones), 'maildirs': len(maildirs)},
    }


def cwp_target(account):
    if type(account) is not int or not 1 <= account < 10**18:
        raise ValueError('Invalid target account ID.')
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    raw = agent.sql("SELECT JSON_OBJECT('username',username,'domain',primary_domain,'document_root',document_root,'status',status) "
                    "FROM hosting_accounts WHERE id=" + str(account) + " AND status IN ('active','ssl_pending','suspended')")
    if not raw:
        raise ValueError('Choose a provisioned ASDIG account.')
    target = json.loads(raw)
    username = target.get('username', '')
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', username) or username in agent.RESERVED:
        raise ValueError('Invalid target account identity.')
    home = Path('/home') / username
    user = pwd.getpwnam(username)
    agent.trusted_chain(home.parent)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != str(home) or home.is_symlink() or not home.is_dir() or home.stat().st_uid != user.pw_uid:
        raise ValueError('Target account home could not be verified.')
    path = Path(target['document_root'])
    if not path.is_absolute() or '..' in path.parts or path == home or home not in path.parents:
        raise ValueError('Target website must be inside the verified account home.')
    target['account_id'] = account
    return target


def cwp_plan(source, account, website_prefix=None):
    target = cwp_target(account)
    report = cwp_inventory(source, website_prefix)
    report['target'] = target
    selected = report['selected_website_prefix']
    report['website_staging_ready'] = selected is not None
    report['next'] = ('Use cwp-stage with the reviewed prefix, account ID and archive SHA-256.'
                      if selected else 'Choose a website prefix and run cwp-plan again.')
    report['manual_review'] = [
        'Verify the source and destination domains and inspect staged website files before publishing.',
        'Review SQL compatibility and choose a new destination database for each dump.',
        'Map source mailboxes and review DNS records before applying changes.',
    ]
    return report


def migration_home(account):
    if not 1 <= account < 10**18:
        raise ValueError('Invalid account ID.')
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    row = agent.sql('SELECT username FROM hosting_accounts WHERE id='+str(account)+" AND status IN ('active','ssl_pending','suspended')")
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', row) or row in agent.RESERVED:
        raise ValueError('Choose a provisioned hosting account.')
    user = pwd.getpwnam(row)
    home = Path('/home') / row
    agent.trusted_chain(home.parent)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != str(home) or home.is_symlink() or not home.is_dir() or home.stat().st_uid != user.pw_uid:
        raise ValueError('Account home could not be verified.')
    os.setgroups([])
    os.setgid(user.pw_gid)
    os.setuid(user.pw_uid)
    os.umask(0o077)
    return home


def copy_sql_dump(source, output, max_bytes):
    total = 0
    for block in iter(lambda: source.read(BLOCK), b''):
        total += len(block)
        if total > max_bytes:
            raise ValueError('SQL dump exceeds the expanded size or staging space limit.')
        output.write(block)
    if not total:
        raise ValueError('The staged SQL dump is empty.')
    output.seek(0)


def import_cwp_database(stage, suffix, source_database=None):
    import backup_restore

    if not stage.is_absolute() or stage.parent != agent.STATE or not re.fullmatch(r'cwp-component-[a-z0-9_]+', stage.name):
        raise ValueError('Use the private staging directory printed by cwp-component-stage.')
    agent.trusted_chain(stage)
    agent.root_owned(stage, True)
    receipt = stage / '.asdig-component-receipt.json'
    agent.root_owned(receipt, True)
    report = json.loads(receipt.read_text())
    component = report['component']
    path = member_path(component['archive_path'])
    if report['mode'] != 'cwp-component-stage' or component['kind'] != 'database' or cwp_component_kind(path) != 'database':
        raise ValueError('Choose a staged CWP database component.')
    dump_path = stage / 'payload' / path.name
    agent.trusted_chain(dump_path)
    if source_database is not None and not re.fullmatch(r'[a-zA-Z0-9_]{1,64}', source_database):
        raise ValueError('Invalid source database name.')
    with agent.queue_lock('CWP database import', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The agent is busy. No import was started.')
        reviewed = report['target']
        target = cwp_target(reviewed['account_id'])
        if any(target[key] != reviewed[key] for key in ('username', 'domain', 'document_root')):
            raise ValueError('The target account changed. Stage the component again.')
        owner_id = target['account_id']
        pending = agent.sql("SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=" + str(owner_id)
                            + " AND status IN ('queued','running')")
        if pending != '0':
            raise ValueError('Wait for the pending target account operation.')
        raw = agent.sql("SELECT JSON_OBJECT('snapshot',package_snapshot) FROM hosting_accounts WHERE id=" + str(owner_id))
        owner = {'id': owner_id, 'username': target['username'], 'package_snapshot': json.loads(raw)['snapshot']}
        with archive_source(dump_path) as source, tempfile.TemporaryFile(dir=stage) as original:
            if os.fstat(source.fileno()).st_size != component['bytes'] or digest(source) != component['component_sha256']:
                raise ValueError('The staged SQL dump checksum changed.')
            limit = min(8 * 1024**3, shutil.disk_usage(stage).free // (2 if source_database else 1))
            if path.name.lower().endswith('.gz'):
                with gzip.GzipFile(fileobj=source) as uncompressed:
                    copy_sql_dump(uncompressed, original, limit)
            else:
                copy_sql_dump(source, original, limit)
            with tempfile.TemporaryFile(dir=stage) as prepared:
                if source_database:
                    backup_restore.prepare_database_dump(original, prepared, source_database)
                journal = Path(tempfile.mkdtemp(prefix='import-', dir=stage))
                def record(data):
                    agent.create_file(journal / (data['phase'] + '.json'), json.dumps(data, indent=2), 0o600)

                result = backup_restore.import_new_database(
                    agent, owner, suffix, str(path), prepared if source_database else original,
                    lambda step: print(step, file=sys.stderr, flush=True), record)
        return {**result, 'journal': str(journal), 'target_account_id': owner_id}


def pack_staged_mail(maildir, payload, domain, local, component, preserve_folders=False):
    agent.trusted_chain(maildir)
    agent.root_owned(maildir, True)
    count = total = 0
    with tarfile.open(fileobj=payload, mode='w:gz') as archive:
        for path in sorted(maildir.rglob('*')):
            info = path.lstat()
            if stat.S_ISDIR(info.st_mode):
                agent.root_owned(path, True)
                continue
            if not stat.S_ISREG(info.st_mode) or path.parent.name not in ('cur', 'new'):
                raise ValueError('Unexpected entry in staged Maildir.')
            count += 1
            total += info.st_size
            if count > component['files'] or count >= MAX_MEMBERS or total > component['bytes']:
                raise ValueError('Staged mailbox size or message count changed.')
            flags = ''.join(sorted(set(path.name.partition(':2,')[2]) & set('DFPRS')))
            folder = path.relative_to(maildir).parts[:-2] if preserve_folders else ()
            if folder and (len(folder) != 1 or not folder[0].startswith('.')):
                raise ValueError('Unsupported staged mailbox folder.')
            name = str(PurePosixPath(domain, local, 'Maildir', *folder, 'cur', f'{count:09d}:2,{flags}'))
            member = tarfile.TarInfo(name)
            member.size = info.st_size
            member.mtime = int(info.st_mtime)
            with archive_source(path) as message:
                if os.fstat(message.fileno()).st_size != member.size:
                    raise ValueError('Staged mailbox message size changed.')
                archive.addfile(member, message)
    if not count or count != component['files'] or total != component['bytes']:
        raise ValueError('Staged mailbox size or message count changed.')


def import_cwp_mailbox(stage, address, preserve_folders=False):
    import backup_restore

    if not stage.is_absolute() or stage.parent != agent.STATE or not re.fullmatch(r'cwp-component-[a-z0-9_]+', stage.name):
        raise ValueError('Use the private staging directory printed by cwp-component-stage.')
    agent.trusted_chain(stage)
    agent.root_owned(stage, True)
    receipt = stage / '.asdig-component-receipt.json'
    agent.root_owned(receipt, True)
    report = json.loads(receipt.read_text())
    component = report['component']
    if report['mode'] != 'cwp-component-stage' or component['kind'] != 'mail':
        raise ValueError('Choose a staged CWP Maildir component.')
    if not re.fullmatch(r'[0-9a-f]{64}', report['sha256']):
        raise ValueError('Invalid archive checksum in the staging receipt.')
    token = ('CPANEL-' if preserve_folders else 'CWP-') + hashlib.sha256((report['sha256'] + ':' + component['archive_path']).encode()).hexdigest()[:20]
    with agent.queue_lock('CWP mailbox import', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The agent is busy. No import was started.')
        reviewed = report['target']
        target = cwp_target(reviewed['account_id'])
        if any(target[key] != reviewed[key] for key in ('username', 'domain', 'document_root')):
            raise ValueError('The target account changed. Stage the component again.')
        owner_id = target['account_id']
        if agent.sql("SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=" + str(owner_id)
                     + " AND status IN ('queued','running')") != '0':
            raise ValueError('Wait for the pending target account operation.')
        domain, local, quota = backup_restore.mailbox_destination(agent, owner_id, target['username'], address)
        if component['bytes'] + component['files'] * 1024 > shutil.disk_usage(stage).free:
            raise ValueError('Insufficient space to prepare the staged mailbox.')
        journal = Path(tempfile.mkdtemp(prefix='mail-import-', dir=stage))
        request = {'mailbox': address, 'token': token, 'target_account_id': owner_id, 'source': component['archive_path']}
        agent.create_file(journal / 'prepared.json', json.dumps(request, indent=2), 0o600)
        with tempfile.TemporaryFile(dir=stage) as payload:
            pack_staged_mail(stage / 'payload' / 'Maildir', payload, domain, local, component, preserve_folders)
            result = backup_restore.recover_mail_payload(agent, payload, domain, local, token, quota)
        agent.create_file(journal / 'complete.json', json.dumps({**request, **result}, indent=2), 0o600)
    return {**result, 'mailbox': address, 'journal': str(journal)}


def cwp_dns_content(stage_name, zone):
    if not isinstance(stage_name, str) or not re.fullmatch(r'cwp-component-[a-z0-9_]+', stage_name):
        raise ValueError('Invalid DNS staging directory.')
    stage = agent.STATE / stage_name
    agent.trusted_chain(stage)
    agent.root_owned(stage, True)
    receipt = stage / '.asdig-component-receipt.json'
    agent.root_owned(receipt, True)
    report = json.loads(receipt.read_text())
    component = report['component']
    path = member_path(component['archive_path'])
    if report['mode'] != 'cwp-component-stage' or component['kind'] != 'dns' or cwp_component_kind(path) != 'dns':
        raise ValueError('DNS backup staging receipt does not describe a zone.')
    reviewed = report['target']
    target = cwp_target(reviewed['account_id'])
    if any(target[key] != reviewed[key] for key in ('username', 'domain', 'document_root')):
        raise ValueError('DNS backup target account changed.')
    if zone != target['domain'] and agent.sql(
            'SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id=' + str(target['account_id'])
            + ' AND name=' + agent.sql_text(zone)) != '1':
        raise ValueError('DNS backup zone does not belong to the target account.')
    with archive_source(stage / 'payload' / path.name) as source:
        content = source.read(5 * 1024 * 1024 + 1)
    if (not 0 < len(content) <= 5 * 1024 * 1024 or len(content) != component['bytes']
            or hashlib.sha256(content).hexdigest() != component['component_sha256']):
        raise ValueError('DNS backup staging size or checksum changed.')
    return content


def cwp_dns_operation(mode, stage, zone, administrator, review):
    import dns_auto

    dns_auto.hostname(zone)
    if stage.parent != agent.STATE or type(administrator) is not int or not 1 <= administrator < 10**18:
        raise ValueError('Specify the private staging directory and a valid administrator ID.')
    agent.trusted_chain(agent.DB_CONFIG)
    agent.root_owned(agent.DB_CONFIG, True)
    if agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(administrator) + ' AND is_admin=1 AND is_active=1') != '1':
        raise ValueError('Choose an active ASDIG administrator.')
    record = {'cwp_stage': stage.name}
    if mode != 'cwp-dns-preview':
        if type(review) is not int or not 1 <= review < 10**18:
            raise ValueError('Specify the preview operation ID.')
        raw = agent.sql(
            "SELECT JSON_OBJECT('status',status,'message',message,'payload',payload) FROM dns_operations WHERE id="
            + str(review) + " AND action='restore_preview' AND zone_name=" + agent.sql_text(zone)
            + ' AND requested_by=' + str(administrator))
        result = json.loads(raw) if raw else {}
        payload = result.get('payload', {})
        if isinstance(payload, str):
            payload = json.loads(payload)
        if payload.get('record') != record:
            raise ValueError('Choose a preview for this staged DNS component.')
        if mode == 'cwp-dns-result':
            return {'operation_id': review, 'status': result['status'], 'message': result['message'], 'diff': payload.get('diff')}
        if result['status'] != 'completed' or not payload.get('candidate_sha256'):
            raise ValueError('Complete and review the DNS preview before applying.')
        record = {'review': review}
    cwp_dns_content(stage.name, zone)
    action = 'restore_zone' if mode == 'cwp-dns-apply' else 'restore_preview'
    zone_sql = agent.sql_text(zone)
    revision_check = ' AND z.revision=' + agent.sql_text(payload['revision']) if action == 'restore_zone' else ''
    raw = agent.sql(
        'START TRANSACTION; SELECT id INTO @zone_id FROM dns_zones WHERE name=' + zone_sql + ' FOR UPDATE; '
        'INSERT INTO dns_operations (dns_zone_id,zone_name,action,status,stage,message,payload,requested_by,created_at,updated_at) '
        'SELECT z.id,z.name,' + agent.sql_text(action) + ",'queued','queued','Waiting for the root DNS worker.',"
        "JSON_OBJECT('revision',z.revision,'record_id',NULL,'record',JSON_EXTRACT("
        + agent.sql_text(json.dumps(record)) + ",'$'))," + str(administrator) + ',UTC_TIMESTAMP(),UTC_TIMESTAMP() '
        'FROM dns_zones z WHERE z.id=@zone_id AND z.editable=1 AND z.revision IS NOT NULL' + revision_check
        + " AND NOT EXISTS (SELECT 1 FROM dns_operations d WHERE d.dns_zone_id=z.id AND d.status IN ('queued','running')); "
        'SELECT IF(ROW_COUNT()=1,LAST_INSERT_ID(),0); COMMIT;')
    if not raw.isdigit() or int(raw) < 1:
        raise ValueError('Zone changed, is busy, or is unavailable for editing. Refresh and preview again.')
    return {'operation_id': int(raw), 'zone': zone, 'status': 'queued'}


def scan_cwp_website(source, website_prefix, capacity, copy_member=None):
    prefix = member_path(website_prefix)
    if not prefix.parts:
        raise ValueError('Choose a reviewed website prefix.')
    count = size = 0
    files, directories = set(), set()
    with tarfile.open(fileobj=source, mode='r|*') as archive:
        for item, path in members(archive):
            if path.parts[:len(prefix.parts)] != prefix.parts:
                continue
            remainder = path.parts[len(prefix.parts):]
            if not remainder and not item.isdir():
                raise ValueError('The website prefix must refer to a directory.')
            if not (item.isdir() or item.isfile()):
                raise ValueError('The website contains links. Review and migrate those files separately.')
            if remainder:
                for parent in path.parents:
                    if parent == prefix or parent in directories:
                        break
                    directories.add(parent)
            if item.isdir():
                directories.add(path)
            else:
                files.add(path)
                count += 1
                size += item.size
                if size > capacity:
                    raise ValueError('Insufficient staging space for the website.')
            if copy_member is not None:
                copy_member(archive, item, remainder)
    if files & directories:
        raise ValueError('The website archive uses the same path as a file and a directory.')
    if not count:
        raise ValueError('No regular website files matched the selected prefix.')
    return {'files': count, 'bytes': size}


def pack_cwp_website(source, payload, website_prefix, relative, capacity):
    with tarfile.open(fileobj=payload, mode='w:gz') as output:
        def copy_member(archive, item, remainder):
            copy = tarfile.TarInfo(str(PurePosixPath(relative, *remainder)))
            copy.mode = 0o750 if item.isdir() else 0o640
            copy.type = tarfile.DIRTYPE if item.isdir() else tarfile.REGTYPE
            if item.isdir():
                output.addfile(copy)
            else:
                copy.size = item.size
                with archive.extractfile(item) as content:
                    output.addfile(copy, content)

        counts = scan_cwp_website(source, website_prefix, capacity, copy_member)
    payload.seek(0)
    return counts


def publish_cwp_website(archive, account, website_prefix, checksum):
    agent.trusted_chain(agent.STATE)
    agent.root_owned(agent.STATE, True)
    with agent.queue_lock('CWP website publishing', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The agent is busy. No website was published.')
        return publish_suspended_website(archive, account, website_prefix, checksum)


def publish_suspended_website(archive, account, website_prefix, checksum, *, replace_existing=False, journal=None):
    # Caller holds agent.lock for the entire directory exchange.
    target = cwp_target(account)
    if target['status'] != 'suspended':
        raise ValueError('Suspend the target account before publishing.')
    if agent.sql('SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=' + str(account)
                 + " AND status IN ('queued','running')") != '0':
        raise ValueError('Wait for the pending target account operation.')
    username = target['username']
    user = pwd.getpwnam(username)
    home = Path(user.pw_dir)
    document_root = Path(target['document_root'])
    relative = str(document_root.relative_to(home))
    info = document_root.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != user.pw_uid or (not replace_existing and any(document_root.iterdir())):
        raise ValueError('Publishing requires an existing empty document root owned by the target account.')
    helper = Path(__file__).with_name('restore_files.py')
    agent.trusted_chain(helper)
    agent.root_owned(helper)
    if journal is None:
        journal = Path(tempfile.mkdtemp(prefix='cwp-website-', dir=agent.STATE))
    else:
        journal.mkdir(mode=0o700)
    def record(name, data):
        agent.create_file(journal / name, json.dumps(data, indent=2), 0o600)
    def helper_call(action, data, payload=None):
        result = subprocess.run(['/usr/sbin/runuser', '-u', username, '--', '/usr/bin/python3', str(helper),
                                 action, str(home), relative, json.dumps(data)],
                                stdin=payload, capture_output=True, text=True, timeout=1800)
        if result.returncode:
            agent.create_file(journal / (action + '-error.log'), result.stderr[:16384], 0o600)
            raise ValueError('Website publishing stopped. Inspect ' + str(journal) + ' before retrying.')
        return json.loads(result.stdout)
    with archive_source(archive) as source, tempfile.TemporaryFile(dir=journal) as payload:
        if digest(source) != checksum:
            raise ValueError('Archive checksum differs from the reviewed file.')
        capacity = min(shutil.disk_usage(journal).free, shutil.disk_usage(document_root).free)
        counts = pack_cwp_website(source, payload, website_prefix, relative, capacity)
        token = secrets.token_hex(16)
        data = {'token': token, 'before': restore_files.identity(info)}
        record('request.json', {'target': target, 'sha256': checksum, 'website_prefix': website_prefix, **data})
        plan = helper_call('prepare', data, payload)
        if any(plan[key] != value for key, value in counts.items()):
            raise ValueError('Prepared website does not match the reviewed archive selection.')
        plan['require_empty'] = not replace_existing
        record('prepared.json', plan)
        result = helper_call('exchange', plan)
    previous = str(document_root.parent / result['previous_directory'])
    outcome = {**counts, 'document_root': str(document_root), 'previous_directory': previous,
               'target_status': 'suspended', 'journal': str(journal)}
    record('complete.json', outcome)
    return outcome


def rollback_cwp_website(journal):
    if not journal.is_absolute() or journal.parent != agent.STATE or not re.fullmatch(r'cwp-website-[a-z0-9_]+', journal.name):
        raise ValueError('Use the private journal directory from website publishing.')
    agent.trusted_chain(journal)
    agent.root_owned(journal, True)

    def read(name):
        path = journal / name
        agent.root_owned(path, True)
        return json.loads(path.read_text())

    with agent.queue_lock('CWP website rollback', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The agent is busy. No rollback was started.')
        complete = journal / 'rollback-complete.json'
        if complete.exists():
            return read(complete.name)
        request = read('request.json')
        prepared = read('prepared.json')
        reviewed = request['target']
        target = cwp_target(reviewed['account_id'])
        if any(target[key] != reviewed[key] for key in ('username', 'domain', 'document_root')):
            raise ValueError('Target account changed after publishing.')
        if target['status'] != 'suspended':
            raise ValueError('Suspend the target account before rolling back.')
        if agent.sql('SELECT COUNT(*) FROM account_operations WHERE hosting_account_id=' + str(target['account_id'])
                     + " AND status IN ('queued','running')") != '0':
            raise ValueError('Wait for the pending target account operation.')
        if (prepared['stage'] != '.asdig-restore-' + request['token'] or prepared['before'] != request['before']
                or prepared['before'] == prepared['prepared']):
            raise ValueError('Website publishing journal identities do not match.')
        username = target['username']
        home = Path(pwd.getpwnam(username).pw_dir)
        document_root = Path(target['document_root'])
        relative = str(document_root.relative_to(home))
        plan = {'stage': prepared['stage'], 'before': prepared['prepared'],
                'prepared': prepared['before'], 'require_stage_empty': prepared.get('require_empty', True)}
        helper = Path(__file__).with_name('restore_files.py')
        agent.trusted_chain(helper)
        agent.root_owned(helper)
        result = subprocess.run(['/usr/sbin/runuser', '-u', username, '--', '/usr/bin/python3', str(helper),
                                 'exchange', str(home), relative, json.dumps(plan)],
                                capture_output=True, text=True, timeout=120)
        if result.returncode:
            error_path = journal / ('rollback-error-' + secrets.token_hex(8) + '.log')
            agent.create_file(error_path, result.stderr[:16384], 0o600)
            raise ValueError('Website rollback stopped. Inspect ' + str(error_path) + ' before retrying.')
        restored = json.loads(result.stdout)
        if restored.get('applied') is not True or restored.get('previous_directory') != plan['stage']:
            raise ValueError('Rollback response could not be verified. Inspect the publishing journal.')
        outcome = {'document_root': str(document_root), 'retained_migration': str(document_root.parent / plan['stage']),
                   'target_status': 'suspended', 'journal': str(journal)}
        agent.create_file(complete, json.dumps(outcome, indent=2), 0o600)
        return outcome


def probe_cwp_http(domain, scheme, path):
    port = 443 if scheme == 'https' else 80
    args = ['/usr/bin/curl', '-q', '--noproxy', '*', '--silent', '--head',
            '--connect-timeout', '4', '--max-time', '10',
            '--resolve', f'{domain}:{port}:127.0.0.1',
            '--output', '/dev/null', '--write-out', '%{http_code}', '--url', f'{scheme}://{domain}{path}']
    result = subprocess.run(args, capture_output=True, text=True, timeout=12)
    status = int(result.stdout) if re.fullmatch(r'[1-5][0-9]{2}', result.stdout) else None
    if result.returncode:
        state = {7: 'connection_failed', 28: 'timed_out', 35: 'tls_handshake_failed',
                 51: 'tls_verification_failed', 60: 'tls_verification_failed'}.get(result.returncode, 'probe_failed')
    elif status is not None and 200 <= status < 300:
        state = 'responding'
    elif status is not None and 300 <= status < 400:
        state = 'redirect'
    else:
        state = 'unexpected_response'
    return {'state': state, 'status': status, 'curl_exit': result.returncode}


def cwp_cutover_check(target, path):
    import dns_auto

    if not re.fullmatch(r'/[a-zA-Z0-9._~/%-]{0,1023}', path) or path.startswith('//'):
        raise ValueError('Use a URL path beginning with one slash and without a query string.')
    domain = dns_auto.hostname(target['domain'])
    result = {'target': target, 'probe_path': path, 'probe_address': '127.0.0.1'}
    if target['status'] == 'suspended':
        return {**result, 'state': 'target_suspended'}
    http = probe_cwp_http(domain, 'http', path)
    https = probe_cwp_http(domain, 'https', path)
    state = ('https_responding' if https['state'] == 'responding'
             else 'http_responding' if http['state'] == 'responding'
             else 'review_required')
    return {**result, 'state': state, 'http': http, 'https': https}


def public_dns_answer(domain, resolver, kind):
    args = ['/usr/bin/dig', '-r', '@' + resolver, domain + '.', kind,
            '+time=2', '+tries=1', '+noall', '+comments', '+answer']
    try:
        result = subprocess.run(args, capture_output=True, text=True, timeout=5)
    except subprocess.TimeoutExpired:
        return {'status': 'TIMEOUT', 'values': []}
    header = re.search(r'(?m)^;; ->>HEADER<<-.*?status: ([A-Z]+),', result.stdout)
    if result.returncode or not header:
        return {'status': 'LOOKUP_FAILED', 'values': []}
    values = set()
    if header[1] == 'NOERROR':
        for line in result.stdout.splitlines():
            fields = line.split(None, 4)
            if not line.startswith(';') and len(fields) == 5 and fields[2:4] == ['IN', kind]:
                values.add(fields[4].lower())
    return {'status': header[1], 'values': sorted(values)}


def cwp_public_dns_check(target):
    import server_settings

    domain = server_settings.hostname(target['domain'])
    agent.trusted_chain(agent.CONFIG)
    agent.root_owned(agent.CONFIG, True)
    expected = str(ipaddress.IPv4Address(json.loads(agent.CONFIG.read_text())['server_ip']))
    checks = {resolver: {kind: public_dns_answer(domain, resolver, kind) for kind in ('A', 'AAAA', 'MX')}
              for resolver in server_settings.RESOLVERS}
    ipv4_matches = all(rows['A'] == {'status': 'NOERROR', 'values': [expected]} for rows in checks.values())
    ipv6_absent = all(rows['AAAA'] == {'status': 'NOERROR', 'values': []} for rows in checks.values())
    return {'target': target, 'expected_ipv4': expected, 'resolvers': checks,
            'web_dns': 'ipv4_matches' if ipv4_matches and ipv6_absent else 'review_required'}


def cwp_readiness(account, phase, path):
    target = cwp_target(account)
    local = cwp_cutover_check(target, path)
    web_checks = {'local_https': 'passed' if local['state'] == 'https_responding' else 'review_required'}
    public = None
    if phase == 'after':
        public = cwp_public_dns_check(target)
        web_checks['public_web_dns'] = 'passed' if public['web_dns'] == 'ipv4_matches' else 'review_required'
    return {
        'target': target,
        'phase': phase,
        'web_status': 'checks_passed' if all(status == 'passed' for status in web_checks.values()) else 'review_required',
        'web_checks': web_checks,
        'local_web': {key: value for key, value in local.items() if key != 'target'},
        'public_dns': {key: value for key, value in public.items() if key != 'target'} if public else None,
        'manual_checks': {
            'application_data': 'Open a page that reads a known record from the imported database.',
            'mail': 'Confirm the intended MX routing, then send and receive a test message.',
        },
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=['native-review', 'native-stage', 'cpanel-review', 'cpanel-stage', 'cwp-review', 'cwp-stage', 'cwp-plan', 'cwp-component-stage', 'cwp-database-import', 'cwp-mailbox-import', 'cwp-dns-preview', 'cwp-dns-result', 'cwp-dns-apply', 'cwp-website-publish', 'cwp-website-rollback', 'cwp-cutover-check', 'cwp-public-dns-check', 'cwp-readiness', 'cwp-workflow-init', 'cwp-workflow'])
    parser.add_argument('archive', type=Path, nargs='?')
    parser.add_argument('--sha256')
    parser.add_argument('--website-prefix')
    parser.add_argument('--account', type=int)
    parser.add_argument('--component', choices=['database', 'dns', 'mail'])
    parser.add_argument('--component-path')
    parser.add_argument('--suffix')
    parser.add_argument('--source-database')
    parser.add_argument('--confirm')
    parser.add_argument('--mailbox')
    parser.add_argument('--zone')
    parser.add_argument('--administrator', type=int)
    parser.add_argument('--review', type=int)
    parser.add_argument('--probe-path', default='/')
    parser.add_argument('--phase', choices=['before', 'after'], default='before')
    parser.add_argument('--step', default='status')
    parser.add_argument('--retry', action='store_true')
    args = parser.parse_args()
    if os.geteuid() or (args.mode.endswith('-stage') and not re.fullmatch(r'[a-f0-9]{64}', args.sha256 or '')):
        parser.error('Run as root. Staging requires the SHA-256 shown by review.')
    if args.mode in ('cwp-workflow-init', 'cwp-workflow'):
        import cwp_workflow
        if args.archive is None:
            parser.error('Specify a private mapping file or workflow directory.')
        os.umask(0o077)
        agent.trusted_chain(agent.STATE)
        agent.root_owned(agent.STATE, True)
        result = (cwp_workflow.initialize(sys.modules[__name__], args.archive) if args.mode == 'cwp-workflow-init'
                  else cwp_workflow.run_step(sys.modules[__name__], args.archive, args.step, args.confirm, args.probe_path, args.retry))
        print(json.dumps(result, indent=2))
        return
    if args.mode == 'cwp-readiness':
        if args.account is None:
            parser.error('Specify the target ASDIG account ID with --account.')
        print(json.dumps(cwp_readiness(args.account, args.phase, args.probe_path), indent=2))
        return
    if args.mode == 'cwp-public-dns-check':
        if args.account is None:
            parser.error('Specify the target ASDIG account ID with --account.')
        print(json.dumps(cwp_public_dns_check(cwp_target(args.account)), indent=2))
        return
    if args.mode == 'cwp-cutover-check':
        if args.account is None:
            parser.error('Specify the target ASDIG account ID with --account.')
        print(json.dumps(cwp_cutover_check(cwp_target(args.account), args.probe_path), indent=2))
        return
    if args.archive is None:
        parser.error('Specify the archive, staging directory, or journal path.')
    if args.mode == 'cwp-database-import':
        if args.confirm != 'IMPORT' or not re.fullmatch(r'[a-z][a-z0-9_]{0,31}', args.suffix or ''):
            parser.error('Use --suffix with a new database suffix and --confirm IMPORT.')
        os.umask(0o077)
        print(json.dumps(import_cwp_database(args.archive, args.suffix, args.source_database), indent=2))
        return
    if args.mode == 'cwp-mailbox-import':
        if args.confirm != 'IMPORT' or not args.mailbox:
            parser.error('Use --mailbox with the destination address and --confirm IMPORT.')
        os.umask(0o077)
        print(json.dumps(import_cwp_mailbox(args.archive, args.mailbox), indent=2))
        return
    if args.mode.startswith('cwp-dns-'):
        if not args.zone or (args.mode == 'cwp-dns-apply' and args.confirm != 'RESTORE'):
            parser.error('Specify --zone. Applying requires --confirm RESTORE.')
        print(json.dumps(cwp_dns_operation(args.mode, args.archive, args.zone, args.administrator, args.review), indent=2))
        return
    if args.mode == 'cwp-website-publish':
        if args.confirm != 'PUBLISH' or args.account is None or not args.website_prefix or not re.fullmatch(r'[a-f0-9]{64}', args.sha256 or ''):
            parser.error('Use --account, --website-prefix, --sha256 and --confirm PUBLISH.')
        os.umask(0o077)
        print(json.dumps(publish_cwp_website(args.archive, args.account, args.website_prefix, args.sha256), indent=2))
        return
    if args.mode == 'cwp-website-rollback':
        if args.confirm != 'ROLLBACK':
            parser.error('Use the publishing journal path and --confirm ROLLBACK.')
        os.umask(0o077)
        print(json.dumps(rollback_cwp_website(args.archive), indent=2))
        return
    native = args.mode.startswith('native')
    component_stage = args.mode == 'cwp-component-stage'
    if component_stage and not (args.component and args.component_path):
        parser.error('Specify --component and --component-path from the migration plan.')
    if not native and args.mode not in ('cwp-plan', 'cwp-component-stage') and not args.website_prefix:
        parser.error('Specify --website-prefix with the website directory inside the archive.')
    if not native and (args.mode.endswith('-stage') or args.mode == 'cwp-plan') and args.account is None:
        parser.error('Specify the target ASDIG account ID with --account.')
    os.umask(0o077)
    with archive_source(args.archive) as source:
        sha = digest(source)
        if args.sha256 and args.sha256 != sha:
            raise ValueError('Archive checksum differs from the reviewed file.')
        result = {'sha256': sha, 'mode': args.mode}
        destination = None
        try:
            if args.mode == 'native-stage':
                agent.trusted_chain(agent.STATE)
                destination = Path(tempfile.mkdtemp(prefix='recovery-', dir=agent.STATE))
            elif component_stage:
                target = cwp_target(args.account)
                agent.trusted_chain(agent.STATE)
                agent.root_owned(agent.STATE, True)
                destination = Path(tempfile.mkdtemp(prefix='cwp-component-', dir=agent.STATE))
            elif args.mode.endswith('-stage'):
                destination = Path(tempfile.mkdtemp(prefix='.asdig-migration-', dir=migration_home(args.account)))
            if native:
                manifest = native_components(source, destination)
                result.update(username=manifest['username'], components=sorted(manifest['files']))
            elif component_stage:
                result['target'] = target
                payload = destination / 'payload'
                payload.mkdir(mode=0o700)
                result['component'] = stage_cwp_component(source, payload, args.component, args.component_path)
                result['payload_directory'] = str(payload)
                result['staging_directory'] = str(destination)
                receipt = destination / '.asdig-component-receipt.json'
                with receipt.open('x') as output:
                    json.dump(result, output, indent=2)
                    output.write('\n')
            elif args.mode == 'cwp-plan':
                result.update(cwp_plan(source, args.account, args.website_prefix))
            else:
                result.update(migration(source, args.website_prefix, destination))
            if destination:
                result['staging_directory'] = str(destination)
        except BaseException:
            if destination is not None:
                shutil.rmtree(destination)
            raise
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, EOFError, KeyError, TypeError, tarfile.TarError, agent.Refused) as error:
        sys.exit(str(error))
