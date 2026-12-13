"""Explicit same-owner folder delegates and SQL-backed SMTP sender authorization."""
import copy
import hashlib
import json
import os
import re
from pathlib import Path
import secrets

FOLDERS = ('INBOX', 'Sent', 'Drafts', 'Templates')
READ = ['lookup', 'read']
WRITE = ['lookup', 'read', 'write', 'write-seen', 'write-deleted', 'insert', 'expunge']
BASE_QUERY = "SELECT owner FROM sender_lookup WHERE sender='%s'"
SENDER_FILE = Path('/etc/asdesk-mail/postfix-senders.cf')
CREDENTIALS = Path('/etc/asdesk-mail/credentials.json')


def rights(entry, folder):
    return (READ if entry['access'] == 'read' else WRITE)[:] if entry and folder in entry['folders'] else []


def request(rules, source, delegate, folders, access, send_as):
    rules.email(source)
    rules.email(delegate)
    if source == delegate:
        raise ValueError('A mailbox cannot delegate to itself.')
    if not isinstance(folders, list) or len(folders) > len(FOLDERS) or len(set(folders)) != len(folders) or any(folder not in FOLDERS for folder in folders):
        raise ValueError('Select only Inbox, Sent, Drafts and/or Templates.')
    if access not in ('read', 'write') or type(send_as) is not bool or (not folders and not send_as):
        raise ValueError('Select a folder or send-as permission and a valid access level.')
    return {'source': source, 'delegate': delegate, 'folders': sorted(folders), 'access': access, 'send_as': send_as}


def sender_query(entries, rules):
    clauses = [BASE_QUERY]
    for entry in sorted(entries.values(), key=lambda value: (value['source'], value['delegate'])):
        if not entry['send_as']:
            continue
        source = rules.email(entry['source']).encode().hex()
        delegate = rules.email(entry['delegate']).encode().hex()
        clauses.append("SELECT d.owner FROM sender_lookup s JOIN sender_lookup d ON d.sender=0x" + delegate + " AND d.owner=d.sender WHERE s.sender='%s' AND s.owner=s.sender AND s.sender=0x" + source)
    return ' UNION '.join(clauses)


def acl_rights(raw, delegate):
    entries = json.loads(raw or '[]')
    if not isinstance(entries, list):
        raise ValueError('Unexpected Dovecot ACL response.')
    matches = [entry for entry in entries if entry.get('id') == 'user=' + delegate]
    if len(matches) > 1 or (matches and matches[0].get('global') not in ('', '0', 0, False, None)):
        raise ValueError('Global or ambiguous mailbox ACL requires review.')
    value = matches[0].get('rights', '') if matches else ''
    result = value.split() if isinstance(value, str) else value
    if not isinstance(result, list) or any(not isinstance(value, str) for value in result):
        raise ValueError('Unexpected Dovecot ACL rights.')
    return sorted(result)


class Delegates:
    def __init__(self, manager, command):
        self.m = manager
        self.run = command
        self.path = manager.root / 'delegates.json'
        if self.path.exists():
            manager.a.root_owned(self.path, True)
            self.state = json.loads(self.path.read_text())
        else:
            self.state = {'version': 1, 'entries': {}}
        if set(self.state) != {'version', 'entries'} or self.state['version'] != 1 or not isinstance(self.state['entries'], dict) or len(self.state['entries']) > 1000:
            raise ValueError('Mail delegation registry requires review.')
        for key, entry in self.state['entries'].items():
            if set(entry) != {'source', 'delegate', 'owner', 'folders', 'access', 'send_as'} or type(entry['owner']) is not int:
                raise ValueError('Unexpected registered mail delegate.')
            request(manager.r, entry['source'], entry['delegate'], entry['folders'], entry['access'], entry['send_as'])
            if key != entry['source'] + '>' + entry['delegate']:
                raise ValueError('Mail delegation registry identity differs.')

    def details(self, source):
        entries = sorted([entry for entry in self.state['entries'].values() if entry['source'] == source], key=lambda value: value['delegate'])
        return {'delegates': entries, 'delegation_revision': self.m.r.signature(entries)}

    def assert_unused(self, mailbox=None, domain=None):
        for entry in self.state['entries'].values():
            if mailbox in (entry['source'], entry['delegate']) or (domain and any(value.split('@')[1] == domain for value in (entry['source'], entry['delegate']))):
                raise ValueError('Revoke panel-managed mailbox delegates before suspending, removing or changing local routing for this resource.')

    def get_acl(self, source, delegate, folder):
        return acl_rights(self.run(['/usr/bin/doveadm', '-f', 'json', 'acl', 'get', '-u', source, folder]), delegate)

    def set_acl(self, source, delegate, folder, values):
        if values:
            self.run(['/usr/bin/doveadm', 'acl', 'set', '-u', source, folder, 'user=' + delegate, *values])
        else:
            self.run(['/usr/bin/doveadm', 'acl', 'delete', '-u', source, folder, 'user=' + delegate])

    def publish(self, path, content, mode, uid=0, gid=0):
        temporary = path.with_name('.' + path.name + '-' + secrets.token_hex(8))
        try:
            self.m.a.create_file(temporary, content, mode)
            os.chmod(temporary, mode)
            os.chown(temporary, uid, gid)
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)

    def apply(self, action, data, owner, journal):
        source, delegate = self.m.r.email(data['name']), self.m.r.email(data['delegate'])
        if data['delegation_revision'] != self.details(source)['delegation_revision']:
            raise ValueError('Delegates changed since review. Refresh this mailbox before continuing.')
        source_meta, _ = self.m.trusted('mailbox', source, owner)
        delegate_meta, _ = self.m.trusted('mailbox', delegate, owner)
        for meta in (source_meta, delegate_meta):
            domain, _ = self.m.trusted('domain', meta['domain'], owner)
            if not meta['enabled'] or not domain['actual_enabled'] or domain['routing'] != 'local':
                raise ValueError('Both mailboxes must be active in local mail domains of the same hosting owner.')
        if source == delegate:
            raise ValueError('A mailbox cannot delegate to itself.')
        plugins = set(self.run(['/usr/bin/doveconf', '-f', 'protocol=imap', '-h', 'mail_plugins']).split())
        if not {'acl', 'imap_acl'}.issubset(plugins):
            raise ValueError('Enable and verify Dovecot shared-folder support first.')
        key = source + '>' + delegate
        previous = self.state['entries'].get(key)
        if action == 'mailbox_delegate_revoke':
            if not previous:
                raise ValueError('This delegate is not panel-managed. External grants require review.')
            desired = None
        else:
            desired = {**request(self.m.r, source, delegate, data['folders'], data['access'], data['send_as']), 'owner': owner['id']}
        # Preserve legacy Inbox/Sent adoption; optional folders are touched only
        # when selected now or previously managed for this delegate.
        folders = sorted({'INBOX', 'Sent'} | set((previous or {}).get('folders', [])) | set((desired or {}).get('folders', [])))
        existing = set(self.run(['/usr/bin/doveadm', 'mailbox', 'list', '-u', source]).splitlines())
        missing = sorted(set((desired or {}).get('folders', [])) - existing)
        self.m.a.create_file(journal / 'delegation-folders.json', json.dumps({'existing': sorted(existing & set(FOLDERS)), 'create': missing}), 0o600)
        for folder in missing:
            self.run(['/usr/bin/doveadm', 'mailbox', 'create', '-u', source, folder])
        if missing:
            verified = set(self.run(['/usr/bin/doveadm', 'mailbox', 'list', '-u', source]).splitlines())
            if not set(missing).issubset(verified):
                raise ValueError('Selected shared folders could not be created. Review the mailbox before retrying.')
            existing = verified
        folders = [folder for folder in folders if folder in existing]
        before = {folder: self.get_acl(source, delegate, folder) for folder in folders}
        if previous and any(before[folder] != sorted(rights(previous, folder)) for folder in folders if folder in {'INBOX', 'Sent'} or folder in previous['folders']):
            raise ValueError('This delegate’s folder permissions changed outside the panel. Review them before overwriting.')
        after = copy.deepcopy(self.state)
        if desired:
            after['entries'][key] = desired
        else:
            del after['entries'][key]
        if len(after['entries']) > 1000:
            raise ValueError('Delegation registry capacity reached; no change was applied.')
        before_query = sender_query(self.state['entries'], self.m.r)
        after_query = sender_query(after['entries'], self.m.r)
        map_before = None
        map_info = None
        map_changed = before_query != after_query
        if map_changed:
            self.m.a.root_owned(SENDER_FILE)
            credentials = CREDENTIALS
            self.m.a.root_owned(credentials, True)
            secret = json.loads(credentials.read_text())['map_password']
            expected = self.m.setup.cfg.lookup(secret, before_query)
            map_before = SENDER_FILE.read_text()
            if map_before != expected:
                raise ValueError('SMTP sender map has manual changes. Review/adopt those grants before panel send-as management.')
            map_info = SENDER_FILE.stat()
            if map_info.st_mode & 0o007:
                raise ValueError('SMTP credential file permissions require review.')
            hashes = self.m.registry['config_hashes']
            if str(SENDER_FILE) in hashes and hashes[str(SENDER_FILE)] != hashlib.sha256(map_before.encode()).hexdigest():
                raise ValueError('Managed sender map changed outside the panel.')
            map_after = self.m.setup.cfg.lookup(secret, after_query)
            self.m.a.create_file(journal / 'sender-map-before.cf', map_before, 0o600)
        self.m.a.create_file(journal / 'delegation-before.json', json.dumps({'state': self.state, 'acl': before}), 0o600)
        old_registry = copy.deepcopy(self.m.registry)
        old_state = copy.deepcopy(self.state)
        try:
            if map_changed:
                self.publish(SENDER_FILE, map_after, map_info.st_mode & 0o777, map_info.st_uid, map_info.st_gid)
                self.run(['/usr/sbin/postfix', 'check'])
                mapped = set(re.split(r'[,\s]+', self.run(['/usr/sbin/postmap', '-q', source, 'mysql:' + str(SENDER_FILE)])))
                if source not in mapped or (delegate in mapped) != bool(desired and desired['send_as']):
                    raise ValueError('SMTP authorization verification failed. An external send-as grant may require review.')
            for folder in folders:
                values = rights(desired, folder)
                if before[folder] != sorted(values):
                    self.set_acl(source, delegate, folder, values)
                if self.get_acl(source, delegate, folder) != sorted(values):
                    raise ValueError('Folder permission verification failed.')
            # Close existing sessions when a delegate is removed or permissions change.
            self.m.change_connections(delegate)
            if map_changed:
                self.m.registry['config_hashes'][str(SENDER_FILE)] = hashlib.sha256(map_after.encode()).hexdigest()
                self.m.save()
            self.publish(self.path, json.dumps(after), 0o600)
            self.state = after
        except Exception as original:
            failures = []
            for folder in folders:
                try:
                    if self.get_acl(source, delegate, folder) != before[folder]:
                        self.set_acl(source, delegate, folder, before[folder])
                except Exception:
                    failures.append(folder)
            if map_changed:
                try:
                    self.publish(SENDER_FILE, map_before, map_info.st_mode & 0o777, map_info.st_uid, map_info.st_gid)
                    self.run(['/usr/sbin/postfix', 'reload'])
                    self.m.registry = old_registry
                    self.m.save()
                except Exception:
                    failures.append('SMTP map')
            self.state = old_state
            if failures:
                raise RuntimeError('Delegation rollback requires root review: ' + ', '.join(failures)) from original
            raise
