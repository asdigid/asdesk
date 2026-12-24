import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('dns_webmail_provisioning', ROOT / 'server-agent/dns_auto.py')
dns = importlib.util.module_from_spec(spec)
spec.loader.exec_module(dns)


class WebmailProvisioningTest(unittest.TestCase):
    def test_new_account_or_addon_zone_includes_all_service_aliases(self):
        text = dns.default_zone('customer.example', '8.8.8.8', ['ns1.provider.example', 'ns2.provider.example'])
        self.assertIn('@ IN MX 10 mail.customer.example.\n', text)
        for name in ('manage', 'mail', 'webmail', 'sogo', 'snappy'):
            self.assertIn(name + ' IN A 8.8.8.8\n', text)

    def test_alias_zone_seeds_only_authority_and_website_records(self):
        text = dns.default_zone('alias.example', '192.0.2.5', ['ns1.provider.example', 'ns2.provider.example'], address_only=True)
        self.assertIn('@ IN SOA ns1.provider.example.', text)
        self.assertIn('@ IN NS ns2.provider.example.', text)
        self.assertIn('@ IN A 192.0.2.5', text)
        self.assertNotIn(' IN MX ', text)
        self.assertNotIn(' IN CNAME ', text)
        self.assertEqual(1, text.count(' IN A '))

    def test_missing_mx_is_added_at_the_hosted_domain(self):
        updated, changed = dns.add_mail_exchange(self.canonical(), 'customer.example', 'shop.customer.example')
        self.assertTrue(changed)
        self.assertIn('shop.customer.example.\t300\tIN\tMX\t10 mail.shop.customer.example.', updated)
        self.assertIn('unrelated.customer.example.', updated)

    def test_existing_external_or_null_mx_is_preserved(self):
        for record in ('10 mx.external.example.', '0 .', '10 mail.customer.example.'):
            with self.subTest(record=record):
                before = self.canonical() + 'customer.example. 300 IN MX ' + record + '\n'
                self.assertEqual((before, False), dns.add_mail_exchange(before, 'customer.example', 'customer.example'))

    def test_mx_addition_is_idempotent(self):
        once, _ = dns.add_mail_exchange(self.canonical(), 'customer.example', 'customer.example')
        self.assertEqual((once, False), dns.add_mail_exchange(once, 'customer.example', 'customer.example'))

    def test_mx_cannot_be_added_outside_zone_or_below_delegation(self):
        with self.assertRaises(ValueError):
            dns.add_mail_exchange(self.canonical(), 'customer.example', 'other.example')
        with self.assertRaises(ValueError):
            dns.add_mail_exchange(self.canonical() + 'child.customer.example. 300 IN NS ns.other.example.\n', 'customer.example', 'child.customer.example')

    def canonical(self):
        return ('customer.example. 300 IN SOA ns1.provider.example. hostmaster.customer.example. ( 1 3600 900 1209600 300 )\n'
                'customer.example. 300 IN NS ns1.provider.example.\n'
                'customer.example. 300 IN A 8.8.8.8\n'
                'unrelated.customer.example. 300 IN A 1.1.1.1\n')

    def test_existing_managed_parent_zone_gains_webmail_for_a_new_subdomain(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(dns, 'zone_chain'):
            root = Path(directory)
            zone = root / 'customer.example.db'
            zone.write_text(self.canonical())
            agent = Mock()
            agent.STATE = root
            def run(arguments):
                if '-D' in arguments:
                    Path(arguments[arguments.index('-o') + 1]).write_text(self.canonical())
                return ''
            agent.run.side_effect = run
            manager = dns.DNS.__new__(dns.DNS)
            manager.agent = agent
            manager.zones = {'customer.example': str(zone)}
            manager.backup = Mock()
            manager.atomic = lambda path, text: path.write_text(text)
            manager.edit_existing('customer.example', 'shop.customer.example', '8.8.8.8')
            result = zone.read_text()
            for name in ('shop', 'manage.shop', 'mail.shop', 'webmail.shop', 'sogo.shop', 'snappy.shop', 'whm.shop', 'cpanel.shop'):
                self.assertIn(name + '.customer.example.\t300\tIN\tA\t8.8.8.8', result)
            self.assertIn('unrelated.customer.example. 300 IN A 1.1.1.1', result)
            manager.backup.assert_called_once_with([zone])
            agent.run.assert_any_call(['/usr/sbin/rndc', 'reload', 'customer.example'])

    def test_new_account_zone_is_published_before_ensure_returns(self):
        from types import SimpleNamespace
        manager = dns.DNS.__new__(dns.DNS)
        manager.agent = Mock()
        manager.agent.run.return_value = ''
        manager.create_zone = Mock()
        manager.publish_inventory = Mock()
        events = []
        manager.create_zone.side_effect = lambda *args, **kwargs: events.append('create')
        manager.publish_inventory.side_effect = lambda *args: events.append('publish')
        configuration = {'server_ip': '8.8.8.8'}
        manager.ensure(SimpleNamespace(domain='kerja.site'), configuration, dedicated=True)
        self.assertEqual(['create', 'publish'], events)
        manager.publish_inventory.assert_called_once_with('kerja.site', configuration)

    def test_subdomain_change_refreshes_its_existing_authoritative_parent_zone(self):
        from types import SimpleNamespace
        manager = dns.DNS.__new__(dns.DNS)
        manager.agent = Mock()
        manager.agent.run.return_value = 'customer.example IN _default master\n'
        manager.zones = {'customer.example': '/var/named/customer.db'}
        manager.edit_existing = Mock()
        manager.publish_inventory = Mock()
        configuration = {'server_ip': '8.8.8.8'}
        manager.ensure(SimpleNamespace(domain='shop.customer.example'), configuration)
        manager.publish_inventory.assert_called_once_with('customer.example', configuration)

    def test_inventory_outage_keeps_successful_dns_setup_and_reports_scheduled_retry(self):
        from types import SimpleNamespace
        manager = dns.DNS.__new__(dns.DNS)
        manager.agent = Mock()
        manager.agent.run.return_value = ''
        manager.create_zone = Mock()
        manager.publish_inventory = Mock(side_effect=RuntimeError('Inventory unavailable'))
        with patch('builtins.print') as output:
            manager.ensure(SimpleNamespace(domain='kerja.site'), {'server_ip': '8.8.8.8'})
        self.assertTrue(any('Scheduled inventory will retry' in call.args[0] for call in output.call_args_list))
        manager.create_zone.assert_called_once()

    def test_unapproved_zone_cannot_be_published(self):
        manager = dns.DNS.__new__(dns.DNS)
        manager.agent = Mock()
        manager.zones = {}
        with self.assertRaisesRegex(ValueError, 'approved authoritative zone'):
            manager.publish_inventory('unapproved.example', {})
        manager.agent.trusted_chain.assert_not_called()

    def test_existing_correct_webmail_record_is_idempotent(self):
        text = self.canonical() + 'webmail.customer.example. 300 IN A 8.8.8.8\n'
        updated, changed = dns.add_addresses(text, 'customer.example', ['webmail.customer.example'], '8.8.8.8')
        self.assertFalse(changed)
        self.assertEqual(text, updated)

    def test_existing_conflicting_records_are_preserved(self):
        for record in ('A 1.1.1.1', 'AAAA 2001:db8::1', 'CNAME external.example.'):
            text = self.canonical() + 'webmail.customer.example. 300 IN ' + record + '\n'
            with self.subTest(record=record), self.assertRaises(ValueError):
                dns.add_addresses(text, 'customer.example', ['webmail.customer.example'], '8.8.8.8')

    def test_primary_accounts_request_a_dedicated_zone_but_subdomains_reuse_the_parent(self):
        import types
        manager = dns.DNS.__new__(dns.DNS)
        manager.agent = Mock()
        manager.agent.run.return_value = 'customer.example IN _default master\n'
        manager.zones = {'customer.example': '/var/named/customer.db'}
        manager.publish_inventory = Mock()
        manager.create_account_zone = Mock()
        manager.edit_existing = Mock()
        spec = types.SimpleNamespace(domain='fia.customer.example', account_id=99)
        configuration = {'server_ip': '8.8.8.8'}
        manager.ensure(spec, configuration, dedicated=True)
        manager.create_account_zone.assert_called_once_with(spec.domain, '8.8.8.8', 'customer.example', None, configuration, account_id=spec.account_id)
        manager.edit_existing.assert_called_once_with(spec.domain, spec.domain, '8.8.8.8')
        manager.edit_existing.reset_mock()
        manager.ensure(spec, configuration)
        manager.edit_existing.assert_called_once_with('customer.example', spec.domain, '8.8.8.8')

    def test_deleted_account_cleanup_removes_known_service_aliases_and_its_parent_delegation(self):
        original = self.canonical() + ''.join(name + '.fia.customer.example. 300 IN A 8.8.8.8\n' for name in ('mail', 'manage', 'webmail')) + 'fia.customer.example. 300 IN NS ns1.provider.example.\n'
        updated, changed = dns.child_zone_records(original, 'customer.example', 'fia.customer.example', ['ns1.provider.example.', 'ns2.provider.example.'], '8.8.8.8', True)
        self.assertTrue(changed)
        self.assertNotIn('fia.customer.example.', updated)
        self.assertIn('unrelated.customer.example. 300 IN A 1.1.1.1', updated)
        self.assertEqual((updated, False), dns.child_zone_records(updated, 'customer.example', 'fia.customer.example', ['ns1.provider.example'], '8.8.8.8', True))

    def test_account_cleanup_refuses_foreign_or_custom_dns_records(self):
        for name, record in [('mail.fia', 'A 1.1.1.1'), ('fia', 'TXT "custom data"'), ('fia', 'NS external.example.'), ('mail.fia', 'AAAA 2001:db8::1')]:
            with self.subTest(record=record), self.assertRaisesRegex(ValueError, 'preserved'):
                dns.child_zone_records(self.canonical() + name + '.customer.example. 300 IN ' + record + '\n', 'customer.example', 'fia.customer.example', ['ns1.provider.example'], '8.8.8.8', True)

    def test_account_ownership_receipt_tracks_the_new_child_zone_instead_of_the_parent(self):
        import ast
        import json
        import sys
        import types
        tree = ast.parse((ROOT / 'server-agent/management.py').read_text())
        manager_class = next(node for node in tree.body if isinstance(node, ast.ClassDef) and node.name == 'Manager')
        method = next(node for node in manager_class.body if isinstance(node, ast.FunctionDef) and node.name == 'prepare_dns')
        namespace = {'Path': Path, 'json': json, 'sys': sys, 'tempfile': tempfile}
        exec(compile(ast.Module(body=[method], type_ignores=[]), '<account-receipt>', 'exec'), namespace)
        with tempfile.TemporaryDirectory() as directory:
            manager = Mock()
            manager.configuration = {'server_ip': '8.8.8.8'}
            manager.dns_receipt_path.return_value = Path(directory) / 'receipt.json'
            spec = types.SimpleNamespace(domain='fia.customer.example', account_id=99)
            receipt = namespace['prepare_dns'](manager, spec, types.SimpleNamespace(zones={'customer.example': '/var/named/customer.db'}))
            self.assertTrue(receipt['created_zone'])
            self.assertEqual('fia.customer.example', receipt['zone'])
            self.assertEqual('/var/named/asdig-fia.customer.example.db', receipt['path'])

    def test_child_zone_creation_moves_service_records_out_of_the_parent(self):
        import sys
        module_spec = importlib.util.spec_from_file_location('account_dns_manager_test', ROOT / 'server-agent/dns_manager.py')
        module = importlib.util.module_from_spec(module_spec)
        module_spec.loader.exec_module(module)
        with tempfile.TemporaryDirectory() as directory:
            parent_path = Path(directory) / 'parent.zone'
            parent_path.write_text(self.canonical())
            manager = module.ZoneManager.__new__(module.ZoneManager)
            manager.a = Mock()
            manager.a.sql_text.side_effect = repr
            manager.a.sql.side_effect = ['1', '99', '0', '0']
            manager.config = {'protected_domains': []}
            manager.h = dns
            manager.dns = Mock()
            manager.dns.config = {'nameservers': ['ns1.provider.example', 'ns2.provider.example']}
            manager.r = Mock()
            manager.r.render_change.return_value = self.canonical()
            manager.refresh = Mock()
            rows = [{'name': 'customer.example.', 'type': 'SOA', 'ttl': 300, 'value': 'ns1.provider.example. hostmaster.customer.example. 1 3600 900 1209600 300'},
                    {'name': 'fia.customer.example.', 'type': 'A', 'ttl': 300, 'value': '8.8.8.8'},
                    {'name': 'mail.fia.customer.example.', 'type': 'A', 'ttl': 300, 'value': '8.8.8.8'}]
            manager.canonical = Mock(return_value=(parent_path, self.canonical(), rows, set()))
            manager.dns.atomic.side_effect = lambda path, text: path.write_text(text)
            captured = {}
            def create(zone, ip, **options):
                captured.update(options)
                options['verify']()
            manager.dns.create_zone.side_effect = create
            manager.create_hosted_child_zone(
                'fia.customer.example', 'customer.example', '8.8.8.8', lambda: None,
                nameservers=['ns1.reseller.example', 'ns2.reseller.example'], provisioning_account_id=99,
            )
            self.assertIn("AND id=99 AND status='pending'", manager.a.sql.call_args_list[0].args[0])
            self.assertIn('mail.fia.customer.example. 300 IN A 8.8.8.8', captured['zone_text'])
            self.assertIn('manage 300 IN A 8.8.8.8', captured['zone_text'])
            self.assertNotIn('mail.fia.customer.example.', parent_path.read_text())
            self.assertIn('fia.customer.example. 300 IN NS ns1.reseller.example.', parent_path.read_text())

    def test_webmail_alias_cannot_also_be_an_in_zone_nameserver(self):
        with self.assertRaisesRegex(ValueError, 'reserved website or service aliases'):
            dns.default_zone('customer.example', '8.8.8.8', ['webmail.customer.example', 'ns2.provider.example'],
                             {'webmail.customer.example': '8.8.8.8'})


if __name__ == '__main__':
    unittest.main()
