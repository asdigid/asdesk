import importlib.util
import json
from pathlib import Path
from types import SimpleNamespace
import tempfile
import unittest
from unittest.mock import Mock, patch

specification = importlib.util.spec_from_file_location('owned_account_deletion', Path(__file__).resolve().parents[2] / 'server-agent/account_deletion.py')
delete = importlib.util.module_from_spec(specification)
specification.loader.exec_module(delete)


class AccountDeletionTest(unittest.TestCase):
    def cleanup(self, directory):
        agent = Mock()
        agent.STATE = directory
        agent.sql_text.side_effect = repr
        agent.sql.return_value = '0'
        manager = Mock(agent=agent, directory=directory, configuration={'protected_domains': []})
        account = SimpleNamespace(account_id=7, username='client', domain='client.example')
        return delete.Cleanup(manager, {}, account, Mock())

    def test_owned_sql_is_deleted_but_foreign_grants_preserve_shared_database_and_user(self):
        registry = {'databases': {'client_private': {'owner': 7}, 'client_shared': {'owner': 7}, 'other_db': {'owner': 8}}, 'users': {
            'client_private_user': {'owner': 7, 'grants': {'client_private': 'full'}},
            'client_shared_user': {'owner': 7, 'grants': {'client_shared': 'read', 'other_db': 'read'}},
            'other_user': {'owner': 8, 'grants': {'client_shared': 'read'}},
        }}
        self.assertEqual(({'client_private'}, {'client_private_user'}, {'client_shared'}, {'client_shared_user'}), delete.sql_selection(registry, 7))

    def test_external_alias_preserves_its_owned_destination_and_routing_domain(self):
        registry = {'domains': {'client.example': {'owner': 7}}, 'mailboxes': {
            'shared@client.example': {'owner': 7, 'domain': 'client.example'},
            'private@client.example': {'owner': 7, 'domain': 'client.example'},
        }, 'aliases': {'outside@other.example': {'owner': 8, 'domain': 'other.example', 'destination': 'shared@client.example'}}}
        self.assertEqual((set(), {'private@client.example'}, set(), {'client.example'}, {'shared@client.example'}), delete.mail_selection(registry, 7))

    def test_delegation_to_another_owner_preserves_both_endpoints(self):
        registry = {'domains': {'client.example': {'owner': 7}}, 'mailboxes': {
            'a@client.example': {'owner': 7, 'domain': 'client.example'},
            'b@client.example': {'owner': 7, 'domain': 'client.example'},
        }, 'aliases': {}}
        entries = [{'owner': 7, 'source': 'a@client.example', 'delegate': 'b@client.example'},
                   {'owner': 8, 'source': 'b@client.example', 'delegate': 'outside@other.example'}]
        self.assertEqual((set(), set(), set(), {'client.example'}, {'a@client.example', 'b@client.example'}), delete.mail_selection(registry, 7, entries))

    def test_unverified_backup_prevents_sql_deletion(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.sql = Mock()
            cleanup.sql_databases = {'client_private'}
            with self.assertRaisesRegex(ValueError, 'verified account backup'):
                cleanup.remove_sql()
            cleanup.sql.delete_database.assert_not_called()

    def test_backup_checksum_failure_does_not_allow_resource_cleanup(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            cleanup = self.cleanup(directory)
            target = directory / 'account.tar.gz'
            target.write_bytes(b'archive')
            (directory / 'backup-result.json').write_text(json.dumps({'sha256': 'incorrect', 'bytes': 7}))
            cleanup.m.operation = {'requested_by': 4}
            cleanup.m.dns = None
            cleanup.a.sql.side_effect = ['42', '']
            backups, archive, backup_manager = Mock(), Mock(), Mock()
            backups.digest.return_value = 'actual'
            archive.resolve_receipt.return_value = target
            backup_manager.get.return_value = {}
            backup_manager.directory_for.return_value = directory
            with patch.object(delete, 'load', side_effect=[backups, archive]), \
                    patch.object(delete, 'type', return_value=Mock(return_value=backup_manager), create=True), \
                    self.assertRaisesRegex(ValueError, 'could not be verified'):
                cleanup.backup({})
            self.assertIn("status='failed'", cleanup.a.sql.call_args.args[0])
            self.assertFalse(cleanup.backup_verified)
            self.assertFalse(cleanup.destructive_started)

    def test_sql_cleanup_deletes_owned_database_before_empty_user(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.backup_verified = True
            cleanup.sql = Mock()
            cleanup.sql.registry = {'databases': {'client_db': {'owner': 7}}, 'users': {'client_user': {'owner': 7}}}
            cleanup.sql_databases, cleanup.sql_users = {'client_db'}, {'client_user'}
            events = []
            def drop_database(*args):
                events.append('database')
                del cleanup.sql.registry['databases']['client_db']
            cleanup.sql.delete_database.side_effect = drop_database
            cleanup.sql.trusted_user.return_value = {'grants': {}}
            cleanup.sql.r.user_literal.return_value = "'client_user'@'localhost'"
            def sql(query):
                if query.startswith('DROP USER'):
                    events.append('user')
                return '0'
            cleanup.sql.condition.return_value = "User=\'client_user\'"
            cleanup.sql.sql.side_effect = sql
            cleanup.remove_sql()
            self.assertEqual(['database', 'user'], events)
            self.assertEqual({'databases': {}, 'users': {}}, cleanup.sql.registry)
            self.assertTrue(cleanup.destructive_started)

    def test_recovery_marks_interrupted_deletion_failed_without_replaying_it(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.a.sql.side_effect = ['19', None]
            delete.recover(cleanup.m)
            update = cleanup.a.sql.call_args.args[0]
            self.assertIn("status='failed'", update)
            self.assertIn('no automatic deletion retry', update)
            cleanup.a.run.assert_not_called()

    def test_mail_cleanup_removes_alias_before_mailbox_and_domain(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.backup_verified = True
            cleanup.mail = Mock()
            cleanup.delegates = Mock(state={'entries': {}})
            cleanup.aliases = {'alias@client.example'}
            cleanup.boxes = {'box@client.example'}
            cleanup.mail_domains = {'client.example'}
            cleanup.mail.registry = {
                'domains': {'client.example': {'owner': 7}},
                'mailboxes': {'box@client.example': {'owner': 7}},
                'aliases': {'alias@client.example': {'owner': 7}},
            }
            cleanup.mail.trusted.return_value = ({'owner': 7}, {})
            cleanup.mail.condition.side_effect = lambda column, value: column + '=' + repr(value)
            events = []
            def query(sql):
                if sql.startswith('DELETE FROM'):
                    events.append(sql.split()[2])
                return '0'
            cleanup.mail.sql.side_effect = query
            cleanup.remove_mail()
            self.assertEqual(['asdig_mail.mail_aliases', 'asdig_mail.mailboxes', 'asdig_mail.mail_domains'], events)
            cleanup.mail.archive_mailbox.assert_called_once()
            cleanup.mail.quarantine.assert_called_once()
            self.assertEqual({'domains': {}, 'mailboxes': {}, 'aliases': {}}, cleanup.mail.registry)

    def test_sql_access_change_stops_user_deletion(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.backup_verified = True
            cleanup.sql = Mock()
            cleanup.sql_users = {'client_user'}
            cleanup.sql.trusted_user.return_value = {'grants': {'other_db': 'read'}}
            with self.assertRaisesRegex(ValueError, 'access changed'):
                cleanup.remove_sql()
            cleanup.sql.sql.assert_not_called()

    def test_shared_mail_proxy_and_protected_manage_hostname_are_preserved(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.kept_domains = {'client.example'}
            cleanup.m.configuration = {'protected_domains': ['manage.client.example']}
            before = '# ASDIG global service proxies v1\n' + ''.join('server {\n    server_name ' + name + ';\n}\n' for name in ('manage.client.example', 'mail.client.example', 'cpanel.client.example'))
            proxy = Mock()
            proxy.read_config.return_value = before
            with patch.object(delete, 'ROOT', Path(temporary)), patch.object(Path, 'exists', return_value=True), patch.object(delete, 'load', return_value=proxy):
                cleanup.prepare_proxies()
            self.assertIn('manage.client.example', cleanup.proxy_after)
            self.assertIn('mail.client.example', cleanup.proxy_after)
            self.assertNotIn('cpanel.client.example', cleanup.proxy_after)

    def test_proxy_ownership_lookup_avoids_connection_collation_and_preserves_shared_host(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            cleanup.spec.domain = 'kerja.site'
            proxy = Mock()
            proxy.read_config.return_value = '# ASDIG global service proxies v1\nserver {\n    server_name manage.kerja.site;\n}\n'
            queries = []
            def query(statement):
                queries.append(statement)
                if 'CONVERT(' in statement or 'CAST(LOWER(' not in statement:
                    raise ValueError('Illegal mix of collations')
                return '0' if 'FROM hosting_accounts' in statement else '1'
            cleanup.a.sql.side_effect = query
            with patch.object(delete, 'ROOT', Path(temporary)), patch.object(Path, 'exists', return_value=True), patch.object(delete, 'load', return_value=proxy):
                cleanup.prepare_proxies()
            self.assertEqual(2, len(queries))
            self.assertTrue(all('0x6b65726a612e73697465' in statement for statement in queries))
            self.assertIsNone(cleanup.proxy_after)
            cleanup.a.sql_text.assert_not_called()

    def test_generated_aliases_for_other_accounts_are_preserved(self):
        with tempfile.TemporaryDirectory() as temporary:
            cleanup = self.cleanup(Path(temporary))
            before = '# ASDIG global service proxies v1\n' + ''.join('server {\n    server_name ' + name + ';\n}\n' for name in ('manage.client.example', 'mail.client.example', 'manage.other.example'))
            proxy = Mock()
            proxy.read_config.return_value = before
            with patch.object(delete, 'ROOT', Path(temporary)), patch.object(Path, 'exists', return_value=True), patch.object(delete, 'load', return_value=proxy):
                cleanup.prepare_proxies()
            self.assertNotIn('manage.client.example', cleanup.proxy_after)
            self.assertNotIn('mail.client.example', cleanup.proxy_after)
            self.assertIn('manage.other.example', cleanup.proxy_after)


if __name__ == '__main__':
    unittest.main()
