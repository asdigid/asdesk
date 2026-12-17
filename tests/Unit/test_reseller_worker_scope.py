import importlib.util
import json
from pathlib import Path
import sqlite3
import unittest
from unittest.mock import patch

scope_path = Path(__file__).resolve().parents[2] / 'server-agent' / 'mail_scope.py'
spec = importlib.util.spec_from_file_location('reseller_worker_scope', scope_path)
scope = importlib.util.module_from_spec(spec)
spec.loader.exec_module(scope)


class Database:
    def __init__(self):
        self.connection = sqlite3.connect(':memory:')
        self.connection.create_function('JSON_CONTAINS', 2, lambda values, value: int(
            values is not None and json.loads(value) in json.loads(values)))
        self.connection.executescript("""
            CREATE TABLE users (id INT, is_active INT, is_admin INT, linux_hosting_account_id INT);
            CREATE TABLE hosting_accounts (id INT, reseller_id INT, login_user_id INT, status TEXT);
            CREATE TABLE hosting_feature_sets (id INT, capabilities TEXT);
            CREATE TABLE resellers (id INT, login_user_id INT, hosting_account_id INT,
                is_active INT, login_enabled INT, hosting_feature_set_id INT, privileges TEXT);
            CREATE TABLE asdig_panel_feature_settings (id INT, resellers_enabled INT, reseller_ssh_enabled INT DEFAULT 0,
                reseller_package_assignment_enabled INT DEFAULT 0);
            INSERT INTO users VALUES (1, 1, 0, NULL), (2, 1, 0, NULL);
            INSERT INTO hosting_accounts VALUES (10, 5, NULL, 'active'), (11, 6, NULL, 'active'),
                (12, NULL, 2, 'active');
            INSERT INTO resellers VALUES (5, 1, NULL, 1, 1, NULL, '["dns_edit","ssl","backup"]'),
                (6, NULL, 12, 1, 1, NULL, '["ssl"]');
        """)

    def sql(self, query):
        row = self.connection.execute(query).fetchone()
        return str(row[0]) if row else ""

    @staticmethod
    def sql_text(value):
        return "'" + value.replace("'", "''") + "'"


class ResellerWorkerScopeTest(unittest.TestCase):
    def test_scope_follows_ownership_feature_sets_and_the_global_switch(self):
        database = Database()
        self.addCleanup(database.connection.close)
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'dns_edit'))
        self.assertFalse(scope.authorized_reseller(database, 1, 11, 'ssl'))
        self.assertTrue(scope.authorized_reseller(database, 2, 11, 'ssl'))
        self.assertFalse(scope.authorized_reseller(database, 2, 11, 'dns_edit'))

        database.connection.executescript("""
            INSERT INTO hosting_feature_sets VALUES (1, '["ssl"]');
            UPDATE resellers SET hosting_feature_set_id=1 WHERE id=5;
        """)
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'dns_edit'))
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'ssl'))
        database.connection.execute("INSERT INTO asdig_panel_feature_settings (id, resellers_enabled) VALUES (1, 0)")
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'ssl'))

    def test_contact_edits_check_ownership_and_the_current_privilege(self):
        database = Database()
        self.addCleanup(database.connection.close)
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'contact', allow_suspended=True))
        database.connection.execute('UPDATE resellers SET privileges=? WHERE id=5', ('["contact"]',))
        database.connection.execute("UPDATE hosting_accounts SET status='suspended' WHERE id=10")
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'contact', allow_suspended=True))
        self.assertFalse(scope.authorized_reseller(database, 2, 10, 'contact', allow_suspended=True))

    def test_pending_account_ssh_uses_the_current_feature_set(self):
        database = Database()
        self.addCleanup(database.connection.close)
        database.connection.executescript("""
            UPDATE hosting_accounts SET status='pending' WHERE id=10;
            INSERT INTO hosting_feature_sets VALUES (1, '["create","ssh"]');
            UPDATE resellers SET hosting_feature_set_id=1 WHERE id=5;
        """)
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'create', allow_pending=True))
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'ssh', allow_pending=True))
        self.assertFalse(scope.authorized_reseller(database, 2, 10, 'ssh', allow_pending=True))
        database.connection.execute("UPDATE hosting_feature_sets SET capabilities=? WHERE id=1", ('["create"]',))
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'ssh', allow_pending=True))

    def test_global_ssh_keeps_account_scope_and_can_be_disabled(self):
        database = Database()
        self.addCleanup(database.connection.close)
        database.connection.execute("INSERT INTO asdig_panel_feature_settings (id, resellers_enabled, reseller_ssh_enabled) VALUES (1, 1, 1)")
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'ssh', allow_pending=True))
        self.assertFalse(scope.authorized_reseller(database, 2, 10, 'ssh', allow_pending=True))
        database.connection.execute("UPDATE asdig_panel_feature_settings SET reseller_ssh_enabled=0")
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'ssh', allow_pending=True))

    def test_global_package_assignment_keeps_account_scope(self):
        database = Database()
        self.addCleanup(database.connection.close)
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'package'))
        database.connection.execute(
            "INSERT INTO asdig_panel_feature_settings (id, resellers_enabled, reseller_package_assignment_enabled) VALUES (1, 1, 1)")
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'package'))
        self.assertFalse(scope.authorized_reseller(database, 2, 10, 'package'))
        database.connection.execute("UPDATE asdig_panel_feature_settings SET reseller_package_assignment_enabled=0")
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'package'))

    def test_revoked_login_or_reassigned_account_blocks_execution(self):
        database = Database()
        self.addCleanup(database.connection.close)
        self.assertTrue(scope.authorized_reseller(database, 1, 10, 'backup'))
        database.connection.execute("UPDATE resellers SET login_enabled=0 WHERE id=5")
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'backup'))
        database.connection.executescript("""
            UPDATE resellers SET login_enabled=1 WHERE id=5;
            UPDATE hosting_accounts SET reseller_id=6 WHERE id=10;
        """)
        self.assertFalse(scope.authorized_reseller(database, 1, 10, 'backup'))

    def test_certificate_worker_checks_current_scope_and_rejects_cross_website_references(self):
        database = Database()
        self.addCleanup(database.connection.close)
        database.connection.executescript("""
            ALTER TABLE hosting_accounts ADD COLUMN primary_domain TEXT;
            UPDATE hosting_accounts SET primary_domain='assigned.example.net' WHERE id=10;
            CREATE TABLE hosting_domains (id INT, hosting_account_id INT, name TEXT, kind TEXT, status TEXT);
            INSERT INTO hosting_domains VALUES (30, 10, 'addon.example.net', 'addon', 'active'),
                (31, 11, 'other.example.net', 'addon', 'active');
            CREATE TABLE server_settings_operations (id INT, requested_by INT, action TEXT, status TEXT, payload TEXT);
        """)
        database.trusted_chain = lambda path: None
        worker_path = scope_path.with_name('server_settings.py')
        spec = importlib.util.spec_from_file_location('certificate_worker_scope', worker_path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        worker = module.Worker.__new__(module.Worker)
        worker.a = database
        delegated = {'reseller_account': 10, 'reseller_target': 'site-30', 'reseller_hostname': 'addon.example.net'}
        database.connection.execute('INSERT INTO server_settings_operations VALUES (?, ?, ?, ?, ?)',
                                    (20, 1, 'ssl_generate', 'succeeded', json.dumps(delegated)))
        with patch.object(module, 'ROOT', scope_path.parent):
            generation = {**delegated, 'hostname': 'addon.example.net', 'kind': 'csr'}
            self.assertEqual(worker.authorize_reseller_certificate(1, 'ssl_generate', generation),
                             {'hostname': 'addon.example.net', 'kind': 'csr'})
            preview = {**delegated, 'target': 'site-30', 'source': 'generated', 'generated': 20}
            self.assertEqual(worker.authorize_reseller_certificate(1, 'ssl_preview', preview),
                             {'target': 'site-30', 'source': 'generated', 'generated': 20})
            with self.assertRaises(ValueError):
                worker.authorize_reseller_certificate(1, 'ssl_preview', {**preview, 'target': 'site-31'})
            with self.assertRaises(ValueError):
                worker.authorize_reseller_certificate(1, 'ssl_preview', {
                    **preview, 'target': 'account-10', 'reseller_target': 'account-10',
                    'reseller_hostname': 'assigned.example.net',
                })
            database.connection.execute('UPDATE hosting_accounts SET reseller_id=6 WHERE id=10')
            with self.assertRaises(ValueError):
                worker.authorize_reseller_certificate(1, 'ssl_generate', generation)
