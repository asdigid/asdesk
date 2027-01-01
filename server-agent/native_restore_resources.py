"""Restore reviewed native account access and mail resources without executing archived SQL."""
import copy
import hashlib
import json
from pathlib import Path
import re
import tarfile

import mail_manager
import mail_rules
import sql_manager
import sql_rules


def metadata(archive, name):
    with tarfile.open(archive, 'r:gz') as source:
        try:
            item = source.getmember('asdig-account/' + name)
        except KeyError:
            return None
        if not item.isfile() or item.size > 4 * 1024 * 1024:
            raise ValueError('Native recovery metadata exceeds its supported size.')
        with source.extractfile(item) as stream:
            return json.load(stream)


def source_account(archive, username):
    data = metadata(archive, 'account.json')
    account = data.get('account') if isinstance(data, dict) else None
    if (not isinstance(account, dict) or account.get('username') != username
            or type(account.get('id')) is not int or account['id'] < 1):
        raise ValueError('The backup account identity requires review.')
    return account


def sql_entries(data, username):
    if not isinstance(data, list) or len(data) > 1000:
        raise ValueError('Invalid archived SQL access inventory.')
    entries = {}
    for item in data:
        if not isinstance(item, dict):
            raise ValueError('Invalid archived SQL user.')
        name = item.get('user')
        sql_rules.user_literal(name)
        if not name.startswith(username + '_') or name in entries:
            raise ValueError('Archived SQL user ownership is invalid.')
        registry = item.get('registry')
        create = item.get('create')
        if not isinstance(create, str) or not isinstance(registry, dict) or registry.get('username') != username:
            raise ValueError('Archived SQL access identity changed.')
        hashes = re.findall(r"\*[A-F0-9]{40}", create)
        if len(hashes) != 1 or registry.get('auth') != hashlib.sha256(hashes[0].encode()).hexdigest():
            raise ValueError('The SQL password format in this backup is unsupported.')
        grants = registry.get('grants')
        if not isinstance(grants, dict) or len(grants) > 1000:
            raise ValueError('Invalid archived database grants.')
        for database, role in grants.items():
            sql_rules.identifier(database)
            if not database.startswith(username + '_') or role not in sql_rules.ROLES:
                raise ValueError('The backup contains unsupported SQL privileges.')
        entries[name] = {'hash': hashes[0], 'grants': grants, 'registry': registry}
    return entries


def summary(archive, username):
    users = metadata(archive, 'sql-users.json')
    mail = metadata(archive, 'mail.json')
    parsed = sql_entries(users, username) if users is not None else {}
    resources = mail.get('resources', {}) if isinstance(mail, dict) else {}
    result = {'sql_users': sorted(parsed), 'mailboxes': [], 'aliases': [], 'mail_domains': []}
    for kind, key in [('mailboxes', 'email'), ('aliases', 'source'), ('domains', 'name')]:
        values = resources.get(kind, [])
        if not isinstance(values, list) or len(values) > 1000:
            raise ValueError('Invalid archived mail inventory.')
        names = []
        for row in values:
            name = row.get(key) if isinstance(row, dict) else None
            mail_rules.domain(name) if kind == 'domains' else mail_rules.email(name)
            names.append(name)
        result['mail_domains' if kind == 'domains' else kind] = sorted(names)
    return result


class ResourceRestore:
    def __init__(self, manager, row, spec, archive, database_map, restore_access, restore_mail, replace,
                 mail_domain_scope=None):
        self.manager = manager
        self.agent = manager.agent
        self.spec = spec
        self.owner = {'id': spec.account_id, 'username': spec.username, 'primary_domain': spec.domain,
                      'package_snapshot': row.get('package_snapshot'), 'status': row.get('status', 'active')}
        self.source = source_account(archive, spec.username)
        if self.source.get('primary_domain') != spec.domain:
            raise ValueError('The backup primary domain does not match the destination account.')
        self.old_owner = {'id': self.source['id'], 'username': spec.username}
        self.replace = replace
        self.mail_domain_scope = mail_domain_scope
        self.database_map = {name: sql_rules.resource(spec.username, suffix) for name, suffix in database_map.items()}
        self.sql = sql_manager.Manager(self.agent, sql_rules)
        self.users = sql_entries(metadata(archive, 'sql-users.json'), spec.username) if restore_access else {}
        if any(entry['registry'].get('owner') != self.source['id'] for entry in self.users.values()):
            raise ValueError('Archived SQL resource owner does not match the backup account.')
        self.mail = None
        self.mail_data = None
        self.adopt_databases = set()
        self.user_plans = {}
        self.mail_plans = {}
        self.steps = {}
        self.receipt = manager.directory / 'resource-restore.json'
        self.agent.create_file(self.receipt, json.dumps({'steps': {}}), 0o600)
        if restore_mail:
            data = metadata(archive, 'mail.json')
            if not isinstance(data, dict) or not isinstance(data.get('registry'), dict) or not isinstance(data.get('resources'), dict):
                raise ValueError('The backup has no supported mail resource inventory.')
            self.mail_data = data
            self.mail = mail_manager.Manager(self.agent, mail_rules)
            if not self.mail.foundation(True):
                raise ValueError('The destination mail foundation must be healthy before recovery.')

    def transferable(self, registry):
        if registry.get('owner') == self.owner['id'] and registry.get('username') == self.owner['username']:
            return self.owner
        if (registry.get('owner') == self.source['id'] and registry.get('username') == self.owner['username']
                and self.source['id'] != self.owner['id']
                and self.agent.sql('SELECT COUNT(*) FROM hosting_accounts WHERE id=' + str(self.source['id'])) == '0'):
            return self.old_owner
        raise ValueError('A recovery resource belongs to another account.')

    def checkpoint(self, key, function):
        self.steps[key] = {'status': 'running'}
        self.manager.write_private(self.receipt, {'steps': self.steps})
        try:
            function()
        except Exception:
            self.steps[key] = {'status': 'failed'}
            self.manager.write_private(self.receipt, {'steps': self.steps})
            raise
        self.steps[key] = {'status': 'complete'}
        self.manager.write_private(self.receipt, {'steps': self.steps})

    def preflight(self, selected_mailboxes):
        for name, entry in self.users.items():
            previous = self.sql.registry['users'].get(name)
            count = self.sql.sql('SELECT COUNT(*) FROM mysql.user WHERE ' + self.sql.condition('User', name))
            if previous:
                owner = self.transferable(previous)
                self.sql.trusted_user(name, owner)
                if owner['id'] != self.owner['id']:
                    for database in previous['grants']:
                        if database not in entry['grants']:
                            raise ValueError('Retained SQL user ' + name + ' has access absent from this backup.')
                        registered = self.sql.registry['databases'].get(database)
                        if not registered:
                            raise ValueError('Retained SQL database ownership requires review.')
                        self.sql.trusted_database(database, self.transferable(registered))
                        self.adopt_databases.add(database)
                if previous['auth'] != entry['registry']['auth'] and not self.replace:
                    raise ValueError('SQL user ' + name + ' has a different password. Review credential replacement.')
            elif count != '0':
                raise ValueError('SQL user ' + name + ' exists outside this account registry.')
            grants = {}
            for source, role in entry['grants'].items():
                target = self.database_map.get(source, source)
                if source not in self.database_map:
                    registered = self.sql.registry['databases'].get(target)
                    if registered is None:
                        raise ValueError('Restore or map database ' + source + ' before restoring its user access.')
                    owner = self.transferable(registered)
                    self.sql.trusted_database(target, owner)
                    if owner['id'] != self.owner['id']:
                        self.adopt_databases.add(target)
                if previous and target in previous['grants'] and previous['grants'][target] != role and not self.replace:
                    raise ValueError('Database access differs for ' + name + '. Review access replacement.')
                grants[target] = role
            self.user_plans[name] = {**entry, 'previous': copy.deepcopy(previous), 'mapped_grants': grants}

        if self.mail is None:
            return
        expected_registry = self.mail_data['registry']
        merged_aliases = copy.deepcopy(self.mail.registry['aliases'])
        seen_addresses = set()
        if any(not isinstance(expected_registry.get(key), dict) for key in ('domains', 'mailboxes', 'aliases')):
            raise ValueError('Invalid archived mail resource registry.')
        for kind, plural, field in [('domain', 'domains', 'name'), ('mailbox', 'mailboxes', 'email'), ('alias', 'aliases', 'source')]:
            records = self.mail_data['resources'].get(plural)
            if not isinstance(records, list) or len(records) > 1000:
                raise ValueError('Invalid archived mail resource list.')
            names = set()
            for row in records:
                if not isinstance(row, dict):
                    raise ValueError('Invalid archived mail resource.')
                name = row.get(field)
                mail_rules.domain(name) if kind == 'domain' else mail_rules.email(name)
                if name in names:
                    raise ValueError('Duplicate archived mail resource.')
                names.add(name)
                if kind != 'domain':
                    if name in seen_addresses:
                        raise ValueError('An archived address is both a mailbox and an alias.')
                    seen_addresses.add(name)
                archived = expected_registry.get(plural, {}).get(name)
                if not isinstance(archived, dict) or archived.get('username') != self.owner['username'] or archived.get('owner') != self.source['id']:
                    raise ValueError('Archived mail ownership does not match the backup account.')
                domain = name if kind == 'domain' else name.split('@')[1]
                if self.mail_domain_scope is not None and domain != self.mail_domain_scope:
                    continue
                self.mail.owned_domain(domain, self.owner)
                previous = self.mail.registry[plural].get(name)
                actual = self.mail.actual(kind, name)
                if previous:
                    self.mail.trusted(kind, name, self.transferable(previous))
                elif actual or (kind != 'domain' and (
                        self.mail.actual('alias' if kind == 'mailbox' else 'mailbox', name)
                        or name in self.mail.registry['aliases' if kind == 'mailbox' else 'mailboxes'])):
                    raise ValueError('Mail resource ' + name + ' already exists outside the account registry.')
                if kind == 'domain':
                    if row.get('name') != domain or type(row.get('enabled')) not in (int, bool) or row['enabled'] not in (0, 1):
                        raise ValueError('Invalid archived mail domain routing.')
                    routing = archived.get('routing')
                    if routing not in ('local', 'external'):
                        raise ValueError('Invalid archived mail routing preference.')
                    if previous and previous['owner'] == self.owner['id'] and previous['routing'] != routing and not self.replace:
                        raise ValueError('Existing mail routing differs. Review routing replacement before recovery.')
                elif kind == 'mailbox':
                    local = name.split('@')[0]
                    hashed = mail_rules.password_hash(row.get('password'))
                    quota = row.get('quota_bytes')
                    if (row.get('domain') != domain or row.get('local_part') != local
                            or type(quota) is not int or not 1048576 <= quota <= 1048576**2
                            or quota != archived.get('quota_bytes')
                            or mail_rules.fingerprint(hashed) != archived.get('password_fingerprint')
                            or type(row.get('enabled')) not in (int, bool) or row['enabled'] not in (0, 1)):
                        raise ValueError('Archived mailbox credentials or quota changed.')
                    home = self.mail.mailbox_home(domain, local)
                    if not previous and (home.exists() or home.is_symlink()):
                        raise ValueError('Mailbox files for ' + name + ' already exist. Recover their ownership before retrying.')
                    if previous and previous['password_fingerprint'] != mail_rules.fingerprint(hashed) and not self.replace:
                        raise ValueError('Mailbox ' + name + ' has a different password. Review credential replacement.')
                    if name in selected_mailboxes and not (previous['enabled'] if previous else bool(row['enabled'])):
                        raise ValueError('Activate mailbox ' + name + ' before restoring its messages.')
                else:
                    destination = mail_rules.email(row.get('destination'))
                    if row.get('domain') != domain or row.get('enabled') not in (0, 1):
                        raise ValueError('Invalid archived alias.')
                    if previous and previous['destination'] != destination and not self.replace:
                        raise ValueError('Alias ' + name + ' has a different destination. Review routing replacement.')
                    merged_aliases[name] = {'destination': destination}
                self.mail_plans[(kind, name)] = {'row': row, 'previous': copy.deepcopy(previous), 'plural': plural,
                                               'routing': archived.get('routing') if kind == 'domain' else None}
        domain_states = {name: value['routing'] == 'local' and self.owner['status'] in ('active', 'ssl_pending')
                         for (kind, name), value in self.mail_plans.items() if kind == 'domain'}
        for (kind, name), value in self.mail_plans.items():
            if kind == 'domain':
                continue
            domain = name.split('@')[1]
            if domain not in domain_states:
                registered = self.mail.registry['domains'].get(domain)
                if registered is None:
                    raise ValueError('The archived mail domain is missing for ' + name + '.')
                self.mail.trusted('domain', domain, self.transferable(registered))
                if registered['owner'] != self.owner['id']:
                    raise ValueError('Recover the retained mail domain before its addresses.')
                domain_states[domain] = registered['actual_enabled']
            if name in selected_mailboxes and not domain_states[domain]:
                raise ValueError('Enable local routing for ' + domain + ' before restoring mailbox messages.')
        for name, value in merged_aliases.items():
            mail_rules.alias_loop(name, value['destination'], merged_aliases)
        snapshot = self.owner.get('package_snapshot') or {}
        snapshot = json.loads(snapshot) if isinstance(snapshot, str) else snapshot
        limit = snapshot.get('mailboxes_limit', 0)
        additions = sum(kind == 'mailbox' and value['previous'] is None for (kind, _), value in self.mail_plans.items())
        if type(limit) is not int or limit < 0:
            raise ValueError('Mailbox package limit requires review.')
        if limit:
            count = int(self.mail.sql('SELECT COUNT(*) FROM asdesk_mail.mailboxes m JOIN asdesk_mail.mail_domains d ON d.name=m.domain WHERE d.hosting_account_id=' + str(self.owner['id'])))
            adopted = sum(kind == 'mailbox' and bool(value['previous']) and value['previous']['owner'] != self.owner['id']
                          for (kind, _), value in self.mail_plans.items())
            if count + additions + adopted > limit:
                raise ValueError('The recovered mailboxes exceed the destination package limit.')
        for address in selected_mailboxes:
            if ('mailbox', address) not in self.mail_plans:
                raise ValueError('The selected mailbox is missing from the archived resource inventory.')

    def restore_sql(self):
        self.sql = sql_manager.Manager(self.agent, sql_rules)
        self.manager.write_private(self.manager.directory / 'sql-registry-before.json', self.sql.registry)
        for database in sorted(self.adopt_databases):
            self.sql.registry['databases'][database]['owner'] = self.owner['id']
            self.sql.save()
        for name, entry in self.user_plans.items():
            def apply(name=name, entry=entry):
                previous = entry['previous']
                literal = sql_rules.user_literal(name)
                self.manager.write_private(self.manager.directory / ('sql-user-before-' + name + '.json'),
                                           {'registry': previous, 'create': self.sql.sql('SHOW CREATE USER ' + literal) if previous else None})
                if previous is None:
                    self.sql.sql('CREATE USER ' + literal + " IDENTIFIED VIA mysql_native_password USING '" + entry['hash'] + "'")
                    self.sql.registry['users'][name] = {'owner': self.owner['id'], 'username': self.owner['username'],
                                                       'auth': hashlib.sha256(entry['hash'].encode()).hexdigest(), 'grants': {}}
                    self.sql.save()
                else:
                    if previous['auth'] != entry['registry']['auth']:
                        self.sql.sql('ALTER USER ' + literal + " IDENTIFIED VIA mysql_native_password USING '" + entry['hash'] + "'")
                        self.sql.registry['users'][name]['auth'] = hashlib.sha256(entry['hash'].encode()).hexdigest()
                    self.sql.registry['users'][name]['owner'] = self.owner['id']
                    self.sql.save()
                for database, role in entry['mapped_grants'].items():
                    self.sql.trusted_database(database, self.owner)
                    current = self.sql.registry['users'][name]['grants']
                    if database in current and current[database] != role:
                        self.sql.sql('REVOKE ALL PRIVILEGES ON ' + sql_rules.grant_identifier(database) + '.* FROM ' + literal)
                        del current[database]
                        self.sql.save()
                    self.sql.sql(sql_rules.grant_sql(database, name, role))
                    current[database] = role
                    self.sql.save()
                self.sql.trusted_user(name, self.owner)
                if previous and (previous['auth'] != entry['registry']['auth']
                                 or any(previous['grants'].get(database) != role for database, role in entry['mapped_grants'].items())):
                    self.sql.disconnect(name)
            self.checkpoint('sql-user:' + name, apply)
        self.sql.inventory()
        return 'SQL users and mapped database grants restored and verified.'

    def restore_mail(self):
        mail = self.mail
        self.manager.write_private(self.manager.directory / 'mail-registry-before.json', mail.registry)
        for (kind, name), entry in self.mail_plans.items():
            def apply(kind=kind, name=name, entry=entry):
                row, previous, plural = entry['row'], entry['previous'], entry['plural']
                domain = name if kind == 'domain' else name.split('@')[1]
                if previous:
                    if kind == 'domain':
                        enabled = entry['routing'] == 'local' and self.owner['status'] in ('active', 'ssl_pending')
                        mail.sql('UPDATE asdesk_mail.mail_domains SET hosting_account_id=' + str(self.owner['id'])
                                 + ',enabled=' + str(int(enabled)) + ',updated_at=UTC_TIMESTAMP() WHERE ' + mail.condition('name', name))
                        mail.registry[plural][name].update(owner=self.owner['id'], routing=entry['routing'], actual_enabled=enabled)
                        mail.save()
                    else:
                        mail.registry[plural][name]['owner'] = self.owner['id']
                        mail.save()
                    if kind == 'mailbox' and previous['password_fingerprint'] != mail_rules.fingerprint(row['password']):
                        self.manager.write_private(self.manager.directory / ('mailbox-before-' + hashlib.sha256(name.encode()).hexdigest() + '.json'),
                                                   mail.actual('mailbox', name))
                        mail.sql('UPDATE asdesk_mail.mailboxes SET password=' + mail.quote(row['password'])
                                 + ',updated_at=UTC_TIMESTAMP() WHERE ' + mail.condition('email', name))
                        mail.registry[plural][name]['password_fingerprint'] = mail_rules.fingerprint(row['password'])
                        mail.save()
                        mail.change_connections(name)
                    elif kind == 'alias' and previous['destination'] != row['destination']:
                        mail.sql('UPDATE asdesk_mail.mail_aliases SET destination=' + mail.quote(row['destination'])
                                 + ',updated_at=UTC_TIMESTAMP() WHERE ' + mail.condition('source', name))
                        mail.registry[plural][name]['destination'] = row['destination']
                        mail.save()
                elif kind == 'domain':
                    enabled = entry['routing'] == 'local' and self.owner['status'] in ('active', 'ssl_pending')
                    mail.sql_insert('mail_domains', {'name': name, 'hosting_account_id': self.owner['id'], 'enabled': int(enabled)})
                    mail.registry['domains'][name] = {'owner': self.owner['id'], 'username': self.owner['username'],
                                                      'routing': entry['routing'], 'actual_enabled': enabled}
                    mail.save()
                else:
                    parent, _ = mail.trusted('domain', domain, self.owner)
                    if kind == 'mailbox':
                        local = name.split('@')[0]
                        home = mail.make_home(domain, local)
                        mail.sql_insert('mailboxes', {'email': name, 'domain': domain, 'local_part': local, 'password': row['password'],
                                                     'home': str(home), 'quota_bytes': row['quota_bytes'], 'enabled': int(bool(row['enabled']))})
                        mail.registry['mailboxes'][name] = {'owner': self.owner['id'], 'username': self.owner['username'], 'email': name,
                            'domain': domain, 'home': str(home), 'quota_bytes': row['quota_bytes'], 'enabled': bool(row['enabled']),
                            'password_fingerprint': mail_rules.fingerprint(row['password'])}
                    else:
                        mail.sql_insert('mail_aliases', {'source': name, 'domain': domain, 'destination': row['destination'],
                                                       'enabled': int(bool(row['enabled']))})
                        mail.registry['aliases'][name] = {'owner': self.owner['id'], 'username': self.owner['username'], 'domain': domain,
                                                         'destination': row['destination'], 'enabled': bool(row['enabled'])}
                    mail.save()
                mail.trusted(kind, name, self.owner)
            self.checkpoint(kind + ':' + name, apply)
        mail.routing_config(self.manager.directory)
        mail.snapshot()
        return 'Mail domains, mailbox credentials, quotas, and aliases recovered and verified.'

    def verify(self):
        checks = {}
        for name in self.user_plans:
            self.sql.trusted_user(name, self.owner)
            checks['sql-user:' + name] = 'verified'
        if self.mail:
            for kind, name in self.mail_plans:
                self.mail.trusted(kind, name, self.owner)
                checks[kind + ':' + name] = 'verified'
        return checks
