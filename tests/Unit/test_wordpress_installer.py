"""Exercise the WordPress worker with a simulated host and WP-CLI."""

import importlib.util
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
from types import SimpleNamespace
import unittest
from unittest.mock import MagicMock, patch


MODULE_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'wordpress_installer.py'
module_spec = importlib.util.spec_from_file_location('wordpress_installer_test_subject', MODULE_PATH)
wordpress = importlib.util.module_from_spec(module_spec)
module_spec.loader.exec_module(wordpress)


class WordPressInstallerTest(unittest.TestCase):
    def setUp(self):
        temp = TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.home = Path(temp.name)
        self.document_root = self.home / 'public_html'
        self.document_root.mkdir()
        self.target = self.document_root / 'wordpress'
        self.staging = self.home / '.asdesk-wordpress.abcdefgh'
        self.manager = MagicMock()
        self.manager.agent.sql.return_value = '1'
        self.manager.row.return_value = {'status': 'active', 'ssl_status': 'issued', 'package_snapshot': {}}
        spec = SimpleNamespace(
            username='example', domain='example.test', document_root=str(self.document_root),
            home=self.home, php='8.4',
        )
        user = SimpleNamespace(pw_uid=1200, pw_gid=1200)
        self.manager.trusted_account.return_value = (spec, {}, user, True)
        self.operation = {
            'id': 4, 'hosting_account_id': 2, 'account_username': 'example', 'requested_by': 3,
            'payload': {
                'domain': 'example.test', 'document_root': str(self.document_root), 'directory': 'wordpress',
                'title': 'Example', 'administrator': 'example-admin', 'email': 'owner@example.test',
            },
        }
        self.sql = MagicMock()
        self.sql.creation_preflight.return_value = 'example_wp123'
        self.authorized_actor = MagicMock(return_value=True)
        modules = {
            'database_scope': SimpleNamespace(authorized_actor=self.authorized_actor),
            'sql_manager': SimpleNamespace(Manager=MagicMock(return_value=self.sql), load=MagicMock()),
        }
        patcher = patch.dict(sys.modules, modules)
        patcher.start()
        self.addCleanup(patcher.stop)

    def run_command(self, arguments, **kwargs):
        self.assertEqual((kwargs['user'], kwargs['group']), (1200, 1200))
        if arguments[0] == '/usr/bin/mktemp':
            self.staging.mkdir()
            return subprocess.CompletedProcess(arguments, 0, str(self.staging), '')
        if arguments[0] == '/usr/bin/mv':
            self.staging.rename(self.target)
        return subprocess.CompletedProcess(arguments, 0, '', '')

    def test_publishes_only_after_install_verification(self):
        with patch.object(wordpress.subprocess, 'run', side_effect=self.run_command) as run:
            self.assertIn('WordPress installed', wordpress.install(self.manager, self.operation))

        self.assertTrue(self.target.is_dir())
        self.assertFalse(self.staging.exists())
        commands = [call.args[0] for call in run.call_args_list]
        verification = next(index for index, command in enumerate(commands) if 'is-installed' in command)
        publishing = next(index for index, command in enumerate(commands) if '/usr/bin/mv' in command)
        self.assertLess(verification, publishing)
        self.assertIn('--no-clobber', commands[publishing])
        config = next(call for call in run.call_args_list if '--prompt=dbpass' in call.args[0])
        self.assertGreater(len(config.kwargs['input']), 30)
        self.assertNotIn(config.kwargs['input'].strip(), config.args[0])
        self.sql.create_database_user.assert_called_once()

    def test_existing_directory_is_preserved_before_any_commands_or_database_writes(self):
        self.target.mkdir()
        existing = self.target / 'index.html'
        existing.write_text('existing site')

        with patch.object(wordpress.subprocess, 'run') as run:
            with self.assertRaisesRegex(ValueError, 'directory already exists'):
                wordpress.install(self.manager, self.operation)
        run.assert_not_called()
        self.sql.create_database_user.assert_not_called()
        self.assertEqual(existing.read_text(), 'existing site')
