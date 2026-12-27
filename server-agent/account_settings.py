"""Edits validated account policy, retaining old settings until root verification succeeds."""
import dataclasses
import json
import os
import pwd
import re
import time
from pathlib import Path

FIELDS = {'contact_name', 'contact_email', 'php_version', 'ssl_requested', 'ssh_enabled',
          'hosting_package_id', 'package_snapshot', 'php_max_children', 'request_timeout', 'open_files'}


ROOT_CHECK=r'''
import os,sys,subprocess
home,relative,action,probe,source=sys.argv[1:]
fd=os.open(home,os.O_DIRECTORY|os.O_NOFOLLOW)
try:
    for segment in relative.split('/'):
        if action=='probe':
            try:os.mkdir(segment,0o750,dir_fd=fd)
            except FileExistsError:pass
        child=os.open(segment,os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=fd)
        info=os.fstat(child)
        if info.st_uid!=os.getuid() or info.st_mode & 0o022:raise RuntimeError('Target directory ownership or write permissions are unsafe.')
        os.close(fd);fd=child
        subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r-x','/proc/self/fd/'+str(fd)],pass_fds=(fd,),check=True)
    if action=='probe':
        out=os.open(probe,os.O_CREAT|os.O_EXCL|os.O_WRONLY|os.O_NOFOLLOW,0o640,dir_fd=fd)
        with os.fdopen(out,'w') as file:file.write(source)
        item=os.open(probe,os.O_RDONLY|os.O_NOFOLLOW,dir_fd=fd)
        try:subprocess.run(['/usr/bin/setfacl','-m','u:nginx:r--','/proc/self/fd/'+str(item)],pass_fds=(item,),check=True)
        finally:os.close(item)
    elif action=='remove':os.unlink(probe,dir_fd=fd)
finally:os.close(fd)
'''

def assignment_id(value):
    if value is not None and (type(value) is not int or value < 1): raise ValueError('Invalid account assignment ID.')
    return value


def validate_changes(manager, row, changes):
    from workspace_scope import workspace_extension
    workspace_policy = workspace_extension(manager.agent)
    allowed = FIELDS | ({'document_root'} if isinstance(changes, dict) and 'document_root' in changes else set())
    if workspace_policy:
        allowed.update(workspace_policy.account_edit_fields())
    if not isinstance(changes, dict) or set(changes) != allowed: raise ValueError('Unexpected edit fields.')
    name = changes['contact_name']
    if not isinstance(name, str) or not 1 <= len(name.strip()) <= 120 or any(ord(char) < 32 for char in name):
        raise ValueError('Invalid contact name.')
    assignment_id(changes['hosting_package_id'])
    if workspace_policy:
        workspace_policy.validate_account_change(manager, row, changes)
    package_keys = ('package_snapshot', 'php_max_children', 'request_timeout', 'open_files')
    if changes['hosting_package_id'] == row.get('hosting_package_id'):
        if any(changes[key] != row.get(key) for key in package_keys):
            raise ValueError('Existing package snapshot cannot be silently changed.')
    elif changes['hosting_package_id'] is None:
        if any(changes[key] is not None for key in package_keys): raise ValueError('Default package policy must not include custom limits.')
    else:
        snapshot = changes['package_snapshot']
        if not isinstance(snapshot, dict) or snapshot.get('package_id') != changes['hosting_package_id']:
            raise ValueError('Package snapshot does not match the assignment.')
        columns = ('name', 'revision', 'disk_space_mb', 'bandwidth_gb', 'domains_limit', 'databases_limit', 'mailboxes_limit',
                   'ftp_accounts_limit', 'process_limit', 'php_max_children', 'request_timeout', 'open_files', 'backup_enabled')
        pairs = ','.join("'"+key+"',"+key for key in columns)
        raw = manager.agent.sql('SELECT JSON_OBJECT('+pairs+') FROM hosting_packages WHERE id='+str(changes['hosting_package_id'])+' AND is_active=1')
        if not raw: raise ValueError('Package is no longer available.')
        package = json.loads(raw)
        if set(snapshot) != set(columns)|{'package_id', 'captured_at'} or any(snapshot[key] != package[key] for key in columns):
            raise ValueError('Package changed after this operation was queued. Select it again.')
        if any(changes[key] != snapshot[key] for key in package_keys[1:]): raise ValueError('Package runtime limits differ from the captured policy.')
    return name.strip()


def target_root(manager, spec, value):
    prefix = str(spec.scope) + '/'
    segment = r'[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*'
    if not isinstance(value, str) or len(value) > 512 or not value.startswith(prefix) or not re.fullmatch(segment + r'(?:/' + segment + r')*', value[len(prefix):]):
        raise ValueError('Use a directory inside the current account scope without dot segments.')
    if manager.agent.sql("SELECT COUNT(*) FROM domain_operations WHERE hosting_domain_id IN (SELECT id FROM hosting_domains WHERE hosting_account_id=" + str(spec.account_id) + ") AND status IN ('queued','running')") != '0':
        raise ValueError('Wait for pending domain operations before changing the document root.')
    target = Path(value)
    roots = manager.agent.sql('SELECT JSON_OBJECT(\'root\',document_root) FROM hosting_domains WHERE hosting_account_id=' + str(spec.account_id))
    for line in roots.splitlines():
        other = Path(json.loads(line)['root'])
        if target == other or target in other.parents or other in target.parents:
            raise ValueError('Document root overlaps another website.')
    return value


def root_probe(manager, spec, root, action, probe):
    relative = target_root(manager, spec, root)[len(str(spec.scope)) + 1:]
    manager.agent.run(['/usr/sbin/runuser', '-u', spec.username, '--', '/usr/bin/python3', '-I', '-c', ROOT_CHECK, str(spec.scope), relative, action, probe, manager.agent.health_source(probe)])


def verify_root(manager, spec, tls, probe):
    deadline = time.monotonic() + 20
    while True:
        try:
            port = '443' if tls else '80'
            protocol = 'https' if tls else 'http'
            result = json.loads(manager.agent.run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '3', '--resolve', spec.domain + ':' + port + ':127.0.0.1', protocol + '://' + spec.domain + '/' + probe], 5))
            if not isinstance(result, dict) or result.get('marker') != probe or result.get('php') != spec.php or type(result.get('pid')) is not int or result['pid'] < 1:
                raise ValueError('Website PHP probe did not match the requested runtime.')
            uid = pwd.getpwnam(spec.username).pw_uid
            process = Path('/proc/' + str(result['pid']) + '/status').read_text()
            match = re.search(r'^Uid:\s+(\d+)\s+(\d+)', process, re.M)
            if not match or (int(match[1]), int(match[2])) != (uid, uid):
                raise manager.agent.HealthIdentityError('PHP identity differs from the account owner.')
            manager.agent.verify_php_ini(spec, result)
            manager.agent.verify_open_files(result['pid'], spec.open_files)
            return
        except manager.agent.HealthIdentityError:
            raise
        except (ValueError, OSError, manager.agent.Refused):
            if time.monotonic() >= deadline:
                raise
            time.sleep(.3)


def edit(manager, row, spec, journal, tls, changes):
    changes = dict(changes)
    php_ini = manager.agent.validate_php_ini(changes.pop('php_ini', row.get('php_ini')))
    name = validate_changes(manager, row, changes)
    changes['php_ini'] = php_ini
    agent = manager.agent
    from workspace_scope import workspace_extension
    workspace_policy = workspace_extension(agent)
    proposed = dict(row, **changes)
    root_changed = proposed.get('document_root') != row.get('document_root')
    if root_changed:
        target_root(manager, spec, proposed['document_root'])
        if row['status'] == 'suspended':
            raise ValueError('Reactivate the account before changing its document root.')
    new = agent.validate_spec(proposed, manager.configuration)
    if spec.ssl_requested and not new.ssl_requested: raise ValueError('SSL cannot be disabled through account editing.')
    legacy_runtime_directory = spec.home / '.asdig'
    legacy_runtime_needs_migration = legacy_runtime_directory.is_dir() and not legacy_runtime_directory.is_symlink()
    runtime_changed = agent.render_pool(new) != agent.render_pool(spec) or legacy_runtime_needs_migration
    shell_changed = new.ssh_enabled != spec.ssh_enabled
    if row['status'] == 'suspended' and (runtime_changed or shell_changed or new.ssl_requested != spec.ssl_requested or changes['hosting_package_id'] != row.get('hosting_package_id')):
        raise ValueError('Reactivate the account before changing package, PHP, SSH or SSL.')
    switched = new.php != spec.php
    if runtime_changed:
        manager.shared_resources(spec)
        if switched and (new.pool_file.exists() or Path(new.socket).exists()):
            raise ValueError('Target PHP pool or socket already exists.')
        agent.run(['/usr/bin/systemctl', 'is-active', 'php'+new.php.replace('.', '')+'-php-fpm'])
    policy = agent.ssh_policy()
    if shell_changed: policy.preflight()
    applied_shell = False
    runtime_applied = False
    website_applied = False
    probe_created = False
    probe = 'asdig-root-health-' + os.urandom(16).hex() + '.php'
    previous_journal = json.loads(json.dumps(journal))
    try:
        if root_changed:
            manager.progress('website')
            root_probe(manager, spec, new.document_root, 'probe', probe)
            probe_created = True
        if runtime_changed:
            runtime_applied = True
            manager.progress('php')
            agent.ensure_runtime_storage(spec)
            if switched: agent.create_file(new.pool_file, agent.render_pool(new))
            else: manager.replace(spec.pool_file, agent.render_pool(new))
        if switched or root_changed:
            manager.progress('website')
            website_applied = True
            manager.replace(spec.site_file, agent.render_nginx(new, tls))
        if runtime_changed or root_changed:
            manager.reload([spec.php, new.php])
            manager.progress('verification')
            if root_changed:
                verify_root(manager, new, tls, probe)
                root_probe(manager, spec, new.document_root, 'remove', probe)
                probe_created = False
            else:
                manager.verify(new, tls)
            if switched:
                spec.pool_file.unlink(); manager.reload([spec.php, new.php])
        if shell_changed:
            policy.apply(spec.username, new.ssh_enabled); applied_shell = True
        journal['spec'] = dataclasses.asdict(new)
        if new.ssl_requested and not tls and row['status'] != 'suspended': journal['stage'] = 'ssl_pending'
        # Root journal first. A failed database commit leaves the old journal restored below.
        agent.save_state(spec.account_id, journal)
        assignments = {'contact_name':name, 'contact_email':new.email, 'php_version':new.php,
                       'document_root':new.document_root, 'ssl_requested':int(new.ssl_requested), 'ssh_enabled':int(new.ssh_enabled),
                       'hosting_package_id':changes['hosting_package_id'],
                       'package_snapshot':json.dumps(changes['package_snapshot']) if changes['package_snapshot'] is not None else None,
                       'php_ini':json.dumps(php_ini) if php_ini is not None else None,
                       'php_max_children':changes['php_max_children'], 'request_timeout':changes['request_timeout'], 'open_files':changes['open_files']}
        if workspace_policy:
            assignments.update(workspace_policy.account_edit_assignments(changes))
        def sql_value(value):
            if value is None: return 'NULL'
            if type(value) is int: return str(value)
            return agent.sql_text(value)
        agent.sql('UPDATE hosting_accounts SET '+','.join(key+'='+sql_value(value) for key,value in assignments.items())+',updated_at=UTC_TIMESTAMP() WHERE id='+str(spec.account_id))
    except Exception:
        if applied_shell: policy.apply(spec.username, spec.ssh_enabled)
        if website_applied:
            manager.replace(spec.site_file, agent.render_nginx(spec, tls))
        if runtime_applied:
            manager.replace(spec.pool_file, agent.render_pool(spec))
            if switched and new.pool_file.exists(): new.pool_file.unlink()
        if runtime_applied or website_applied:
            manager.reload([spec.php, new.php])
        journal.clear(); journal.update(previous_journal)
        agent.save_state(spec.account_id, journal)
        raise
    finally:
        if probe_created:
            try:
                root_probe(manager, spec, new.document_root, 'remove', probe)
            except Exception as error:
                manager.write_private(manager.directory / 'probe-cleanup.json', {'error': str(error)})
    if new.ssl_requested and not tls and row['status'] != 'suspended':
        manager.progress('ssl'); agent.update(spec.account_id, 'ssl_pending', 'pending')
        try:
            if manager.dns is not None and not manager.agent.dedicated_ipv4(new.account_id):
                manager.dns.ensure(new, manager.configuration)
            agent.finish(new, manager.configuration, journal)
        except Exception as error:
            journal['ssl_error'] = str(error); agent.save_state(spec.account_id, journal)
    return 'Account settings applied. SSH credentials are managed separately; existing SSH sessions are not disconnected.'
