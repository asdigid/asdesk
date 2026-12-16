import importlib.util
from pathlib import Path
import sqlite3
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2] / 'server-agent'


def load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


domains = load('domain_worker_authorization', ROOT / 'domains.py')


class DomainWorkerAuthorizationTest(unittest.TestCase):
    def test_custom_document_root_is_used_for_website_files_and_probe_cleanup(self):
        parent = SimpleNamespace(account_id=41, username='asdig', domain='asdig.id', php='8.4', socket='/test.sock')
        row = {
            'id': 52, 'hosting_account_id': 41, 'kind': 'subdomain', 'name': 'pos.asdig.id',
            'document_root': '/home/asdig/domains/pos/public', 'php_version': '8.4', 'ssl_requested': True,
        }
        configuration = {'protected_domains': []}
        plan = domains.plan(row, parent, configuration, 1001, 1001, allow_custom=True)
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = Mock()
        worker.a.website_starter_page.return_value = 'Welcome'

        for action in ('create', 'remove-probe'):
            worker.user_files(plan, action, 'probe.php')
            self.assertEqual(
                ['/home/asdig', 'domains/pos/public', action, 'probe.php'],
                worker.a.run.call_args.args[0][-6:-2],
            )

        with self.assertRaisesRegex(ValueError, 'Unsafe custom document root'):
            domains.plan(dict(row, document_root='/home/asdig/domains/pos/../other'), parent,
                         configuration, 1001, 1001, allow_custom=True)

    def test_edit_probe_uses_the_validated_custom_document_root(self):
        actions = load('domain_actions_for_test', ROOT / 'domain_actions.py')
        operation = actions.DomainActions.__new__(actions.DomainActions)
        operation.m = domains
        operation.a = Mock()
        website = {'username': 'asdig', 'label': 'pos'}
        root = '/home/asdig/domains/pos/public'

        operation.user_probe(website, root, 'probe', 'probe.php')
        self.assertEqual(
            ['/home/asdig', 'domains/pos/public', 'probe', 'probe.php'],
            operation.a.run.call_args.args[0][-5:-1],
        )
        with self.assertRaisesRegex(ValueError, 'Unsafe custom document root'):
            operation.user_probe(website, '/home/asdig/domains/other/public', 'probe', 'probe.php')

    def test_alias_renders_a_verified_local_proxy_only_after_tls_is_ready(self):
        alias = {'id': 8, 'name': 'alias.example.com', 'target': 'parent.example.com', 'ssl_requested': True}
        agent = Mock()
        agent.manual_website_certificate.return_value = None
        with patch.object(domains, 'redirect_agent', return_value=agent):
            pending = domains.render(alias)
            active = domains.render(alias, tls=True)

        self.assertIn('location / { return 404; }', pending)
        self.assertNotIn('proxy_pass', pending)
        self.assertIn('server_name alias.example.com;', active)
        self.assertIn('proxy_pass https://127.0.0.1;', active)
        self.assertIn('proxy_ssl_name parent.example.com;', active)
        self.assertIn('proxy_ssl_verify on;', active)
        self.assertIn('proxy_set_header Host parent.example.com;', active)
        self.assertIn('proxy_redirect https://parent.example.com/ https://alias.example.com/;', active)
        self.assertIn('proxy_cookie_domain parent.example.com alias.example.com;', active)
        self.assertNotIn('fastcgi_pass', active)

    def test_alias_worker_rejects_protected_names_and_unready_targets(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = Mock()
        worker.a.sql.return_value = 'parent.example.com'
        worker.config = {'protected_domains': ['panel.example.net']}
        parent = SimpleNamespace(account_id=41, domain='parent.example.com')
        row = {'id': 8, 'name': 'alias.example.org', 'parent_domain': parent.domain, 'ssl_requested': 1}

        self.assertEqual(parent.domain, worker.validate_alias(row, parent, True, 2, False)['target'])
        with self.assertRaisesRegex(ValueError, 'must have HTTPS'):
            worker.validate_alias(row, parent, False, 2, False)
        with self.assertRaisesRegex(ValueError, 'overlaps'):
            worker.validate_alias(dict(row, name='panel.example.net'), parent, True, 2, False)
        worker.a.sql.return_value = ''
        with self.assertRaisesRegex(ValueError, 'not HTTPS-ready on this account'):
            worker.validate_alias(dict(row, parent_domain='unowned.example.com'), parent, True, 2, False)

    def test_alias_creates_only_an_address_in_its_approved_authoritative_zone(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = Mock()
        worker.a.run.return_value = 'alias.example.org IN _default master'
        worker.config = {'server_ip': '192.0.2.5'}
        worker.dns = Mock()
        worker.dns.zones = {'alias.example.org': '/var/named/alias.db'}
        worker.check_public_dns = Mock(side_effect=[ValueError('DNS pending'), None])

        worker.ensure_alias_dns('alias.example.org')

        worker.dns.edit_existing.assert_called_once_with(
            'alias.example.org', 'alias.example.org', '192.0.2.5', address_only=True,
        )
        self.assertEqual(2, worker.check_public_dns.call_count)

    def test_new_alias_creates_and_publishes_its_zone_before_public_dns_verification(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = Mock()
        worker.a.run.return_value = 'other.example.net IN _default master'
        worker.config = {'server_ip': '192.0.2.5'}
        worker.dns = Mock()
        worker.dns.zones = {}
        worker.check_public_dns = Mock(side_effect=ValueError('DNS pending'))

        with self.assertRaisesRegex(ValueError, 'DNS pending'):
            worker.ensure_alias_dns('alias.example.org')

        worker.dns.create_zone.assert_called_once_with('alias.example.org', '192.0.2.5', address_only=True)
        worker.dns.publish_inventory.assert_called_once_with('alias.example.org', worker.config)
        worker.check_public_dns.assert_called_once_with('alias.example.org', public=True)

    def test_alias_does_not_create_a_zone_overlapping_another_zone(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = Mock()
        worker.a.run.return_value = 'example.org IN _default master'
        worker.dns = Mock()
        worker.dns.zones = {'example.org': '/var/named/example.db'}

        with self.assertRaisesRegex(ValueError, 'overlaps'):
            worker.ensure_alias_dns('alias.example.org')

        worker.dns.edit_existing.assert_not_called()
        worker.dns.create_zone.assert_not_called()

    def test_public_alias_dns_check_requires_a_valid_reply_for_both_record_types(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.config = {'server_ip': '192.0.2.5'}
        worker.a = Mock()
        header = ';; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 1\n'
        address = header + 'alias.example.org. 300 IN A 192.0.2.5\n'
        worker.a.run.side_effect = [address, header, address, header.replace('NOERROR', 'SERVFAIL')]
        worker.check_public_dns('alias.example.org', public=True)
        with self.assertRaisesRegex(ValueError, 'Public DNS is not ready'):
            worker.check_public_dns('alias.example.org', public=True)

    def test_alias_https_waits_for_nginx_to_finish_reloading(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = SimpleNamespace(Refused=RuntimeError, run=Mock(
            side_effect=[RuntimeError('Certificate name mismatch'), '200'],
        ))
        with patch.object(domains.time, 'sleep'):
            worker.wait_for_alias_https('alias.example.org')

        self.assertEqual(2, worker.a.run.call_count)

    def test_worker_accepts_active_owner_and_admin_but_rejects_other_clients(self):
        database = sqlite3.connect(':memory:')
        self.addCleanup(database.close)
        database.executescript("""
            CREATE TABLE users (id INTEGER, is_active INTEGER, is_admin INTEGER, linux_hosting_account_id INTEGER);
            CREATE TABLE hosting_accounts (id INTEGER, status TEXT, login_user_id INTEGER);
            CREATE TABLE resellers (hosting_account_id INTEGER, login_user_id INTEGER, is_active INTEGER);
            INSERT INTO hosting_accounts VALUES (41, 'active', NULL), (42, 'active', NULL);
            INSERT INTO users VALUES (1, 1, 1, NULL), (2, 1, 0, 41), (3, 1, 0, 42), (4, 0, 0, 41);
        """)
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = SimpleNamespace(sql=lambda query: str(database.execute(query).fetchone()[0]))
        worker.manager = Mock()
        # Stop at account lookup, before provisioning can touch the filesystem or services.
        worker.manager.row.side_effect = LookupError('reached account validation')

        with patch.object(domains, 'load', side_effect=load), patch.object(domains, 'authorized_domain_reseller', return_value=False):
            self.assertTrue(domains.authorized_actor(worker.a, 2, 41, client_only=True))
            for actor in (1, 3, 4):
                with self.subTest(redirect_actor=actor):
                    self.assertFalse(domains.authorized_actor(worker.a, actor, 41, client_only=True))
            for actor in (1, 2):
                with self.subTest(actor=actor):
                    with self.assertRaisesRegex(LookupError, 'reached account validation'):
                        worker.validate({'created_by': actor, 'hosting_account_id': 41})
            for actor in (3, 4):
                with self.subTest(actor=actor):
                    with self.assertRaisesRegex(ValueError, 'not authorized'):
                        worker.validate({'created_by': actor, 'hosting_account_id': 41})

        self.assertEqual([unittest.mock.call(41), unittest.mock.call(41)], worker.manager.row.call_args_list)

    def test_delegated_domain_validation_rechecks_the_account_and_create_privilege(self):
        worker = domains.Domains.__new__(domains.Domains)
        worker.a = Mock()
        worker.manager = Mock()
        worker.manager.row.side_effect = LookupError('reached account validation')

        with patch.object(domains, 'authorized_actor', return_value=False), patch.object(
            domains, 'authorized_domain_reseller', side_effect=lambda agent, actor, account: (actor, account) == (5, 41)
        ):
            with self.assertRaisesRegex(LookupError, 'reached account validation'):
                worker.validate({'created_by': 5, 'hosting_account_id': 41}, creating=True)
            with self.assertRaisesRegex(ValueError, 'not authorized'):
                worker.validate({'created_by': 5, 'hosting_account_id': 42}, creating=True)
            with self.assertRaisesRegex(ValueError, 'not authorized'):
                worker.validate({'created_by': 5, 'hosting_account_id': 41}, actor=5)
