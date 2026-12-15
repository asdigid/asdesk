import importlib.util
import json
from pathlib import Path
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2] / 'server-agent'


def load(name):
    spec = importlib.util.spec_from_file_location(name, ROOT / (name + '.py'))
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module


agent = load('agent')
assignment = load('dedicated_hosting_ip')
zone_records = load('zone_records')

SHARED = '192.0.2.10'
DEDICATED = '192.0.2.11'
ORIGINAL = 'server {\n    listen 80;\n    server_name customer.example;\n}\n'


class DedicatedHostingIpTest(unittest.TestCase):
    def test_virtual_host_listener_moves_and_removes_its_dedicated_default(self):
        original = ORIGINAL + ORIGINAL.replace('80;', '443 ssl;')
        bound = agent.dedicated_listeners(original, target=DEDICATED)
        self.assertIn(f'listen {DEDICATED}:443 ssl;', bound)
        self.assertIn(f'listen {DEDICATED}:80 default_server;', bound)
        self.assertIn('ssl_reject_handshake on;', bound)
        self.assertEqual(original, agent.dedicated_listeners(bound, previous=DEDICATED))
        next_address = '192.0.2.12'
        moved = agent.dedicated_listeners(bound, previous=DEDICATED, target=next_address)
        self.assertNotIn(DEDICATED, moved)
        self.assertEqual(agent.dedicated_listeners(original, target=next_address), moved)

    def test_only_the_local_ipv4_can_be_bound_and_existing_listeners_are_refused(self):
        host = Mock()
        address = '8.8.4.4'  # Simulated public address; the command runner is mocked.
        interfaces = json.dumps([{'addr_info': [{'family': 'inet', 'scope': 'global', 'local': address}]}])
        host.run.side_effect = [interfaces, 'server { listen 80; }']
        self.assertEqual(address, assignment.binding_address(host, address, SHARED))
        host.run.side_effect = [interfaces, f'server {{\n    listen {address}:80;\n}}']
        with self.assertRaisesRegex(assignment.AssignmentRefused, 'already has'):
            assignment.binding_address(host, address, SHARED)
        host.run.side_effect = ['[]']
        with self.assertRaisesRegex(assignment.AssignmentRefused, 'not available'):
            assignment.binding_address(host, address, SHARED)

    def test_external_dns_assignment_and_failed_reload_recovery(self):
        for fail_reload in (False, True):
            with self.subTest(fail_reload=fail_reload), tempfile.TemporaryDirectory() as temporary:
                state = Path(temporary)
                directory = state/'operations'/'7'
                directory.mkdir(parents=True)
                site = state/'customer.conf'
                site.write_text(ORIGINAL)
                host = Mock(STATE=state, dedicated_ipv4=Mock(return_value=None))
                host.dedicated_listeners.side_effect = agent.dedicated_listeners
                host.create_file.side_effect = lambda path, text, mode: path.write_text(text)
                host.run.return_value = '404'
                host.sql_text.side_effect = agent.sql_text
                host.sql.side_effect = lambda query: '0' if query.startswith('SELECT COUNT(*)') else 'running'
                manager = Mock(agent=host, configuration={'server_ip': SHARED}, operation={'id': 7}, directory=directory)
                manager.write_private.side_effect = lambda path, value: path.write_text(json.dumps(value))
                manager.replace.side_effect = lambda path, value: path.write_text(value)
                spec = SimpleNamespace(account_id=4, site_file=site, domain='customer.example')
                target = {'id': 12, 'address': DEDICATED, 'account': None, 'reservation': 7, 'reseller': 3}
                with patch.object(assignment, 'pool_entry', side_effect=[None, target]), \
                        patch.object(assignment, 'dns_plan', return_value=None), \
                        patch.object(assignment, 'binding_address', return_value=DEDICATED), \
                        patch.object(assignment, 'reload_web', side_effect=[RuntimeError('reload failed'), None] if fail_reload else [None]):
                    if fail_reload:
                        with self.assertRaisesRegex(RuntimeError, 'reload failed'):
                            assignment.apply(manager, {'reseller_id': 3}, spec, {'previous': None, 'target': 12})
                        assignment.recover_pending(manager, 7)
                        self.assertEqual(ORIGINAL, site.read_text())
                        self.assertIsNone(json.loads((state/'dedicated-ip-4.json').read_text()))
                        self.assertIn("status='failed'", host.sql.call_args.args[0])
                    else:
                        assignment.apply(manager, {'reseller_id': 3}, spec, {'previous': None, 'target': 12})
                        self.assertIn(f'listen {DEDICATED}:80;', site.read_text())
                        self.assertEqual(DEDICATED, json.loads((state/'dedicated-ip-4.json').read_text()))
                        self.assertIn("status='succeeded'", host.sql.call_args.args[0])

    def test_managed_dns_plan_preserves_mail_and_rejects_custom_address_sets(self):
        zone = 'customer.example'
        canonical = (
            f'{zone}. 300 IN SOA ns1.provider.example. hostmaster.provider.example. 3 300 300 600 300\n'
            f'{zone}. 300 IN NS ns1.provider.example.\n'
            f'{zone}. 300 IN A {SHARED}\n'
            f'{zone}. 300 IN MX 10 mail.{zone}.\n'
            f'mail.{zone}. 300 IN A {SHARED}\n'
        )
        host = Mock()
        host.run.return_value = f'{zone} IN _default master'
        host.sql_text.side_effect = agent.sql_text
        host.sql.return_value = '0'
        dns = Mock(r=zone_records)
        manager = Mock(agent=host)
        dns.canonical.return_value = (Path('fake.zone'), canonical, zone_records.canonical_records(canonical), set())
        with patch.object(assignment, 'dns_manager', return_value=dns):
            _, _, _, candidate = assignment.dns_plan(manager, SimpleNamespace(domain=zone, account_id=4), SHARED, DEDICATED)
            result = {(row['name'], row['type']): row['value'] for row in zone_records.canonical_records(candidate)}
            self.assertEqual(DEDICATED, result[(zone + '.', 'A')])
            self.assertEqual(SHARED, result[('mail.' + zone + '.', 'A')])
            self.assertEqual('10 mail.' + zone + '.', result[(zone + '.', 'MX')])
            with self.assertRaisesRegex(assignment.AssignmentRefused, 'primary A record'):
                assignment.dns_plan(manager, SimpleNamespace(domain=zone, account_id=4), '192.0.2.99', DEDICATED)


if __name__ == '__main__':
    unittest.main()
