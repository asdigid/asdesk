"""Backed-up, account-owned resource deletion; shared resources remain read-only."""
import copy
import hashlib
import importlib.util
import json
import re
from types import SimpleNamespace
from pathlib import Path
import sys

ROOT = Path('/usr/local/libexec/asdesk-agent')
SCOPE = {'delete_scope': 'account_owned_resources_v1'}


def load(agent, name):
    path = ROOT / (name + '.py')
    agent.trusted_chain(path)
    spec = importlib.util.spec_from_file_location('asdig_account_delete_' + name, path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


def owned(registry, group, account_id):
    return {name for name, meta in registry.get(group, {}).items() if meta.get('owner') == account_id}


def sql_selection(registry, account_id):
    databases = owned(registry, 'databases', account_id)
    users = owned(registry, 'users', account_id)
    shared = {name for name in databases if any(name in meta.get('grants', {}) and meta.get('owner') != account_id for meta in registry['users'].values())}
    retained_users = {name for name in users if set(registry['users'][name].get('grants', {})) - (databases - shared)}
    return databases - shared, users - retained_users, shared, retained_users


def mail_selection(registry, account_id, delegates=()):
    domains = owned(registry, 'domains', account_id)
    boxes = owned(registry, 'mailboxes', account_id)
    aliases = owned(registry, 'aliases', account_id)
    retained = {destination for name, meta in registry['aliases'].items() if name not in aliases
                for destination in re.split(r'[,\s]+', meta.get('destination', '')) if destination in boxes}
    retained |= {name for name in boxes if registry['mailboxes'][name]['domain'] not in domains}
    for entry in delegates:
        endpoints = {entry['source'], entry['delegate']}
        if entry['owner'] != account_id or not endpoints.issubset(boxes):
            retained |= endpoints & boxes
    changed = True
    while changed:
        previous = set(retained)
        for entry in delegates:
            endpoints = {entry['source'], entry['delegate']}
            if endpoints & retained:
                retained |= endpoints & boxes
        changed = retained != previous
    removed_boxes = boxes - retained
    retained_domains = {meta['domain'] for name, meta in registry['mailboxes'].items() if name not in removed_boxes and meta.get('domain') in domains}
    retained_domains |= {meta['domain'] for name, meta in registry['aliases'].items() if name not in aliases and meta.get('domain') in domains}
    return domains - retained_domains, removed_boxes, aliases, retained_domains, retained


class Cleanup:
    def __init__(self, manager, row, spec, user):
        self.m, self.a, self.row, self.spec, self.user = manager, manager.agent, row, spec, user
        self.owner = {'id': spec.account_id, 'username': spec.username}
        self.sql = self.mail = self.delegates = None
        self.domains = []
        self.warnings = []
        self.backup_verified = False
        self.destructive_started = False
        self.completed = []
        self.removed_sites = []
        self.proxy_before = self.proxy_after = None
        self.proxy_module = None
        self.sql_databases, self.sql_users, self.kept_databases, self.kept_users = set(), set(), set(), set()
        self.mail_domains, self.boxes, self.aliases, self.kept_domains, self.kept_boxes = set(), set(), set(), set(), set()

    def checkpoint(self, step):
        self.m.write_private(self.m.directory / 'account-cleanup.json', {
            'account_id': self.spec.account_id, 'username': self.spec.username,
            'destructive_started': self.destructive_started, 'step': step, 'completed': self.completed,
            'backup_id': getattr(self, 'backup_id', None),
            'preserved': self.warnings,
        })

    def start(self, step):
        if not self.backup_verified:
            raise ValueError('A verified account backup is required before resource deletion.')
        self.destructive_started = True
        self.checkpoint(step)

    def prepare(self):
        identifier = str(self.spec.account_id)
        if self.a.sql('SELECT COUNT(*) FROM users WHERE linux_hosting_account_id=' + identifier + ' AND is_admin=1') != '0':
            raise ValueError('An administrator login is attached to this Linux account. Preserve or move that login before deletion.')
        self.prepare_domains()
        sql_path = self.a.STATE / 'sql-manager' / 'registry.json'
        if sql_path.exists():
            self.a.root_owned(sql_path, True)
            registry = json.loads(sql_path.read_text())
            if any(owned(registry, key, self.spec.account_id) for key in ('databases', 'users')):
                self.sql = load(self.a, 'sql_manager').Manager(self.a, load(self.a, 'sql_rules'))
                self.sql.server()
                self.m.write_private(self.m.directory / 'sql-registry-before.json', self.sql.registry)
                self.sql_databases, self.sql_users, self.kept_databases, self.kept_users = sql_selection(self.sql.registry, self.spec.account_id)
                for name in list(self.sql_databases):
                    try:
                        self.sql.trusted_database(name, self.owner)
                        self.sql.database_users(name, self.owner)
                    except ValueError:
                        self.sql_databases.remove(name)
                        self.kept_databases.add(name)
                for name in list(self.sql_users):
                    try:
                        meta = self.sql.trusted_user(name, self.owner)
                        if set(meta['grants']) - self.sql_databases:
                            raise ValueError('The SQL user still serves a preserved database.')
                    except ValueError:
                        self.sql_users.remove(name)
                        self.kept_users.add(name)
                if self.kept_databases or self.kept_users:
                    self.warnings.append('Shared or externally changed SQL resources were preserved as read-only inventory.')
        mail_path = self.a.STATE / 'mail-manager' / 'registry.json'
        if mail_path.exists():
            self.a.root_owned(mail_path, True)
            registry = json.loads(mail_path.read_text())
            if any(owned(registry, key, self.spec.account_id) for key in ('domains', 'mailboxes', 'aliases')):
                self.mail_module = load(self.a, 'mail_manager')
                self.mail = self.mail_module.Manager(self.a, load(self.a, 'mail_rules'))
                if not self.mail.foundation(True):
                    raise ValueError('Mail foundation must be verified before account-owned mail can be removed.')
                self.delegates = self.mail.delegations()
                self.m.write_private(self.m.directory / 'mail-registry-before.json', self.mail.registry)
                self.m.write_private(self.m.directory / 'mail-delegates-before.json', self.delegates.state)
                selection = copy.deepcopy(self.mail.registry)
                for item in self.mail.rows('alias'):
                    if item['name'] not in selection['aliases']:
                        selection['aliases'][item['name']] = dict(item, owner=None)
                self.mail_domains, self.boxes, self.aliases, self.kept_domains, self.kept_boxes = mail_selection(selection, self.spec.account_id, self.delegates.state['entries'].values())
                for group, names in (('domain', self.mail_domains), ('mailbox', self.boxes), ('alias', self.aliases)):
                    for name in names:
                        self.mail.trusted(group, name, self.owner)
                # Unregistered/foreign mail children keep their domain alive.
                for kind, deleted in (('mailbox', self.boxes), ('alias', self.aliases)):
                    for item in self.mail.rows(kind):
                        if item['name'] not in deleted and item['domain'] in self.mail_domains:
                            self.kept_domains.add(item['domain'])
                self.mail_domains -= self.kept_domains
                if self.kept_domains or self.kept_boxes:
                    self.warnings.append('Shared mail resources and their routing domains were preserved.')
        self.prepare_proxies()
        self.m.deletion_account_id = self.spec.account_id
        self.m.deletion_owned_sites = {str(entry['path']) for entry in self.domains}
        self.m.write_private(self.m.directory / 'owned-deletion-plan.json', {
            'scope': SCOPE, 'databases': sorted(self.sql_databases), 'sql_users': sorted(self.sql_users),
            'mailboxes': sorted(self.boxes), 'aliases': sorted(self.aliases), 'mail_domains': sorted(self.mail_domains),
            'websites': [entry['row']['name'] for entry in self.domains], 'preserved': self.warnings,
        })
        self.checkpoint('preflight')

    def prepare_domains(self):
        query = "SELECT JSON_OBJECT('id',id,'kind',kind,'status',status) FROM hosting_domains WHERE hosting_account_id=" + str(self.spec.account_id)
        rows = [json.loads(line) for line in self.a.sql(query).splitlines() if line]
        if not rows:
            return
        module = load(self.a, 'domains')
        manager = module.Domains(self.a, self.m.configuration, self.m.dns, self.m)
        for item in rows:
            path = self.a.domain_site_file(item['id'])
            if item['kind'] not in ('addon', 'subdomain'):
                if path.exists():
                    raise ValueError('An inventoried website has unverified ownership. Review it before account deletion.')
                continue
            row = manager.record(item['id'])
            plan = module.plan(row, self.spec, self.m.configuration, self.user.pw_uid, self.user.pw_gid, allow_custom=True)
            receipt = manager.state / (str(item['id']) + '.json')
            self.a.root_owned(receipt, True)
            journal = json.loads(receipt.read_text())
            if journal.get('spec') != plan or journal.get('stage') not in ('active', 'http_ready', 'deleted'):
                raise ValueError('A hosted website differs from its provisioning receipt.')
            if journal['stage'] == 'deleted' and not path.exists():
                continue
            self.a.root_owned(path)
            tls = journal['stage'] == 'active' and plan['ssl_requested']
            text = path.read_text()
            if text != module.render(plan, tls):
                raise ValueError('A hosted website configuration was customized. Review its ownership before deletion.')
            root = Path(plan['root'])
            if self.spec.home not in root.parents:
                raise ValueError('An additional website is outside the backed-up account home.')
            self.m.write_private(self.m.directory / ('domain-' + str(item['id']) + '-before.json'), {'row': row, 'plan': plan, 'journal': journal, 'nginx': text})
            self.domains.append({'path': path, 'receipt': receipt, 'row': row, 'plan': plan, 'text': text})

    def prepare_proxies(self):
        path = ROOT / 'global_service_proxy.py'
        if not path.exists():
            return
        module = load(self.a, 'global_service_proxy')
        before = module.read_config(self.a)
        if not before:
            return
        domains = {self.spec.domain, *(entry['row']['name'] for entry in self.domains)}
        names = set(domains) | {prefix + '.' + domain for domain in domains for prefix in ('manage', 'mail', 'webmail', 'cpanel', 'whm')}
        shared_mail = self.kept_domains | {name.split('@', 1)[1] for name in self.kept_boxes}
        names -= {prefix + '.' + domain for domain in shared_mail for prefix in ('mail', 'webmail')}
        protected = set(self.m.configuration.get('protected_domains', []))
        names -= protected
        for domain in domains:
            encoded = '0x' + domain.lower().encode('ascii').hex()
            if self.a.sql('SELECT COUNT(*) FROM hosting_accounts WHERE CAST(LOWER(primary_domain) AS BINARY)=' + encoded + ' AND id<>' + str(self.spec.account_id)) != '0' or self.a.sql('SELECT COUNT(*) FROM hosting_domains WHERE CAST(LOWER(name) AS BINARY)=' + encoded + ' AND hosting_account_id<>' + str(self.spec.account_id)) != '0':
                names -= {prefix + '.' + domain for prefix in ('manage', 'mail', 'webmail', 'cpanel', 'whm')}
        def preserve(match):
            block = match.group(0)
            host = re.search(r'^    server_name ([a-z0-9.-]+);$', block, re.MULTILINE)
            return '' if host and host.group(1) in names else block
        after = re.sub(r'^server \{\n.*?^\}\n', preserve, before, flags=re.MULTILINE | re.DOTALL)
        if before != after:
            self.a.create_file(self.m.directory / 'service-proxies-before.conf', before, 0o600)
            self.proxy_before, self.proxy_after, self.proxy_module = before, after, module

    def backup(self, journal):
        backups = load(self.a, 'account_backups')
        archive = load(self.a, 'account_backup_archive')
        identifier = self.a.sql(
            'INSERT INTO account_operations (hosting_account_id,account_username,action,payload,status,stage,'
            'message,requested_by,started_at,created_at,updated_at) VALUES ('
            + str(self.spec.account_id) + ',' + self.a.sql_text(self.spec.username)
            + ",'backup',JSON_OBJECT('deleted_account_recovery',JSON_OBJECT('delete_operation_id',"
            + str(self.m.operation['id']) + ")),'running','backup','Creating the account deletion recovery backup.',"
            + str(self.m.operation['requested_by']) + ',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()); '
            + 'SELECT LAST_INSERT_ID();')
        if not re.fullmatch(r'[1-9][0-9]{0,17}', identifier):
            raise ValueError('Could not register the account deletion recovery backup.')
        self.backup_id = int(identifier)
        manager = type(self.m)(self.a, self.m.configuration, self.m.dns)
        try:
            manager.operation = manager.get(self.backup_id)
            manager.operation['backup_storage_class'] = 'admin_manual'
            manager.directory = manager.directory_for(self.backup_id)
            manager.backup_configs(self.spec)
            backups.create(manager, self.row, self.spec, journal, self.user)
            result_path = manager.directory/'backup-result.json'
            self.a.root_owned(result_path, True)
            result = json.loads(result_path.read_text())
            target = archive.resolve_receipt(self.a, self.backup_id, self.spec.username, result)
            if result.get('sha256') != backups.digest(target) or result.get('bytes') != target.stat().st_size:
                raise ValueError('The full account recovery backup could not be verified.')
        except Exception:
            self.a.sql("UPDATE account_operations SET status='failed',message='Deletion recovery backup stopped.',"
                       "finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id="+identifier)
            raise
        self.a.sql("UPDATE account_operations SET status='succeeded',stage='complete',"
                   "message='Verified account deletion recovery backup.',finished_at=UTC_TIMESTAMP(),"
                   "updated_at=UTC_TIMESTAMP() WHERE id="+identifier)
        self.backup_verified = True
        self.checkpoint('backup_verified')

    def verify_retained_backup(self, archive):
        receipt_path = self.a.STATE/'operations'/str(self.backup_id)/'backup-result.json'
        self.a.root_owned(receipt_path, True)
        receipt = json.loads(receipt_path.read_text())
        target = archive.resolve_receipt(self.a, self.backup_id, self.spec.username, receipt)
        if receipt.get('storage') != 'deleted_account' or not target.is_file():
            raise ValueError('The verified backup could not be placed in Deleted Account Restore.')
        self.checkpoint('backup_retained')

    def remove_sql(self):
        if self.sql is None:
            return
        self.sql.stage = lambda *args, **kwargs: self.m.progress('database')
        for name in sorted(self.sql_databases):
            directory = self.m.directory / ('delete-sql-' + hashlib.sha256(name.encode()).hexdigest()[:20])
            directory.mkdir(mode=0o700)
            self.start('delete_database:' + name)
            self.sql.delete_database(self.m.operation, self.owner, {'database': name, 'confirmation': 'DELETE'}, directory)
            self.completed.append('database:' + name)
            self.checkpoint('database_removed')
        for name in sorted(self.sql_users):
            meta = self.sql.trusted_user(name, self.owner)
            if meta['grants']:
                raise ValueError('SQL access changed during deletion. The account remains suspended for recovery.')
            self.start('delete_sql_user:' + name)
            self.sql.lock_user(name)
            self.sql.disconnect(name)
            self.sql.sql('DROP USER ' + self.sql.r.user_literal(name))
            if self.sql.sql('SELECT COUNT(*) FROM mysql.user WHERE ' + self.sql.condition('User', name)) != '0':
                raise ValueError('SQL user deletion could not be verified.')
            del self.sql.registry['users'][name]
            self.sql.save()
            self.completed.append('sql_user:' + name)
            self.checkpoint('sql_user_removed')
        # Retained shared objects must not point at a deleted account in inventory.
        for group in ('databases', 'users'):
            for name in list(owned(self.sql.registry, group, self.spec.account_id)):
                del self.sql.registry[group][name]
        self.sql.save()
        self.sql.inventory()

    def remove_internal_delegates(self):
        state = copy.deepcopy(self.delegates.state)
        removed = {key for key, entry in state['entries'].items() if entry['source'] in self.boxes and entry['delegate'] in self.boxes and entry['owner'] == self.spec.account_id}
        if not removed:
            return
        module = load(self.a, 'mail_delegates')
        before_query = module.sender_query(state['entries'], self.mail.r)
        after = {key: entry for key, entry in state['entries'].items() if key not in removed}
        after_query = module.sender_query(after, self.mail.r)
        if before_query != after_query:
            self.a.root_owned(module.SENDER_FILE)
            self.a.root_owned(module.CREDENTIALS, True)
            secret = json.loads(module.CREDENTIALS.read_text())['map_password']
            expected = self.mail.setup.cfg.lookup(secret, before_query)
            if module.SENDER_FILE.read_text() != expected:
                raise ValueError('Shared sender authorization was customized; deletion needs administrator review.')
            self.a.create_file(self.m.directory / 'sender-map-before.cf', expected, 0o600)
            self.delegates.publish(module.SENDER_FILE, self.mail.setup.cfg.lookup(secret, after_query), 0o644)
            self.delegates.run(['/usr/sbin/postfix', 'check'])
            self.delegates.run(['/usr/sbin/postfix', 'reload'])
        state['entries'] = after
        self.delegates.publish(self.delegates.path, json.dumps(state), 0o600)
        self.delegates.state = state

    def remove_mail(self):
        if self.mail is None:
            return
        self.m.progress('mail_resources')
        self.start('mail_cleanup')
        self.remove_internal_delegates()
        for name in sorted(self.aliases):
            self.mail.trusted('alias', name, self.owner)
            self.mail.sql('DELETE FROM asdesk_mail.mail_aliases WHERE ' + self.mail.condition('source', name))
            del self.mail.registry['aliases'][name]
            self.mail.save()
            self.completed.append('mail_alias:' + name)
            self.checkpoint('mail_alias_removed')
        for name in sorted(self.boxes):
            meta, _ = self.mail.trusted('mailbox', name, self.owner)
            self.mail.sql('UPDATE asdesk_mail.mailboxes SET enabled=0,updated_at=UTC_TIMESTAMP() WHERE ' + self.mail.condition('email', name))
            meta['enabled'] = False
            self.mail.save()
            self.mail.change_connections(name)
            directory = self.m.directory / ('delete-mail-' + hashlib.sha256(name.encode()).hexdigest()[:20])
            directory.mkdir(mode=0o700)
            home = self.mail.archive_mailbox(meta, directory)
            self.mail.sql('DELETE FROM asdesk_mail.mailboxes WHERE ' + self.mail.condition('email', name))
            self.mail.quarantine(home, directory)
            del self.mail.registry['mailboxes'][name]
            self.mail.save()
            self.completed.append('mailbox:' + name)
            self.checkpoint('mailbox_removed')
        for name in sorted(self.mail_domains):
            self.mail.trusted('domain', name, self.owner)
            for table in ('mailboxes', 'mail_aliases'):
                if self.mail.sql('SELECT COUNT(*) FROM asdesk_mail.' + table + ' WHERE ' + self.mail.condition('domain', name)) != '0':
                    raise ValueError('Mail routing domain still has resources; it was preserved.')
            self.mail.sql('DELETE FROM asdesk_mail.mail_domains WHERE ' + self.mail.condition('name', name))
            del self.mail.registry['domains'][name]
            self.mail.save()
            self.completed.append('mail_domain:' + name)
            self.checkpoint('mail_domain_removed')
        for group in ('domains', 'mailboxes', 'aliases'):
            for name in list(owned(self.mail.registry, group, self.spec.account_id)):
                del self.mail.registry[group][name]
        self.mail.save()
        self.mail.snapshot()

    def retire_sites(self):
        self.start('retire_websites')
        for entry in self.domains:
            if entry['path'].read_text() != entry['text']:
                raise ValueError('An owned website changed during account deletion.')
            destination = self.m.directory / ('removed-domain-' + str(entry['row']['id']) + '.conf')
            entry['path'].rename(destination)
            self.removed_sites.append((entry['path'], destination))
        if self.proxy_module:
            if self.proxy_module.read_config(self.a) != self.proxy_before:
                raise ValueError('Service proxy ownership changed during account deletion.')
            self.proxy_module.write_config(self.a, self.proxy_after)
        if self.domains or self.proxy_module:
            self.a.run(['/usr/sbin/nginx', '-t'])
            self.a.run(['/usr/bin/systemctl', 'reload', 'nginx'])
        self.checkpoint('owned_sites_retired')

    def restore_sites(self):
        if self.proxy_module and self.proxy_module.read_config(self.a) == self.proxy_after:
            self.proxy_module.write_config(self.a, self.proxy_before)
        for path, saved in reversed(self.removed_sites):
            if saved.exists() and not path.exists():
                saved.rename(path)
        if self.removed_sites or self.proxy_module:
            self.a.run(['/usr/sbin/nginx', '-t'])
            self.a.run(['/usr/bin/systemctl', 'reload', 'nginx'])

    def cleanup_domain_dns(self):
        if not self.domains or self.m.dns is None:
            return
        module = load(self.a, 'domain_delete')
        domains = load(self.a, 'domains')
        worker = SimpleNamespace(dns=self.m.dns, config=self.m.configuration)
        for entry in sorted(self.domains, key=lambda item: len(item['row']['name']), reverse=True):
            directory = self.m.directory / ('delete-domain-dns-' + str(entry['row']['id']))
            directory.mkdir(mode=0o700)
            actions = SimpleNamespace(a=self.a, w=worker, m=domains, directory=directory)
            plan = None
            try:
                plan = module.dns_plan(actions, entry['plan'])
                module.apply_dns(actions, plan)
            except Exception:
                if plan and plan.get('applied'):
                    module.restore_dns(actions, plan)
                self.warnings.append('DNS for ' + entry['row']['name'] + ' was retained for administrator review.')
        self.checkpoint('domain_dns_cleanup')

    def finish_metadata(self):
        identifier = str(self.spec.account_id)
        for table in ('sql_databases', 'sql_users'):
            self.a.sql('UPDATE ' + table + ' SET hosting_account_id=NULL,managed=0 WHERE hosting_account_id=' + identifier)
        self.a.sql('UPDATE mail_resources SET hosting_account_id=NULL,managed=0 WHERE hosting_account_id=' + identifier)
        self.a.sql('UPDATE users SET is_active=0,linux_hosting_account_id=NULL WHERE linux_hosting_account_id=' + identifier + ' AND is_admin=0')
        self.a.sql('DELETE FROM hosting_domains WHERE hosting_account_id=' + identifier)
        for entry in self.domains:
            entry['receipt'].unlink(missing_ok=True)
            self.completed.append('website:' + entry['row']['name'])
        self.checkpoint('resource_metadata_cleaned')
        self.cleanup_domain_dns()


def recover(manager):
    """Never replay interrupted destructive operations automatically."""
    identifiers = manager.agent.sql("SELECT id FROM account_operations WHERE action='delete' AND status='running' ORDER BY id")
    for value in identifiers.splitlines():
        if not value.isdecimal() or int(value) < 1:
            raise ValueError('Invalid interrupted deletion identity.')
        directory = manager.agent.STATE / 'operations' / value
        manager.agent.trusted_chain(directory.parent)
        if directory.exists() or directory.is_symlink():
            manager.agent.root_owned(directory, True)
        receipt = directory / 'account-delete-complete.json'
        status, message = 'failed', 'Account deletion was interrupted. Inspect the private recovery backup and cleanup journal before retrying; no automatic deletion retry was performed.'
        if receipt.exists():
            manager.agent.root_owned(receipt, True)
            result = json.loads(receipt.read_text())
            if type(result.get('account_id')) is int and manager.agent.sql('SELECT COUNT(*) FROM hosting_accounts WHERE id=' + str(result['account_id'])) == '0':
                status, message = 'succeeded', result['message']
        manager.agent.sql('UPDATE account_operations SET status=' + manager.agent.sql_text(status) + ',message=' + manager.agent.sql_text(message) + ",finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=" + value + " AND status='running'")

