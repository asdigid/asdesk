import dataclasses
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import Mock, patch

MODULE_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'account_settings.py'
loader = importlib.util.spec_from_file_location('account_settings_under_test', MODULE_PATH)
settings = importlib.util.module_from_spec(loader)
loader.loader.exec_module(settings)


@dataclasses.dataclass
class Spec:
    document_root: str = '/home/client/public_html'
    username: str = 'client'
    account_id: int = 1
    php: str = '8.4'
    ssl_requested: bool = False
    ssh_enabled: bool = False
    email: str = 'client@example.com'
    @property
    def scope(self):
        return Path('/home/client')

    @property
    def site_file(self):
        return Path('/example/site.conf')

    @property
    def pool_file(self):
        return Path('/example/pool.conf')


class AccountPathsTest(unittest.TestCase):
    def manager(self, roots=''):
        manager = Mock()
        manager.agent.sql.side_effect = lambda query: '0' if query.startswith('SELECT COUNT') else roots
        return manager

    def test_scope_and_overlap_validation(self):
        spec = Spec()
        manager = self.manager(json.dumps({'root': '/home/client/domains/shop/public_html'}))
        self.assertEqual('/home/client/app/public', settings.target_root(manager, spec, '/home/client/app/public'))
        for value in ['/etc', '/home/other/public', '/home/client/../root', '/home/client/app/./public', '/home/client/app;bad', '/home/client', '/home/client/domains', '/home/client/domains/shop/public_html/nested']:
            with self.subTest(value=value), self.assertRaises(ValueError):
                settings.target_root(manager, spec, value)

    def test_pending_domain_operation_blocks_path_change(self):
        manager = self.manager()
        manager.agent.sql.side_effect = None
        manager.agent.sql.return_value = '1'
        with self.assertRaisesRegex(ValueError, 'pending domain operations'):
            settings.target_root(manager, Spec(), '/home/client/app/public')

    def test_directory_probe_refuses_symlinks_and_unsafe_permissions(self):
        # Exercise real descriptor traversal; isolate only the external ACL command.
        code = settings.ROOT_CHECK.replace('home,relative,action,probe,source=sys.argv[1:]', 'subprocess.run=lambda *args,**kwargs: None\nhome,relative,action,probe,source=sys.argv[1:]')
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'safe').mkdir(mode=0o750)
            (root / 'link').symlink_to(root / 'safe', target_is_directory=True)
            (root / 'unsafe').mkdir()
            (root / 'unsafe').chmod(0o777)
            for relative, accepted in [('safe', True), ('link', False), ('unsafe', False)]:
                result = subprocess.run([sys.executable, '-I', '-c', code, directory, relative, 'probe', 'probe.php', 'test probe'], capture_output=True)
                self.assertEqual(accepted, result.returncode == 0, result.stderr.decode())
            self.assertEqual('test probe', (root / 'safe/probe.php').read_text())

    def scenario(self):
        spec = Spec()
        row = {'document_root': spec.document_root, 'status': 'active', 'hosting_package_id': None}
        changes = {'document_root': '/home/client/app/public', 'hosting_package_id': None, 'reseller_id': None, 'package_snapshot': None, 'php_max_children': None, 'request_timeout': None, 'open_files': None}
        manager = self.manager()
        manager.agent.validate_spec.return_value = dataclasses.replace(spec, document_root=changes['document_root'])
        manager.agent.render_pool.return_value = 'same pool'
        manager.agent.render_nginx.side_effect = lambda value, tls: value.document_root
        manager.agent.sql_text.side_effect = repr
        journal = {'spec': dataclasses.asdict(spec), 'stage': 'active'}
        return manager, row, spec, journal, changes

    def test_verified_path_is_saved_to_journal_and_database_without_moving_files(self):
        manager, row, spec, journal, changes = self.scenario()
        with patch.object(settings, 'validate_changes', return_value='Client'), patch.object(settings, 'root_probe') as probe, patch.object(settings, 'verify_root') as verify:
            settings.edit(manager, row, spec, journal, False, changes)
        self.assertEqual(changes['document_root'], journal['spec']['document_root'])
        verify.assert_called_once()
        self.assertEqual(['probe', 'remove'], [call.args[3] for call in probe.call_args_list])
        self.assertTrue(any('UPDATE hosting_accounts SET' in call.args[0] and "document_root='/home/client/app/public'" in call.args[0] for call in manager.agent.sql.call_args_list))
        manager.replace.assert_called_once_with(spec.site_file, changes['document_root'])

    def test_failed_verification_restores_config_and_journal_without_database_update(self):
        manager, row, spec, journal, changes = self.scenario()
        before = dict(journal)
        with patch.object(settings, 'validate_changes', return_value='Client'), patch.object(settings, 'root_probe') as probe, patch.object(settings, 'verify_root', side_effect=ValueError('verification failed')):
            with self.assertRaisesRegex(ValueError, 'verification failed'):
                settings.edit(manager, row, spec, journal, False, changes)
        self.assertEqual(before, journal)
        self.assertEqual(spec.document_root, manager.replace.call_args.args[1])
        self.assertEqual(['probe', 'remove'], [call.args[3] for call in probe.call_args_list])
        self.assertFalse(any(call.args[0].startswith('UPDATE hosting_accounts') for call in manager.agent.sql.call_args_list))

    def test_suspended_account_path_is_refused_before_configuration_changes(self):
        manager, row, spec, journal, changes = self.scenario()
        row['status'] = 'suspended'
        with patch.object(settings, 'validate_changes', return_value='Client'):
            with self.assertRaisesRegex(ValueError, 'Reactivate'):
                settings.edit(manager, row, spec, journal, False, changes)
        manager.replace.assert_not_called()


if __name__ == '__main__':
    unittest.main()
