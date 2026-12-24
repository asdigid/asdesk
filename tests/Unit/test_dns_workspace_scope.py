import importlib.util
from pathlib import Path
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('dns_workspace_scope_test', ROOT / 'server-agent/dns_manager.py')
dns_manager = importlib.util.module_from_spec(spec)
spec.loader.exec_module(dns_manager)


class DnsWorkspaceScopeTest(unittest.TestCase):
    def test_authorizes_only_extension_approved_workspace_accounts_for_the_exact_zone(self):
        manager = dns_manager.ZoneManager.__new__(dns_manager.ZoneManager)
        manager.a = Mock()
        manager.a.sql_text.side_effect = lambda value: "'" + value + "'"
        manager.a.sql.side_effect = ['1', '0']
        manager.h = Mock()
        extension = Mock()
        policy = Mock()
        extension.workspace_extension.return_value = policy
        policy.authorized_dns_accounts.return_value = [41]
        operation = {'action': 'add', 'requested_by': 7, 'zone_name': 'customer.example'}

        with patch.object(dns_manager, 'load', return_value=extension):
            manager.authorize_client(operation, 41)

        policy.authorized_dns_accounts.assert_called_once_with(manager.a, 7, 'customer.example')
        exact_query = manager.a.sql.call_args_list[0].args[0]
        self.assertIn('UNION SELECT id FROM hosting_accounts WHERE id IN (41)', exact_query)

    def test_refuses_a_workspace_account_the_extension_did_not_authorize(self):
        manager = dns_manager.ZoneManager.__new__(dns_manager.ZoneManager)
        manager.a = Mock()
        manager.a.sql_text.side_effect = lambda value: "'" + value + "'"
        manager.h = Mock()
        extension = Mock()
        policy = Mock()
        extension.workspace_extension.return_value = policy
        policy.authorized_dns_accounts.return_value = [40]
        operation = {'action': 'add', 'requested_by': 7, 'zone_name': 'customer.example'}

        with patch.object(dns_manager, 'load', return_value=extension):
            with self.assertRaisesRegex(ValueError, 'workspace account authorization changed'):
                manager.authorize_client(operation, 41)


if __name__ == '__main__':
    unittest.main()
