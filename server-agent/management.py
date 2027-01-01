"""Validated root-only hosting account operations, serialized by agent.lock."""
import dataclasses
import fcntl
import grp
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time

def load_account_deletion(agent):
    path = Path(__file__).with_name('account_deletion.py')
    agent.trusted_chain(path)
    loader = importlib.util.spec_from_file_location('asdig_account_deletion', path)
    module = importlib.util.module_from_spec(loader)
    loader.loader.exec_module(module)
    return module


# ASDIG TRUSTED ACCOUNT SIBLING IMPORTS V1
def _asdig_account_imports():
    # Python -I deliberately omits the script directory. Add only verified root code.
    root = Path('/usr/local/libexec/asdesk-agent')
    for entry in (root, *root.parents):
        info = entry.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise RuntimeError('Untrusted agent directory: ' + str(entry))
    for entry in root.iterdir():
        if entry.suffix == '.py' or entry.is_dir():
            info = entry.lstat()
            if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
                raise RuntimeError('Untrusted agent import: ' + str(entry))
    if str(root) not in sys.path:
        sys.path.insert(0, str(root))
_asdig_account_imports()
# END ASDIG TRUSTED ACCOUNT SIBLING IMPORTS V1

ACTIONS = {'dedicated_ip', 'credentials', 'edit', 'suspend', 'resume', 'ssl', 'delete', 'backup', 'restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components', 'fix_permissions', 'ownership_review', 'repair_ownership'}
STATES = {'dedicated_ip': {'active', 'ssl_pending', 'suspended'}, **dict.fromkeys(('ownership_review', 'repair_ownership', 'restore_database', 'restore_mailbox', 'restore_components'), {'active', 'ssl_pending', 'suspended'}), 'fix_permissions': {'active', 'ssl_pending', 'suspended'}, 'restore_files': {'active', 'ssl_pending', 'suspended'}, 'restore_review': {'active', 'ssl_pending', 'suspended'}, 'backup': {'active', 'ssl_pending', 'suspended'}, 'credentials': {'active', 'ssl_pending'}, 'edit': {'active', 'ssl_pending', 'suspended'}, 'suspend': {'active', 'ssl_pending'},
          'resume': {'suspended'}, 'ssl': {'active', 'ssl_pending'}, 'delete': {'active', 'ssl_pending', 'suspended'}}


def operation_id(value):
    if type(value) is not int or value < 1:
        raise ValueError('Invalid operation ID.')
    return value


def decode_payload(value):
    if isinstance(value, str):
        if len(value) > 16384:
            raise ValueError('Operation payload too large.')
        value = json.loads(value)
    if not isinstance(value, dict) or set(value) != {'before', 'changes', 'confirmation'}:
        raise ValueError('Invalid operation payload.')
    if isinstance(value['changes'], list) and not value['changes']:
        value = dict(value, changes={})
    if not isinstance(value['changes'], dict):
        raise ValueError('Invalid management changes.')
    return value


def refuse_mounts(scopes, mountinfo):
    for line in mountinfo.splitlines():
        fields = line.split()
        if len(fields) < 6:
            raise ValueError('Cannot verify account mount boundaries.')
        mount = Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match.group(1), 8)), fields[4]))
        if any(mount == scope or scope in mount.parents for scope in scopes):
            raise ValueError('Account contains a mount; unmount and review it before deletion.')


def load_settings(agent):
    import importlib.util
    path = Path('/usr/local/libexec/asdesk-agent/account_settings.py')
    agent.trusted_chain(path)
    module_spec = importlib.util.spec_from_file_location('asdig_account_settings', str(path))
    module = importlib.util.module_from_spec(module_spec)
    module_spec.loader.exec_module(module)
    return module


class Manager:
    def __init__(self, agent, configuration, dns=None):
        self.agent = agent
        self.configuration = configuration
        self.dns = dns
        self.operation = None
        self.directory = None

    def row(self, account_id):
        operation_id(account_id)
        row = self.agent.fetch(account_id)
        extra = json.loads(self.agent.sql("SELECT JSON_OBJECT('contact_name',contact_name,'ssl_status',ssl_status,'hosting_package_id',hosting_package_id,'package_snapshot',package_snapshot) FROM hosting_accounts WHERE id="+str(account_id)))
        if isinstance(extra.get('package_snapshot'), str): extra['package_snapshot'] = json.loads(extra['package_snapshot'])
        from workspace_scope import workspace_extension
        workspace_policy = workspace_extension(self.agent)
        if workspace_policy:
            extra.update(workspace_policy.account_row_extra(self.agent, account_id))
        row.update(extra)
        return row

    def get(self, op_id):
        operation_id(op_id)
        fields = ('id', 'hosting_account_id', 'account_username', 'action', 'payload', 'status', 'requested_by', 'created_at')
        pairs = ','.join("'"+name+"',"+name for name in fields)
        raw = self.agent.sql('SELECT JSON_OBJECT('+pairs+') FROM account_operations WHERE id='+str(op_id))
        if not raw:
            raise ValueError('Operation not found.')
        operation = json.loads(raw)
        if operation_id(operation['id']) != op_id:
            raise ValueError('Operation ID changed.')
        operation_id(operation['hosting_account_id'])
        operation_id(operation['requested_by'])
        return operation

    def progress(self, stage):
        stage = getattr(self, 'restore_phase', None) or stage
        if stage not in {'validating', 'backup', 'php', 'website', 'verification', 'ssl', 'retiring', 'cleanup', 'complete', 'database', 'importing', 'database_check', 'mail_import', 'suspending', 'reactivating', 'resource_preflight', 'sql_access', 'mail_resources', 'final_verification'}:
            raise ValueError('Invalid operation stage.')
        self.agent.sql('UPDATE account_operations SET stage='+self.agent.sql_text(stage)+',updated_at=UTC_TIMESTAMP() WHERE id='+str(self.operation['id']))
        self.write_private(self.directory/'operation.json', {'operation_id': self.operation['id'], 'account_id': self.operation['hosting_account_id'], 'action': self.operation['action'], 'stage': stage})

    def write_private(self, path, value):
        self.agent.trusted_chain(path.parent)
        if path.exists() or path.is_symlink():
            self.agent.root_owned(path, True)
        temporary = path.parent/('.'+path.name+'-'+os.urandom(8).hex())
        self.agent.create_file(temporary, json.dumps(value, indent=2)+'\n', 0o600)
        os.replace(str(temporary), str(path))

    def directory_for(self, op_id):
        parent = self.agent.STATE/'operations'
        self.agent.trusted_chain(parent.parent)
        if not parent.exists(): parent.mkdir(mode=0o700)
        self.agent.root_owned(parent, True)
        directory = parent/str(operation_id(op_id))
        if directory.exists() or directory.is_symlink():
            raise ValueError('Root operation journal already exists; inspect it before retrying.')
        directory.mkdir(mode=0o700)
        return directory

    def trusted_account(self, row, allow_missing_website=False, changing_document_root=False, *, backup_only=False, preserve_client_protection=False):
        spec = self.agent.validate_spec(row, self.configuration)
        journal_path = self.agent.STATE/(str(spec.account_id)+'.json')
        self.agent.root_owned(journal_path, True)
        journal = json.loads(journal_path.read_text())
        if not self.agent.spec_matches(journal.get('spec'), spec) or journal.get('stage') not in {'active', 'ssl_pending', 'suspended'} or row['status'] != journal.get('stage'):
            raise ValueError('Account request differs from its trusted provisioning journal.')
        user = pwd.getpwnam(spec.username)
        if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != str(spec.home) or user.pw_shell != ('/bin/bash' if spec.ssh_enabled and journal['stage'] != 'suspended' else '/sbin/nologin'):
            raise ValueError('Account Linux identity differs from its managed identity.')
        self.agent.ssh_policy().verify(spec.username, spec.ssh_enabled and journal['stage'] != 'suspended')
        account_paths = {spec.home, spec.scope}
        if not changing_document_root:
            account_paths.add(Path(spec.document_root))
        for account_path in account_paths:
            missing_website = False
            for component in (account_path, *account_path.parents):
                try:
                    info = component.lstat()
                except FileNotFoundError:
                    if allow_missing_website and component == account_path == Path(spec.document_root) and account_path != spec.home and spec.home in account_path.parents:
                        missing_website = True
                        continue
                    raise
                if stat.S_ISLNK(info.st_mode):
                    raise ValueError('Symlinked account directory refused.')
            if missing_website:
                continue
            if account_path.stat().st_uid != user.pw_uid or not account_path.is_dir():
                raise ValueError('Account directory ownership changed: '+str(account_path)+' (expected uid '+str(user.pw_uid)+', actual uid '+str(account_path.stat().st_uid)+').')
        identity = {'uid': user.pw_uid, 'gid': user.pw_gid,
                    'home_device': spec.home.stat().st_dev, 'home_inode': spec.home.stat().st_ino}
        pinned_identity = journal.get('linux_identity')
        if pinned_identity is not None and pinned_identity != identity:
            raise ValueError('Pinned Linux identity changed.')
        tls = bool(journal.get('suspension', {}).get('tls')) if journal['stage'] == 'suspended' else journal['stage'] == 'active' and spec.ssl_requested
        if row['ssl_status'] == 'issued' and not tls:
            raise ValueError('Database SSL status differs from the trusted journal.')
        self.agent.root_owned(spec.site_file)
        pool = Path(str(spec.pool_file)+'.suspended') if journal['stage'] == 'suspended' else spec.pool_file
        self.agent.root_owned(pool)
        if not backup_only:
            expected = self.suspended_site(spec, tls) if journal['stage'] == 'suspended' else self.agent.render_nginx(spec, tls)
            actual = spec.site_file.read_text()
            protected = preserve_client_protection and actual == site_with_client_protection(expected, spec.document_root)
            if actual != expected and not protected:
                raise ValueError('Website configuration was customized; automatic changes are refused.')
            if pool.read_text() != self.agent.render_pool(spec):
                raise ValueError('PHP pool configuration was customized; automatic changes are refused.')
        if pinned_identity is None:
            journal['linux_identity'] = identity
            self.write_private(journal_path, journal)
        return spec, journal, user, tls

    def shared_resources(self, spec, *, allow_managed_domains=False):
        owned_sites = getattr(self, 'deletion_owned_sites', set()) if getattr(self, 'deletion_account_id', None) == spec.account_id else None
        if owned_sites is None and allow_managed_domains:
            owned_sites = self.managed_domain_site_files(spec)
        elif owned_sites is None and self.agent.sql('SELECT COUNT(*) FROM hosting_domains WHERE hosting_account_id='+str(spec.account_id)) != '0':
            raise ValueError('Registered subdomains or inventoried websites require domain-aware account management; automatic account-wide changes are refused.')
        output = self.agent.run(['/usr/sbin/nginx', '-T'])
        sections = re.split(r'^# configuration file (.+):\s*$', output, flags=re.M)
        if len(sections) < 3:
            raise ValueError('Cannot inspect loaded Nginx configuration ownership.')
        paths = {str(spec.home), str(spec.scope), spec.socket}
        conflicts = []
        for index in range(1, len(sections), 2):
            name, text = sections[index], sections[index+1]
            if name == str(spec.site_file) or name in (owned_sites or set()): continue
            if any(re.search(re.escape(path)+r'(?=[/;\s]|$)', text) for path in paths):
                conflicts.append(name)
        for version in ('83', '84', '85'):
            for pool in Path('/etc/opt/remi/php'+version+'/php-fpm.d').glob('*.conf'):
                if pool == spec.pool_file: continue
                if re.search(r'^\s*user\s*=\s*'+re.escape(spec.username)+r'\s*$', pool.read_text(errors='replace'), re.M):
                    conflicts.append(str(pool))
        if conflicts:
            raise ValueError('Additional websites or pools share this account: '+', '.join(conflicts))

    def managed_domain_site_files(self, spec):
        path = Path(__file__).with_name('domains.py')
        self.agent.trusted_chain(path)
        loader = importlib.util.spec_from_file_location('asdig_restore_domain_management', path)
        module = importlib.util.module_from_spec(loader)
        loader.loader.exec_module(module)
        domains = module.Domains(self.agent, self.configuration, self.dns, self)
        raw = self.agent.sql(
            "SELECT JSON_OBJECT('id',id,'hosting_account_id',hosting_account_id,'name',name,'kind',kind,'status',status,"
            "'document_root',document_root,'php_version',php_version,'ssl_requested',ssl_requested,'ssl_status',ssl_status,"
            "'created_by',created_by,'attempts',attempts,'stage',stage,'parent_domain',parent_domain) "
            'FROM hosting_domains WHERE hosting_account_id='+str(spec.account_id)
        )
        roots = [Path(spec.document_root)]
        owned_sites = set()
        for line in raw.splitlines():
            row = json.loads(line)
            if row['kind'] == 'alias' and row['status'] in ('active', 'ssl_pending'):
                continue
            if row['kind'] not in ('addon', 'subdomain') or row['status'] not in ('active', 'ssl_pending'):
                raise ValueError('Only active, managed websites can be included in an account restore.')
            plan, _ = domains.validate(row, actor=self.operation['requested_by'], restore_operation=self.operation['id'])
            state = domains.state/(str(row['id'])+'.json')
            self.agent.trusted_chain(state)
            self.agent.root_owned(state, True)
            journal = json.loads(state.read_text())
            tls = journal.get('stage') == 'active' and plan['ssl_requested']
            if journal.get('spec') != plan or journal.get('stage') not in ('active', 'http_ready'):
                raise ValueError('A registered website differs from its trusted domain journal.')
            site_file = domains.path(row['id'])
            self.agent.trusted_chain(site_file)
            self.agent.root_owned(site_file)
            if site_file.read_text() != module.render(plan, tls):
                raise ValueError('A registered website configuration was customized; restore is refused.')
            root = Path(plan['root'])
            if not root.is_relative_to(spec.home) or root == spec.home:
                raise ValueError('A registered website root is outside the account home.')
            current = spec.home
            for segment in root.relative_to(spec.home).parts:
                current = current/segment
                if current.is_symlink():
                    raise ValueError('A registered website root contains a symbolic link.')
            if any(root == existing or root in existing.parents or existing in root.parents for existing in roots):
                raise ValueError('Registered website roots overlap; account restore is refused.')
            roots.append(root)
            owned_sites.add(str(site_file))
        return owned_sites

    def backup_configs(self, spec):
        paths = [spec.site_file, spec.pool_file, Path(str(spec.pool_file)+'.suspended')]
        for name, path in zip(('nginx.conf', 'php.conf', 'php.suspended.conf'), paths):
            if path.exists():
                self.agent.root_owned(path)
                self.agent.create_file(self.directory/name, path.read_text(), 0o600)

    def replace(self, path, text):
        self.agent.trusted_chain(path.parent)
        if path.exists() or path.is_symlink(): self.agent.root_owned(path)
        temporary = path.parent/('.asdig-'+os.urandom(8).hex())
        self.agent.create_file(temporary, text, 0o640)
        os.replace(str(temporary), str(path))
        self.agent.run(['/usr/sbin/restorecon', str(path)])

    def reload(self, versions):
        self.agent.run(['/usr/sbin/nginx', '-t'])
        for version in sorted(set(versions)):
            self.agent.run(['/opt/remi/php'+version.replace('.', '')+'/root/usr/sbin/php-fpm', '-t'])
        for version in sorted(set(versions)):
            self.agent.run(['/usr/bin/systemctl', 'reload', 'php'+version.replace('.', '')+'-php-fpm'])
        self.agent.run(['/usr/bin/systemctl', 'reload', 'nginx'])

    def suspended_site(self, spec, tls):
        server = '''server {
    listen 80;
    server_name DOMAIN;
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/asdesk-acme;
        default_type text/plain;
        try_files $uri =404;
    }
    location / { default_type text/plain; return 503 "Account suspended.\\n"; }
}
'''.replace('DOMAIN', spec.domain)
        if tls:
            server += '''server {
    listen 443 ssl;
    server_name DOMAIN;
    ssl_certificate /etc/letsencrypt/live/asdig-USER/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/asdig-USER/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    location / { default_type text/plain; return 503 "Account suspended.\\n"; }
}
'''.replace('DOMAIN', spec.domain).replace('USER', spec.username)
        if self.agent.site_logs_enabled(spec.site_file, 'account', spec.account_id, spec.domain):
            server = self.agent.add_site_logs(server, 'account', spec.account_id, spec.domain)
        return self.agent.dedicated_listeners(server, target=self.agent.dedicated_ipv4(spec.account_id))

    def verify(self, spec, tls):
        user = pwd.getpwnam(spec.username)
        descriptor = os.open(spec.document_root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        if os.fstat(descriptor).st_uid != user.pw_uid:
            os.close(descriptor)
            raise ValueError('Website directory ownership changed.')
        probe = 'asdig-operation-'+os.urandom(16).hex()+'.php'
        try:
            fd = os.open(probe, os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_WRONLY, 0o640, dir_fd=descriptor)
            with os.fdopen(fd, 'w') as stream:
                stream.write(self.agent.health_source(probe)); stream.flush()
                os.fchown(stream.fileno(), user.pw_uid, user.pw_gid)
                self.agent.run(['/usr/bin/setfacl', '-m', 'u:nginx:r--', '/proc/'+str(os.getpid())+'/fd/'+str(stream.fileno())])
            deadline = time.monotonic()+20
            last = 'PHP pool not ready.'
            while True:
                try:
                    port = '443' if tls else '80'
                    url = ('https://' if tls else 'http://')+spec.domain+'/'+probe
                    raw = self.agent.run(['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '3', '--resolve', spec.domain+':'+port+':127.0.0.1', url], 5)
                    result = json.loads(raw)
                    if not isinstance(result, dict) or result.get('marker') != probe:
                        raise self.agent.Refused('Website is not serving the expected probe yet.')
                    if type(result.get('pid')) is not int or result['pid'] < 1:
                        raise self.agent.HealthIdentityError('PHP process identity mismatch.')
                    process = Path('/proc/'+str(int(result['pid']))+'/status').read_text()
                    match = re.search(r'^Uid:\s+(\d+)\s+(\d+)', process, re.M)
                    if not match or int(match.group(1)) != user.pw_uid or int(match.group(2)) != user.pw_uid:
                        raise self.agent.HealthIdentityError('PHP effective UID mismatch.')
                    if result.get('php') != spec.php:
                        raise self.agent.Refused('Waiting for the selected PHP version after reload.')
                    self.agent.verify_php_ini(spec, result)
                    self.agent.verify_open_files(result['pid'], spec.open_files)
                    return
                except self.agent.HealthIdentityError:
                    raise
                except (ValueError, OSError, self.agent.Refused) as error:
                    last = str(error)
                    if time.monotonic() >= deadline: raise ValueError(last)
                    time.sleep(.5)
        finally:
            try: os.unlink(probe, dir_fd=descriptor)
            except FileNotFoundError: pass
            os.close(descriptor)

    def verify_suspended(self, spec, tls):
        deadline = time.monotonic()+20
        port = '443' if tls else '80'
        url = ('https://' if tls else 'http://')+spec.domain+'/'
        while True:
            try:
                result = self.agent.run(['/usr/bin/curl', '--silent', '--show-error', '--noproxy', '*', '--max-time', '3', '--resolve', spec.domain+':'+port+':127.0.0.1', '--write-out', '\n%{http_code}', url], 5)
                body, separator, status = result.rpartition('\n')
                if separator and status == '503' and body.strip() == 'Account suspended.': return
            except self.agent.Refused:
                pass
            if time.monotonic() >= deadline:
                raise ValueError('Website did not confirm the suspended response after reload.')
            time.sleep(.5)

    def edit(self, row, spec, journal, tls, changes):
        return load_settings(self.agent).edit(self, row, spec, journal, tls, changes)

    def suspend(self, row, spec, journal, tls):
        self.shared_resources(spec)
        disabled = Path(str(spec.pool_file)+'.suspended')
        if disabled.exists() or disabled.is_symlink(): raise ValueError('Suspended pool path already exists.')
        self.progress('website')
        try:
            self.replace(spec.site_file, self.suspended_site(spec, tls))
            os.replace(str(spec.pool_file), str(disabled))
            self.reload([spec.php])
            self.verify_suspended(spec, tls)
            self.agent.ssh_policy().apply(spec.username, False)
        except Exception:
            if disabled.exists(): os.replace(str(disabled), str(spec.pool_file))
            self.replace(spec.site_file, self.agent.render_nginx(spec, tls))
            self.reload([spec.php]); raise
        journal['suspension'] = {'tls': tls, 'previous_stage': journal['stage']}
        journal['stage'] = 'suspended'
        self.agent.save_state(spec.account_id, journal)
        self.agent.update(spec.account_id, 'suspended', row['ssl_status'])
        return 'Account suspended. Files, DNS, certificates and databases were preserved.'

    def resume(self, row, spec, journal, tls):
        self.shared_resources(spec)
        disabled = Path(str(spec.pool_file)+'.suspended')
        if spec.pool_file.exists() or spec.pool_file.is_symlink(): raise ValueError('An active pool already exists.')
        try:
            self.progress('website')
            os.replace(str(disabled), str(spec.pool_file))
            self.replace(spec.site_file, self.agent.render_nginx(spec, tls))
            self.reload([spec.php])
            self.progress('verification'); self.verify(spec, tls)
            self.agent.ssh_policy().apply(spec.username, spec.ssh_enabled)
        except Exception:
            if spec.pool_file.exists(): os.replace(str(spec.pool_file), str(disabled))
            self.replace(spec.site_file, self.suspended_site(spec, tls))
            self.reload([spec.php]); raise
        journal['stage'] = journal['suspension']['previous_stage']
        journal.pop('suspension')
        self.agent.save_state(spec.account_id, journal)
        self.agent.update(spec.account_id, journal['stage'], row['ssl_status'])
        return 'Account reactivated and PHP identity verified.'

    def delete_plan(self, spec, user):
        for domain in self.configuration['protected_domains']:
            if spec.domain == domain or domain.endswith('.'+spec.domain):
                raise ValueError('Account domain contains a protected panel/server hostname; deletion is refused.')
        group = grp.getgrnam(spec.username)
        if group.gr_gid != user.pw_gid or any(member != spec.username for member in group.gr_mem) or any(member.pw_name != spec.username and member.pw_gid == user.pw_gid for member in pwd.getpwall()):
            raise ValueError('Linux group is shared or changed; deletion is refused.')
        self.shared_resources(spec)
        if Path('/var/spool/cron/'+spec.username).exists():
            raise ValueError('Account has a crontab. Review scheduled jobs before deletion.')
        cron_files = [Path('/etc/crontab'), *Path('/etc/cron.d').glob('*')]
        for cron in cron_files:
            if not cron.is_file(): continue
            for line in cron.read_text(errors='replace').splitlines():
                fields = line.strip().split()
                if not fields or fields[0].startswith('#'): continue
                if (len(fields) >= 7 and fields[5] == spec.username) or (len(fields) >= 3 and fields[0].startswith('@') and fields[1] == spec.username):
                    raise ValueError('A system cron job uses this account. Review it before deletion.')
        for unit in Path('/etc/systemd/system').glob('*.service'):
            if unit.is_file() and re.search(r'^\s*User\s*=\s*'+re.escape(spec.username)+r'\s*$', unit.read_text(errors='replace'), re.M):
                raise ValueError('An additional systemd service uses this account.')
        scopes = sorted({spec.home, spec.scope}, key=lambda p: len(str(p)))
        scopes = [path for path in scopes if not any(path != other and other in path.parents for other in scopes)]
        refuse_mounts(scopes, Path('/proc/self/mountinfo').read_text())
        for scope in scopes:
            device = scope.stat().st_dev
            for root, dirs, files in os.walk(str(scope), followlinks=False):
                for name in dirs+files:
                    item = Path(root)/name
                    if item.lstat().st_dev != device:
                        raise ValueError('Account contains a mount or cross-device entry; deletion is refused.')
        return scopes

    def user_processes(self, uid):
        result = []
        for entry in Path('/proc').iterdir():
            if not entry.name.isdigit(): continue
            try:
                match = re.search(r'^Uid:\s+(\d+)\s+(\d+)', (entry/'status').read_text(), re.M)
                if match and int(match.group(2)) == uid: result.append(int(entry.name))
            except (FileNotFoundError, ProcessLookupError, PermissionError): pass
        return result

    def delete(self, row, spec, journal, user, tls, confirmation, cleanup=None):
        if confirmation != spec.username:
            raise ValueError('Deletion confirmation must exactly match the Linux username.')
        scopes = self.delete_plan(spec, user)
        was_suspended = row['status'] == 'suspended'
        if not was_suspended: self.suspend(row, spec, journal, tls)
        # All failures before userdel restore the original files and service state.
        moved = []
        try:
            self.progress('verification')
            deadline = time.monotonic()+30
            while self.user_processes(user.pw_uid):
                if time.monotonic() >= deadline:
                    raise ValueError('Account processes are still running. Suspend and inspect them before deleting.')
                time.sleep(.5)
            self.progress('backup')
            if cleanup:
                cleanup.backup(journal)
            else:
                self.backup_legacy_delete_files(scopes)
            backup_archive_module = Path(__file__).with_name('account_backup_archive.py')
            self.agent.trusted_chain(backup_archive_module)
            backup_archive_spec = importlib.util.spec_from_file_location('asdig_retired_account_backups', backup_archive_module)
            backup_archive = importlib.util.module_from_spec(backup_archive_spec)
            backup_archive_spec.loader.exec_module(backup_archive)
            backup_archive.retire_account(self.agent, spec.account_id, spec.username)
            if cleanup:
                cleanup.verify_retained_backup(backup_archive)
                cleanup.remove_sql()
                cleanup.remove_mail()
                cleanup.retire_sites()
            self.progress('retiring')
            for scope in scopes:
                retired = Path(tempfile.mkdtemp(prefix='.asdig-retired-', dir=str(scope.parent)))
                os.chmod(str(retired), 0o700)
                destination = retired/'data'
                os.rename(str(scope), str(destination))
                moved.append((scope, destination, retired))
            self.agent.run(['/usr/sbin/userdel', spec.username])
        except Exception:
            for original, destination, parent in reversed(moved):
                os.rename(str(destination), str(original)); parent.rmdir()
            if cleanup:
                cleanup.restore_sites()
            if not was_suspended and not (cleanup and cleanup.destructive_started):
                self.resume(dict(row, status='suspended'), spec, journal, tls)
            raise
        # The account's private file archive is complete before destructive cleanup.
        self.progress('cleanup')
        warnings = cleanup.warnings if cleanup else []
        try:
            group = grp.getgrnam(spec.username)
        except KeyError:
            group = None
        if group is not None:
            if group.gr_gid == user.pw_gid and not group.gr_mem and not any(member.pw_gid == user.pw_gid for member in pwd.getpwall()):
                try: self.agent.run(['/usr/sbin/groupdel', spec.username])
                except Exception: warnings.append('The retired Linux group needs administrator cleanup.')
            else:
                warnings.append('The Linux group was retained because it is now shared or changed.')
        for original, destination, parent in moved:
            try:
                shutil.rmtree(str(destination)); parent.rmdir()
            except OSError:
                warnings.append('Some retired files remain in a root-private quarantine directory.')
        disabled = Path(str(spec.pool_file)+'.suspended')
        if disabled.exists(): disabled.unlink()
        spec.site_file.unlink()
        self.reload([spec.php])
        if cleanup:
            cleanup.finish_metadata()
        try: warnings.extend(self.cleanup_dns(spec))
        except Exception as error:
            print('Retained DNS after cleanup error: '+str(error), flush=True)
            warnings.append('DNS cleanup needs administrator review; records were retained where possible.')
        try: warnings.extend(self.cleanup_certificate(spec, tls))
        except Exception as error:
            print('Retained certificate after cleanup error: '+str(error), flush=True)
            warnings.append('Certificate cleanup needs administrator review.')
        if not cleanup:
            warnings.append('SQL databases and mail were retained.')
        self.write_private(self.directory/'retired-account.json', journal)
        (self.agent.STATE/(str(spec.account_id)+'.json')).unlink()
        message = ('Account deleted. The verified recovery backup was retained.' if cleanup
                   else 'Account deleted. A private website-files backup is stored on the server.')
        if warnings:
            message += ' ' + ' '.join(warnings)
        if cleanup:
            self.write_private(self.directory/'account-delete-complete.json', {
                'account_id': spec.account_id, 'username': spec.username, 'backup_id': cleanup.backup_id, 'message': message,
            })
        self.agent.sql('DELETE FROM hosting_accounts WHERE id='+str(spec.account_id))
        return message

    def backup_legacy_delete_files(self, scopes):
        archive = self.directory/'account-files.tar.gz'
        self.agent.run(['/usr/bin/tar', '--one-file-system', '-czf', str(archive), '--', *map(str, scopes)], 1800)
        os.chmod(str(archive), 0o600)
        self.agent.run(['/usr/bin/gzip', '-t', str(archive)], 300)

    def dns_receipt_path(self, spec):
        parent = self.agent.STATE/'dns-ownership'
        self.agent.trusted_chain(parent.parent)
        if not parent.exists(): parent.mkdir(mode=0o700)
        self.agent.root_owned(parent, True)
        return parent/(str(spec.account_id)+'.json')

    def prepare_dns(self, spec, dns):
        path = self.dns_receipt_path(spec)
        if path.exists():
            self.agent.root_owned(path, True)
            receipt = json.loads(path.read_text())
            if receipt.get('domain') != spec.domain or receipt.get('ip') != self.configuration['server_ip']:
                raise ValueError('DNS ownership receipt differs from the request.')
            return receipt
        parents = [name for name in dns.zones if spec.domain == name]
        zone = max(parents, key=len) if parents else spec.domain
        zone_path = Path(dns.zones[zone]) if parents else Path('/var/named/asdig-'+zone+'.db')
        existing = False
        if parents:
            dns_module = sys.modules[type(dns).__module__]
            dns_module.zone_chain(self.agent, zone_path)
            with tempfile.TemporaryDirectory(dir=str(self.agent.STATE)) as temporary:
                canonical = Path(temporary)/'before.zone'
                self.agent.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(canonical), zone, str(zone_path)])
                existing = any(owner == spec.domain+'.' and kind == 'A' for owner, kind, values in dns_module.records(canonical.read_text()))
        return {'account_id': spec.account_id, 'domain': spec.domain, 'ip': self.configuration['server_ip'],
                'zone': zone, 'path': str(zone_path), 'created_zone': not parents,
                'created_address': not existing, 'committed': False}

    def commit_dns(self, spec, receipt):
        receipt = dict(receipt, committed=True)
        if receipt.get('created_zone') and 'records' not in receipt:
            dns_module = sys.modules[type(self.dns).__module__]
            with tempfile.TemporaryDirectory(dir=str(self.agent.STATE)) as temporary:
                canonical = Path(temporary)/'after.zone'
                self.agent.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(canonical), receipt['zone'], receipt['path']])
                receipt['records'] = sorted([[owner, kind, values] for owner, kind, values in dns_module.records(canonical.read_text()) if kind != 'SOA'])
        self.write_private(self.dns_receipt_path(spec), receipt)

    def cleanup_dns(self, spec):
        if self.dns is None:
            return ['DNS was retained because the DNS manager is unavailable.']
        path = self.dns_receipt_path(spec)
        if not path.exists():
            return ['DNS records were retained because exclusive ownership was not recorded.']
        self.agent.root_owned(path, True)
        receipt = json.loads(path.read_text())
        zone = receipt.get('zone')
        if receipt.get('account_id') != spec.account_id or receipt.get('domain') != spec.domain or receipt.get('ip') != self.configuration['server_ip'] or receipt.get('committed') is not True:
            return ['DNS ownership receipt did not match; DNS was retained.']
        if zone not in self.dns.zones or self.dns.zones[zone] != receipt.get('path'):
            return ['DNS zone mapping changed; DNS was retained.']
        zone_path = Path(receipt['path'])
        dns_module = sys.modules[type(self.dns).__module__]
        dns_module.zone_chain(self.agent, zone_path)
        if Path(str(zone_path)+'.jnl').exists(): return ['Dynamic DNS zone was retained.']
        with tempfile.TemporaryDirectory(dir=str(self.agent.STATE)) as temporary:
            canonical = Path(temporary)/'zone'
            self.agent.run(['/usr/sbin/named-checkzone', '-D', '-s', 'full', '-o', str(canonical), zone, str(zone_path)])
            text = canonical.read_text()
            records = dns_module.records(text)
            if any(kind in {'RRSIG', 'DNSKEY', 'NSEC', 'NSEC3'} for owner, kind, values in records):
                return ['Signed DNS zone was retained.']
            if receipt.get('created_zone'):
                expected_path = '/var/named/asdig-' + zone + '.db'
                if str(zone_path) != expected_path or zone != spec.domain or zone in self.dns.config['managed_zones']:
                    return ['DNS zone was retained because it is not an exclusively generated account zone.']
                suffix = '.' + zone
                protected = [*self.configuration.get('protected_domains', []), *self.dns.config['nameservers']]
                if any(name.lower().rstrip('.') == zone or name.lower().rstrip('.').endswith(suffix) for name in protected):
                    return ['DNS zone contains a protected name and was retained.']
                loaded = [line.split() for line in self.agent.run(['/usr/sbin/named-checkconf', '-l']).splitlines() if line.split()]
                matching = [parts for parts in loaded if parts[0].lower().rstrip('.') == zone]
                if len(matching) != 1 or matching[0][1:] != ['IN', '_default', 'master'] or any(
                    parts[0].lower().rstrip('.').endswith(suffix) for parts in loaded
                ):
                    return ['DNS zone has a child zone or a nonstandard BIND configuration and was retained.']
                domain = '0x' + zone.encode('ascii').hex()
                child = '0x' + ('%' + suffix).encode('ascii').hex()
                for table, column, condition in (
                    ('hosting_accounts', 'primary_domain', ' AND id<>' + str(spec.account_id)),
                    ('hosting_domains', 'name', ''),
                    ('domain_operations', 'domain_name', " AND status IN ('queued','running')"),
                    ('mail_resources', "SUBSTRING_INDEX(name,'@',-1)", " AND present=1 AND kind IN ('domain','mailbox','alias')"),
                ):
                    if self.agent.sql(f'SELECT COUNT(*) FROM {table} WHERE (CAST(LOWER({column}) AS BINARY)={domain}'
                                      f' OR CAST(LOWER({column}) AS BINARY) LIKE {child})' + condition) != '0':
                        return ['DNS zone is still used by another account, hosted domain, or mail resource and was retained.']
                self.agent.root_owned(dns_module.INCLUDE)
                previous = dns_module.INCLUDE.read_text()
                entry = 'zone "' + zone + '" IN { type master; file "' + str(zone_path) + '"; allow-update { none; }; notify no; };'
                if previous.splitlines().count(entry) != 1 or Path(str(zone_path) + '.signed').exists():
                    return ['DNS include changed or the zone is signed; the zone was retained.']
                self.dns.backup([dns_module.INCLUDE, zone_path])
                self.agent.create_file(self.directory/'retired.zone', zone_path.read_text(), 0o600)
                try:
                    updated = ''.join(line for line in previous.splitlines(keepends=True) if line.rstrip('\r\n') != entry)
                    self.dns.atomic(dns_module.INCLUDE, updated)
                    self.agent.run(['/usr/sbin/named-checkconf', '-z'])
                    self.agent.run(['/usr/sbin/rndc', 'reconfig'])
                    zone_path.unlink()
                except Exception:
                    self.dns.atomic(dns_module.INCLUDE, previous)
                    self.agent.run(['/usr/sbin/rndc', 'reconfig'])
                    raise
                self.dns.zones.pop(zone, None)
                nameservers = [values[0] for owner, kind, values in receipt.get('records', [])
                               if owner == zone + '.' and kind == 'NS']
                self.dns.cleanup_account_parent(spec.domain, receipt['ip'], nameservers or None)
                self.agent.sql("UPDATE dns_zones SET editable=0,revision=NULL,records='[]',message='Zone deleted from this server.',"
                               'checked_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE CAST(name AS BINARY)=' + domain)
                self.write_private(self.directory/'retired-dns-ownership.json', receipt)
                path.unlink()
                return ['Account-owned DNS zone deleted. A private zone backup was saved.']
            elif receipt.get('created_address'):
                addresses = [values[0] for owner, kind, values in records if owner == spec.domain+'.' and kind == 'A']
                if addresses != [receipt['ip']]: return ['DNS address changed; record was retained.']
                lines = []
                for line in text.splitlines():
                    fields = line.split()
                    if len(fields) >= 5 and fields[0] == spec.domain+'.' and fields[2:4] == ['IN', 'A']:
                        continue
                    lines.append(line)
                updated = '\n'.join(lines)+'\n'
                serial = re.search(r'(\bIN\s+SOA\s+\S+\s+\S+\s+\(?\s*)(\d+)', updated)
                if not serial: raise ValueError('DNS serial not found.')
                updated = updated[:serial.start(2)]+str((int(serial.group(2))+1) % 2**32)+updated[serial.end(2):]
                candidate = Path(temporary)/'candidate'
                candidate.write_text(updated)
                self.agent.run(['/usr/sbin/named-checkzone', zone, str(candidate)])
                previous = zone_path.read_text()
                self.dns.backup([zone_path])
                try:
                    self.dns.atomic(zone_path, updated)
                    self.agent.run(['/usr/sbin/named-checkconf', '-z'])
                    self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                except Exception:
                    self.dns.atomic(zone_path, previous)
                    self.agent.run(['/usr/sbin/rndc', 'reload', zone])
                    raise
            else:
                return ['Pre-existing DNS records were retained.']
        self.write_private(self.directory/'retired-dns-ownership.json', receipt)
        path.unlink()
        return []

    def cleanup_certificate(self, spec, tls):
        directory = Path('/etc/letsencrypt/live/asdig-'+spec.username)
        if not tls:
            return ['Pending certificate files were retained for review.'] if directory.exists() else []
        service_registry = self.agent.STATE / 'service-ssl' / 'registry.json'
        if service_registry.exists():
            try:
                self.agent.trusted_chain(service_registry)
                self.agent.root_owned(service_registry, True)
                services = json.loads(service_registry.read_text())
                if services.get('version') != 1 or not isinstance(services.get('targets'), dict):
                    return ['Service SSL registry requires review; certificate was retained.']
                if any(entry.get('source') == str(directory) for entry in services['targets'].values()):
                    return ['Certificate is registered for service SSL renewal and was retained.']
            except Exception:
                return ['Service SSL ownership could not be checked; certificate was retained.']
        text = self.agent.run(['/usr/sbin/nginx', '-T'])
        if str(directory) in text: return ['Certificate is referenced by another website and was retained.']
        other_configs = [Path('/etc/exim.conf'), Path('/etc/exim/exim.conf'), Path('/etc/proftpd.conf'), Path('/etc/vsftpd/vsftpd.conf')]
        for parent, pattern in ((Path('/etc/postfix'), '*.cf'), (Path('/etc/dovecot'), '*.conf')):
            if parent.is_dir(): other_configs.extend(parent.rglob(pattern))
        for config in other_configs:
            if config.is_file() and str(directory) in config.read_text(errors='replace'):
                return ['Certificate is referenced by another service and was retained.']
        if not directory.exists(): return ['Certificate files are missing; renewal configuration requires review.']
        self.agent.trusted_chain(directory)
        certificate = (directory/'fullchain.pem').resolve(strict=True)
        archive = Path('/etc/letsencrypt/archive/asdig-'+spec.username)
        if certificate.parent != archive: return ['Certificate archive mapping changed; certificate was retained.']
        self.agent.trusted_chain(certificate)
        names = self.agent.run(['/usr/bin/openssl', 'x509', '-in', str(certificate), '-noout', '-ext', 'subjectAltName'])
        if re.findall(r'DNS:([^,\s]+)', names) != [spec.domain] or any(kind in names for kind in ('IP Address:', 'URI:', 'email:')):
            return ['Certificate covers additional names and was retained.']
        self.agent.run(['/usr/bin/tar', '-czf', str(self.directory/'certificate-backup.tar.gz'), '--', str(directory), str(archive), '/etc/letsencrypt/renewal/asdig-'+spec.username+'.conf'], 120)
        self.agent.run(['/usr/bin/certbot', 'delete', '--cert-name', 'asdig-'+spec.username, '--non-interactive'], 120)
        return []

    def validate(self, operation):
        action = operation['action']
        if action not in ACTIONS:
            raise ValueError('Unknown management action.')
        # ASDIG REMAINING CLIENT FILE TOOLS V1
        from client_file_tools import assert_unlocked
        if action not in {'backup','restore_review','ownership_review'}:
            assert_unlocked(operation['hosting_account_id'])
        payload = decode_payload(operation['payload'])
        actor = operation_id(operation['requested_by'])
        administrator = self.agent.sql('SELECT COUNT(*) FROM users WHERE id='+str(actor)+' AND is_admin=1 AND is_active=1') == '1'
        # ASDIG CLIENT MANAGEMENT V1
        from client_management import validate_backup_client
        client_data_action = validate_backup_client(self.agent, operation) if not administrator else False
        from workspace_scope import workspace_extension
        workspace_policy = workspace_extension(self.agent)
        delegation = workspace_policy.validate_management_request(
            self, operation, action, payload, actor, administrator, client_data_action,
        ) if workspace_policy else {
            'client_data_action': client_data_action,
            'delegated_ssl': False,
            'delegated_ip': False,
            'delegated_contact': False,
            'delegated_package': False,
        }
        if not administrator and not delegation['client_data_action']:
            raise ValueError('Requesting user is no longer active or authorized.')
        if action == 'backup':
            changes = payload['changes']
            if changes and (not administrator or set(changes) != {'scheduled'} or changes['scheduled'] is not True):
                raise ValueError('Unexpected backup scheduling metadata.')
            if administrator:
                operation['backup_storage_class'] = 'user_scheduled' if changes.get('scheduled') is True else 'admin_manual'
            else:
                operation['backup_storage_class'] = 'user_manual'
        owned_delete = action == 'delete' and payload['changes'] == load_account_deletion(self.agent).SCOPE
        if action == 'delete':
            sql_registry = self.agent.STATE / 'sql-manager' / 'registry.json'
            if sql_registry.exists():
                self.agent.trusted_chain(sql_registry.parent)
                self.agent.root_owned(sql_registry, True)
                sql_resources = json.loads(sql_registry.read_text())
                if sql_resources.get('version') != 1 or not isinstance(sql_resources.get('databases'), dict) or not isinstance(sql_resources.get('users'), dict):
                    raise ValueError('SQL resource registry requires administrator review.')
                if not owned_delete and any(resource.get('owner') == operation['hosting_account_id'] for group in ('databases', 'users') for resource in sql_resources[group].values()):
                    raise ValueError('Managed SQL resources remain. Remove their access, databases and SQL users before deleting this hosting account.')
            if self.agent.sql("SELECT COUNT(*) FROM sql_operations WHERE hosting_account_id="+str(operation['hosting_account_id'])+" AND status IN ('queued','running')") != '0':
                raise ValueError('A SQL operation is pending for this hosting account.')
        if action == 'delete':
            mail_registry = self.agent.STATE / 'mail-manager' / 'registry.json'
            if mail_registry.exists():
                self.agent.trusted_chain(mail_registry.parent)
                self.agent.root_owned(mail_registry, True)
                mail_resources = json.loads(mail_registry.read_text())
                if mail_resources.get('version') != 1 or any(not isinstance(mail_resources.get(key), dict) for key in ('domains', 'mailboxes', 'aliases')):
                    raise ValueError('Mail registry requires administrator review.')
                if not owned_delete and any(resource.get('owner') == operation['hosting_account_id'] for group in ('domains', 'mailboxes', 'aliases') for resource in mail_resources[group].values()):
                    raise ValueError('Managed mail resources remain. Remove mailboxes, aliases and mail domains in Email before deleting this hosting account.')
            if self.agent.sql("SELECT COUNT(*) FROM mail_operations WHERE hosting_account_id="+str(operation['hosting_account_id'])+" AND status IN ('queued','running')") != '0':
                raise ValueError('A mail operation is pending for this hosting account.')
        row = self.row(operation['hosting_account_id'])
        if not administrator and action == 'credentials':
            changes = payload['changes']
            if changes.get('ssh_enabled') != bool(row['ssh_enabled']) or not changes.get('password_hash'):
                raise ValueError('Delegated password resets must preserve SSH access.')
        if workspace_policy:
            workspace_policy.validate_management_changes(
                self, operation, action, payload, row, administrator, delegation,
            )
        if row['status'] not in STATES[action]:
            raise ValueError('Account is busy or its state does not permit this action.')
        expected = self.agent.validate_spec(payload['before'], self.configuration)
        current = self.agent.validate_spec(row, self.configuration)
        if expected != current or payload['before'].get('status') != row['status'] or payload['before'].get('contact_name') != row['contact_name'] or operation['account_username'] != current.username:
            raise ValueError('Account changed after this operation was requested.')
        for key in ('hosting_package_id', 'package_snapshot'):
            if payload['before'].get(key) != row.get(key):
                raise ValueError('Account changed after this operation was requested.')
        if workspace_policy and not workspace_policy.account_owner_unchanged(payload['before'], row):
            raise ValueError('Account changed after this operation was requested.')
        if action not in {'dedicated_ip', 'backup', 'edit', 'credentials', 'restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components', 'ownership_review', 'repair_ownership'} and payload['changes'] != {} and not owned_delete:
            raise ValueError('Unexpected management changes.')
        changing_document_root = (
            action == 'edit' and 'document_root' in payload['changes']
            and payload['changes']['document_root'] != row['document_root']
        )
        spec, journal, user, tls = self.trusted_account(row, allow_missing_website=action in {'restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components', 'suspend'}, changing_document_root=changing_document_root, backup_only=action == 'backup')
        ownership_changing = workspace_policy and workspace_policy.ownership_changing(action, payload, row)
        if (action == 'delete' or ownership_changing) and self.agent.dedicated_ipv4(spec.account_id):
            raise ValueError('Return the account to the shared IP before changing ownership or deleting it.')
        if action == 'delete' and not owned_delete: self.delete_plan(spec, user)
        return payload, row, spec, journal, user, tls

    def public_error(self, error):
        text = str(error)
        messages = {
            'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated. Reason: Active account processes detected': 'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated. Reason: Active account processes detected, such as an SSH session or background job. Exit the account SSH session and stop its background jobs, then retry restoration.',
            'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated. Reason: Account process check could not': 'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated. Reason: Account process check could not be completed. Ask the administrator to inspect the private restore journal before retrying.',
            'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated. Close active SSH sessions': 'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated. Close active SSH sessions and stop account jobs before retrying.',
            'Restore cancelled before file replacement.': 'Restore cancelled before file replacement. No backup files were restored. Account automatically reactivated.',
            'Database already exists': 'The destination database already exists. Choose a different suffix.',
            'The hosting package database limit': 'The hosting package database limit has been reached.',
            'Choose an existing active mailbox': 'Choose an existing active mailbox managed by this hosting account.',
            'Mailbox restore stopped': 'Mailbox recovery stopped. Check the recovery folder and private operation journal before retrying.',
            'Database restore stopped': 'Database restore stopped. Inspect the private database restore journal before retrying.',
            'Insufficient staging space': 'There is insufficient staging space for this SQL dump.',
            'This SQL dump does not have': 'This dump has an unsupported database header. Review it before importing.',
            'Restore stopped. The account is suspended.': 'Restore stopped. The account is suspended. Inspect the private restore journal before retrying or reactivating.',
            'Restore stopped. Automatic suspension': 'Restore stopped. Automatic suspension needs administrator review; inspect the private restore journal.',
            'Account directory ownership changed': 'Account directory ownership needs administrator review before this operation can continue.',
            'Managed mail resources remain.': 'Remove mailboxes, aliases and mail domains in Email before deleting this account.',
            'A mail operation is pending': 'Wait for the pending mail operation before deleting this account.',
            'Managed SQL resources remain.': 'Remove database access, managed databases and SQL users in MySQL Manager before deleting this account.',
            'A SQL operation is pending': 'Wait for the pending SQL operation to finish before deleting this account.',
            'Additional websites': 'This account shares additional websites or PHP pools. Separate those resources before changing PHP, suspending, or deleting it.',
            'Account domain contains': 'Deletion is blocked because this domain contains a protected panel or server hostname.',
            'Account has a crontab': 'Deletion is blocked because the account has scheduled jobs. Review them first.',
            'A system cron job': 'Deletion is blocked because a system cron job uses this account.',
            'An additional systemd service': 'Deletion is blocked because another service uses this account.',
            'Account contains a mount': 'Deletion is blocked because account files cross a filesystem boundary.',
            'Account processes are still running': 'Deletion stopped because account processes are still running. Suspend and inspect them before retrying.',
            'Website configuration was customized': 'The website configuration was customized. Automatic changes were refused to preserve it.',
            'PHP pool configuration was customized': 'The PHP pool was customized. Automatic changes were refused to preserve it.',
            'Account changed after': 'The account changed after the request was queued. Review its current settings before retrying.',
            'Requesting administrator': 'The administrator who requested this operation is no longer active or authorized.',
            'Package changed after': 'The package changed while this edit was queued. Open Edit Account and select it again.',
            'Managed SSH policy': 'The SSH policy was customized. Ask the server administrator to inspect it.',
            'Target PHP pool or socket': 'The target PHP pool or socket already exists. An administrator must inspect it before switching PHP.',
        }
        for prefix, message in messages.items():
            if text.startswith(prefix): return message
        return 'Operation stopped. The administrator should inspect the root-only operation journal before retrying.'

    def fix_website_permissions(self, spec, user, action, changes):
        helper = Path(__file__).with_name('fix_website_permissions.py')
        self.agent.trusted_chain(helper)
        rows = self.agent.sql(
            "SELECT JSON_QUOTE(document_root) FROM hosting_domains WHERE hosting_account_id="
            + str(spec.account_id) + " AND kind IN ('addon','subdomain')"
            + " AND status IN ('active','dns_pending','ssl_pending','suspended')"
        )
        documents = [Path(spec.document_root), *(Path(json.loads(row)) for row in rows.splitlines())]
        roots = set()
        for document in documents:
            relative = document.relative_to(spec.scope)
            if not relative.parts or any(part in ('..', '.') for part in relative.parts):
                raise ValueError('A separate website directory is required.')
            roots.add(relative.as_posix())
        roots = sorted(roots)
        self.agent.trusted_chain(spec.scope.parent)
        flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
        fd = os.open(spec.scope, flags)
        try:
            info = os.fstat(fd)
            if user.pw_uid < 1000 or user.pw_gid < 1000 or (info.st_uid, info.st_gid) != (user.pw_uid, user.pw_gid):
                raise ValueError('Website directory ownership changed.')
            refuse_mounts(documents, Path('/proc/self/mountinfo').read_text())
            self.progress('website')
            ownership_message = ''
            if action != 'fix_permissions':
                ownership_message = self.website_ownership(helper, fd, spec, user, action, changes, roots)
                if action != 'repair_ownership' or changes.get('fix_permissions_after') is not True:
                    return ownership_message
            result = subprocess.run(['/usr/bin/python3', '-I', str(helper), str(fd), json.dumps(roots)],
                                    pass_fds=(fd,), user=user.pw_uid, group=user.pw_gid, extra_groups=[],
                                    cwd='/', env={'PATH': '/usr/bin', 'LANG': 'C.UTF-8'},
                                    capture_output=True, text=True, timeout=180, check=True)
            counts = json.loads(result.stdout)
        finally:
            os.close(fd)
        self.write_private(self.directory/'permissions-result.json', counts)
        limit = " The 100,000-entry scan limit was reached." if counts["limit_reached"] else ""
        prefix = f"{ownership_message} " if ownership_message else ""
        return (f"{prefix}Website permissions checked. {len(roots)} document roots in scope. {counts['changed']} changed, "
                f"{counts['skipped']} skipped. The document roots were preserved."+limit)

    def website_ownership(self, helper, root, spec, user, action, changes, roots):
        expected = set() if action == 'ownership_review' else {'ownership_review_id'}
        if changes.get('fix_permissions_after') is True:
            expected.add('fix_permissions_after')
        reassign = changes.get('reassign_ownership') is True
        if reassign:
            expected.add('reassign_ownership')
        if set(changes) != expected or (reassign and 'fix_permissions_after' in changes):
            raise ValueError('Unexpected ownership repair settings.')
        loader = importlib.util.spec_from_file_location('asdig_ownership_repair', helper)
        module = importlib.util.module_from_spec(loader)
        loader.loader.exec_module(module)
        files = module.ownership_plan(root, user.pw_uid, user.pw_gid, reassign, roots)
        try:
            plan = {'account': spec.account_id, 'document_roots': roots,
                    'root': list((os.fstat(root).st_dev, os.fstat(root).st_ino)),
                    'uid': user.pw_uid, 'gid': user.pw_gid,
                    'files': [[name, details] for name, details, _ in files]}
            if reassign:
                plan['reassign_ownership'] = True
            if action == 'ownership_review':
                self.write_private(self.directory/'ownership-review.json', plan)
                summary = {'paths': [name for name, _, _ in files]}
                if reassign:
                    summary['owners'] = [details[2:4] for _, details, _ in files]
                self.agent.sql("UPDATE account_operations SET payload=JSON_SET(payload,'$.ownership_review',JSON_EXTRACT("
                               +self.agent.sql_text(json.dumps(summary))+",'$')) WHERE id="+str(self.operation['id']))
                if reassign:
                    return f'Ownership reassignment review complete. {len(files)} eligible entries. No ownership was changed.'
                return f'Ownership review complete. {len(files)} eligible files. No files were changed.'
            review_id = operation_id(changes['ownership_review_id'])
            review = self.get(review_id)
            if (review['action'], review['status'], review['hosting_account_id'], review['requested_by']) != (
                    'ownership_review', 'succeeded', spec.account_id, self.operation['requested_by']):
                raise ValueError('The ownership review is no longer available.')
            review_payload = review['payload']
            if isinstance(review_payload, str):
                review_payload = json.loads(review_payload)
            review_changes = review_payload['changes']
            # Laravel serializes empty changes as a JSON list.
            if review_changes == []:
                review_changes = {}
            if not isinstance(review_changes, dict):
                raise ValueError('Invalid ownership review settings.')
            if any(review_changes.get(key, False) != changes.get(key, False)
                   for key in ('fix_permissions_after', 'reassign_ownership')):
                raise ValueError('The requested repairs differ from the ownership review.')
            receipt = self.agent.STATE/'operations'/str(review_id)/'ownership-review.json'
            self.agent.trusted_chain(receipt)
            self.agent.root_owned(receipt, True)
            if json.loads(receipt.read_text()) != plan:
                raise ValueError('Website ownership changed. Run a new preview before applying.')
            self.write_private(self.directory/'ownership-plan.json', plan)
            changed = []
            try:
                # Reassign descendants before their containing directories.
                entries = sorted(files, key=lambda entry: entry[0].count('/'), reverse=True) if reassign else files
                for name, details, fd in entries:
                    module.verify_ownership_path(root, name, details)
                    if module.fingerprint(os.fstat(fd)) != details:
                        raise ValueError('A file changed during repair.')
                    os.fchown(fd, user.pw_uid, user.pw_gid)
                    changed.append(name)
            finally:
                self.write_private(self.directory/'ownership-result.json', {'changed': changed})
            if reassign:
                return f'Ownership reassigned to {spec.username} for {len(changed)} entries.'
            return f'Ownership repaired for {len(changed)} files.'
        finally:
            for _, _, fd in files:
                os.close(fd)

    def action_plugin(self, action):
        if not isinstance(action, str) or not re.fullmatch(r'[a-z][a-z0-9_-]{0,63}', action):
            return None
        path = Path(__file__).with_name('actions') / (action + '.py')
        if not path.is_file() or path.is_symlink():
            return None
        self.agent.trusted_chain(path)
        self.agent.root_owned(path)
        loader = importlib.util.spec_from_file_location('asdesk_action_' + action.replace('-', '_'), path)
        if loader is None or loader.loader is None:
            raise ValueError('Unable to load the installed action module.')
        module = importlib.util.module_from_spec(loader)
        loader.loader.exec_module(module)
        if not callable(getattr(module, 'install', None)):
            raise ValueError('The installed action module has no operation handler.')

        return module

    def process_extension(self, op_id, operation):
        claimed = self.agent.sql("UPDATE account_operations SET status='running',stage='validating',started_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id)+" AND status='queued'; SELECT ROW_COUNT();")
        if claimed.strip() != '1': return
        self.operation = operation
        self.directory = None
        try:
            self.directory = self.directory_for(op_id)
            self.progress('validating')
            module = self.action_plugin(operation.get('action'))
            if module is None:
                raise ValueError('Unknown management action.')
            message = module.install(self, operation)
            self.progress('complete')
            self.agent.sql("UPDATE account_operations SET status='succeeded',message="+self.agent.sql_text(message)+",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id))
        except Exception as error:
            if self.directory is not None:
                self.write_private(self.directory/'error.json', {'error': str(error)})
            print('Management operation '+str(op_id)+' stopped: '+str(error), flush=True)
            self.agent.sql("UPDATE account_operations SET status='failed',message="+self.agent.sql_text(self.public_error(error))+",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id))
        finally:
            self.deletion_account_id = None
            self.deletion_owned_sites = set()

    def process(self, op_id):
        operation = self.get(op_id)
        if operation['status'] != 'queued': return
        if operation.get('action') not in ACTIONS:
            self.process_extension(op_id, operation)
            return
        claimed = self.agent.sql("UPDATE account_operations SET status='running',stage='validating',started_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id)+" AND status='queued'; SELECT ROW_COUNT();")
        if claimed.strip() != '1': return
        self.operation = operation
        self.directory = None
        try:
            self.directory = self.directory_for(op_id)
            self.progress('validating')
            payload, row, spec, journal, user, tls = self.validate(operation)
            self.backup_configs(spec)
            action = operation['action']
            if action == 'dedicated_ip':
                from workspace_scope import workspace_extension
                policy = workspace_extension(self.agent)
                if policy is None:
                    raise ValueError('Dedicated IP support is not installed.')
                policy.apply_dedicated_ip(self, row, spec, payload['changes'])
                return
            if action in ('restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components'):
                path = Path(__file__).with_name('backup_restore.py')
                self.agent.trusted_chain(path)
                loader = importlib.util.spec_from_file_location('asdig_backup_restore', path)
                module = importlib.util.module_from_spec(loader)
                loader.loader.exec_module(module)
                if action == 'restore_review':
                    message = module.review(self, spec, payload['changes'])
                elif action == 'restore_components':
                    message = module.restore_components(self, row, spec, journal, tls, payload['changes'], payload['confirmation'])
                elif action == 'restore_database':
                    message = module.restore_database(self, row, spec, payload['changes'], payload['confirmation'])
                elif action == 'restore_mailbox':
                    message = module.restore_mailbox(self, spec, payload['changes'], payload['confirmation'])
                else:
                    message = module.automatic_restore(self, row, spec, journal, tls, payload['changes'], payload['confirmation'])
            elif action == 'backup':
                path = Path(__file__).with_name('account_backups.py')
                self.agent.trusted_chain(path)
                loader = importlib.util.spec_from_file_location('asdig_account_backups', path)
                module = importlib.util.module_from_spec(loader)
                loader.loader.exec_module(module)
                message = module.create(self, row, spec, journal, user)
            elif action in {'fix_permissions', 'ownership_review', 'repair_ownership'}: message = self.fix_website_permissions(spec, user, action, payload['changes'])
            elif action == 'credentials': message = self.agent.credentials_module().change(self, row, spec, journal, payload['changes'])
            elif action == 'edit': message = self.edit(row, spec, journal, tls, payload['changes'])
            elif action == 'suspend': message = self.suspend(row, spec, journal, tls)
            elif action == 'resume': message = self.resume(row, spec, journal, tls)
            elif action == 'delete':
                cleanup = None
                if payload['changes']:
                    if payload['confirmation'] != spec.username:
                        raise ValueError('Deletion confirmation must exactly match the Linux username.')
                    cleanup = load_account_deletion(self.agent).Cleanup(self, row, spec, user)
                    cleanup.prepare()
                message = self.delete(row, spec, journal, user, tls, payload['confirmation'], cleanup)
            else:
                if not spec.ssl_requested: raise ValueError('Enable SSL through account editing first.')
                self.progress('ssl')
                if self.dns is not None and not self.agent.dedicated_ipv4(spec.account_id):
                    self.dns.ensure(spec, self.configuration)
                self.agent.finish(spec, self.configuration, journal)
                message = 'SSL request checked. See the account for certificate status; issuance may remain pending while DNS updates.'
            self.progress('complete')
            self.agent.sql("UPDATE account_operations SET status='succeeded',message="+self.agent.sql_text(message)+",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id))
        except Exception as error:
            if self.directory is not None:
                self.write_private(self.directory/'error.json', {'error': str(error)})
            print('Management operation '+str(op_id)+' stopped: '+str(error), flush=True)
            if operation['action'] == 'dedicated_ip':
                from workspace_scope import workspace_extension
                policy = workspace_extension(self.agent)
                if policy:
                    policy.recover_dedicated_ip(self, op_id, error)
                    return
                self.agent.sql("UPDATE account_operations SET status='failed',message='Dedicated IP support is unavailable.',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id))
                return
            self.agent.sql("UPDATE account_operations SET status='failed',message="+self.agent.sql_text(self.public_error(error))+",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(op_id))

        finally:
            self.deletion_account_id = None
            self.deletion_owned_sites = set()
            if operation.get('action') == 'credentials':
                self.agent.sql("UPDATE account_operations SET payload=JSON_REMOVE(payload,'$.changes.password_hash') WHERE id="+str(op_id))

    def dispatch(self):
        from workspace_scope import workspace_extension
        workspace_policy = workspace_extension(self.agent)
        running_ip_operations = self.agent.sql("SELECT id FROM account_operations WHERE action='dedicated_ip' AND status='running' ORDER BY id")
        for identifier in running_ip_operations.splitlines():
            if workspace_policy:
                workspace_policy.recover_dedicated_ip(self, operation_id(int(identifier)))
            else:
                self.agent.sql("UPDATE account_operations SET status='failed',message='Dedicated IP support is unavailable.',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+str(operation_id(int(identifier))))
        if self.agent.sql("SELECT id FROM account_operations WHERE action='delete' AND status='running' LIMIT 1"):
            load_account_deletion(self.agent).recover(self)
        running = self.agent.sql("SELECT id FROM account_operations WHERE action IN ('restore_files','restore_components') AND status='running' ORDER BY id")
        if running:
            path = Path(__file__).with_name('backup_restore.py')
            self.agent.trusted_chain(path)
            loader = importlib.util.spec_from_file_location('asdig_restore_recovery', path)
            module = importlib.util.module_from_spec(loader)
            loader.loader.exec_module(module)
            for identifier in running.splitlines():
                if not re.fullmatch(r'[1-9][0-9]{0,17}', identifier):
                    raise ValueError('Invalid interrupted restore ID.')
                module.recover(self, int(identifier))
        ids = self.agent.sql("SELECT id FROM account_operations WHERE status='queued' ORDER BY id LIMIT 1")
        for value in ids.splitlines():
            if not re.fullmatch(r'[1-9][0-9]{0,17}', value): raise ValueError('Invalid operation queue ID.')
            self.process(int(value))


def site_with_client_protection(text, document_root):
    """Add the managed client-protection include to a rendered account site."""
    marker = '    include /etc/nginx/asdig-client-protection.inc;'
    root = f'    root {document_root};'
    if marker in text:
        if text.count(marker) != 1:
            raise ValueError('Client protection include is duplicated.')
        return text
    if text.count(root) != 1:
        raise ValueError('Managed website root could not be located.')

    return text.replace(root, root + '\n' + marker, 1)


def main():
    import argparse
    parser = argparse.ArgumentParser(description='Root-only ASDIG account operation plan/apply')
    parser.add_argument('--operation', type=int, required=True)
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    if os.geteuid() != 0: raise SystemExit('Only root may run account operations.')
    root = Path('/usr/local/libexec/asdesk-agent')
    def load(name, path):
        info = path.lstat()
        if path.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022: raise ValueError('Untrusted root module.')
        spec = importlib.util.spec_from_file_location(name, str(path))
        module = importlib.util.module_from_spec(spec)
        sys.modules[name] = module
        spec.loader.exec_module(module)
        return module
    agent = load('asdig_root_agent', root/'agent.py')
    for path in (agent.CONFIG, agent.STATE, agent.DB_CONFIG): agent.root_owned(path, True)
    configuration = json.loads(agent.CONFIG.read_text())
    fd = os.open(str(agent.STATE/'agent.lock'), os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w') as lock:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX)
        dns_module = load('asdig_dns_auto', root/'dns_auto.py')
        manager = Manager(agent, configuration, dns_module.DNS(agent))
        if args.apply:
            manager.process(operation_id(args.operation))
        else:
            op = manager.get(operation_id(args.operation))
            payload, row, spec, journal, user, tls = manager.validate(op)
            print(json.dumps({'operation_id': op['id'], 'account_id': spec.account_id, 'username': spec.username, 'action': op['action'], 'status': op['status'], 'changes': payload['changes'], 'file_backup_before_delete': True, 'databases_and_mail': 'retained pending ownership inventory'}, indent=2))


if __name__ == '__main__':
    main()
