import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch


MODULE_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'account_backup_archive.py'
spec = importlib.util.spec_from_file_location('account_backup_archive_under_test', MODULE_PATH)
archive = importlib.util.module_from_spec(spec)
spec.loader.exec_module(archive)


class AccountBackupArchiveTest(unittest.TestCase):
    def test_destination_follows_backup_source(self):
        for storage_class, relative_path in (
            ('user_manual', 'user/customer/manual/42.tar.gz'),
            ('user_scheduled', 'user/customer/scheduled/42.tar.gz'),
            ('admin_manual', 'admin/customer/42.tar.gz'),
        ):
            with self.subTest(storage_class=storage_class):
                self.assertEqual(Path('/backup') / relative_path,
                                 archive.target_path({'local_directory': '/backup'}, 'customer', 42, storage_class))

    def test_restore_resolves_scoped_and_legacy_archives(self):
        for storage_class, folder in (
            ('user_manual', 'user/customer/manual'),
            ('user_scheduled', 'user/customer/scheduled'),
            (None, 'customer'),
        ):
            with self.subTest(storage_class=storage_class):
                self.check_recorded_archive(storage_class, folder)

    def test_branded_archive_resolves_before_and_after_retirement(self):
        filename = 'asdesk-customer-20261208-000000Z-42.tar.gz'
        self.check_recorded_archive('user_manual', 'user/customer/manual', filename)
        with tempfile.TemporaryDirectory() as directory:
            retired = Path(directory) / 'customer'
            retired.mkdir()
            target = retired / filename
            target.write_bytes(b'backup fixture')
            receipt = {'archive_path': str(target), 'storage': 'deleted_account'}
            with patch.object(archive, 'DELETED_ACCOUNTS', Path(directory)):
                self.assertEqual(target, archive.resolve_receipt(Mock(), 42, 'customer', receipt))
                with self.assertRaisesRegex(ValueError, 'Recorded deleted-account backup path'):
                    archive.resolve_receipt(Mock(), 43, 'customer', receipt)

    def test_retirement_can_resume_after_interrupted_metadata_update(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            legacy = root / 'vault'
            legacy.mkdir()
            source = legacy / '42.tar.gz'
            contents = b'verified backup fixture'
            source.write_bytes(contents)
            deleted_accounts = root / 'backup' / 'deleted-account'
            destination = deleted_accounts / 'customer' / '42.tar.gz'
            agent = Mock(STATE=root / 'state')
            receipt = agent.STATE / 'operations' / '42' / 'backup-result.json'
            receipt.parent.mkdir(parents=True)
            receipt.write_text(json.dumps({
                'bytes': len(contents),
                'sha256': hashlib.sha256(contents).hexdigest(),
            }))
            agent.create_file.side_effect = lambda path, text, mode: path.write_text(text)
            agent.sql_text.side_effect = repr
            agent.sql.side_effect = ['42', RuntimeError('Database unavailable'), '42', '']

            with patch.object(archive, 'LEGACY', legacy), \
                    patch.object(archive, 'DELETED_ACCOUNTS', deleted_accounts), \
                    patch.object(archive.os, 'chown') as chown, \
                    patch.object(archive.grp, 'getgrnam', return_value=SimpleNamespace(gr_gid=os.getgid())):
                with self.assertRaisesRegex(RuntimeError, 'Database unavailable'):
                    archive.retire_account(agent, 7, 'customer')
                self.assertEqual(contents, source.read_bytes())
                self.assertEqual(contents, destination.read_bytes())
                archive.retire_account(agent, 7, 'customer')
                self.assertFalse(source.exists())
                self.assertEqual(destination, archive.resolve(agent, 42, 'customer'))
                self.assertEqual('deleted_account', json.loads(receipt.read_text())['storage'])
                self.assertTrue(all(call.args[1] == 0 for call in chown.call_args_list))
                with self.assertRaisesRegex(ValueError, 'Recorded deleted-account backup path'):
                    archive.resolve(agent, 42, 'another')

    def check_recorded_archive(self, storage_class, relative_folder, filename='42.tar.gz'):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            backup_root = root / 'backup'
            folder = backup_root / relative_folder
            folder.mkdir(parents=True, mode=0o750)
            target = folder / filename
            target.write_bytes(b'backup fixture')
            target.chmod(0o640)
            agent = Mock(STATE=root / 'state')
            receipt = agent.STATE / 'operations' / '42' / 'backup-result.json'
            receipt.parent.mkdir(parents=True)
            receipt.write_text(json.dumps({'archive_path': str(target), 'storage': storage_class}))

            with patch.object(archive, 'ALLOWED_ROOT', re.compile(re.escape(str(backup_root)))), \
                    patch.object(archive.pwd, 'getpwnam', return_value=SimpleNamespace(pw_uid=os.getuid())), \
                    patch.object(archive.grp, 'getgrnam', return_value=SimpleNamespace(gr_gid=target.stat().st_gid)):
                self.assertEqual(target, archive.resolve(agent, 42, 'customer'))
                with self.assertRaisesRegex(ValueError, 'Recorded backup path|Invalid account backup filename'):
                    archive.resolve(agent, 42, 'another')
                target.unlink()
                target.symlink_to(receipt)
                with self.assertRaisesRegex(ValueError, 'archive ownership or type'):
                    archive.resolve(agent, 42, 'customer')


class ArchivedWebsiteRecoveryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        path = MODULE_PATH.with_name('backup_restore.py')
        module_spec = importlib.util.spec_from_file_location('backup_restore_under_test', path)
        cls.restore = importlib.util.module_from_spec(module_spec)
        module_spec.loader.exec_module(cls.restore)

    def test_legacy_backup_identifies_addon_then_nested_subdomain_and_ignores_shared_root(self):
        account = SimpleNamespace(home=Path('/home/customer'), domain='example.com')
        paths = {
            'my.example.com': 'domains/my/public_html',
            'addon.example.net': 'domains/addon.example.net/public_html',
            'shop.addon.example.net': 'domains/shop.addon.example.net/public_html',
            'alias.example.org': 'public_html',
        }
        sites = [{'domain': name, 'document_root': str(account.home / root),
                  'php_version': '8.4', 'ssl_requested': 1} for name, root in paths.items()]

        inventory = self.restore.archived_website_inventory(account, sites, set(paths.values()))

        self.assertEqual({'my.example.com', 'addon.example.net', 'shop.addon.example.net'}, set(inventory))
        self.assertEqual('subdomain', inventory['my.example.com']['kind'])
        self.assertEqual('addon', inventory['addon.example.net']['kind'])
        self.assertEqual('addon.example.net', inventory['shop.addon.example.net']['parent_domain'])

    def test_existing_website_files_are_preserved(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'index.html').write_text('existing website')
            site = {'name': 'my.example.com', 'kind': 'subdomain', 'document_root': str(root)}
            row = {**site, 'hosting_account_id': 5, 'status': 'active'}
            manager = Mock()
            manager.agent.sql.return_value = '9'
            manager.agent.sql_text.side_effect = repr
            worker = Mock()
            worker.record.return_value = row

            with patch.object(self.restore, 'restore_files') as restore_files:
                self.restore.recreate_website(
                    manager, SimpleNamespace(account_id=5), {}, 'RESTORE', worker, site
                )

            worker.create.assert_not_called()
            restore_files.assert_not_called()
            self.assertEqual('existing website', (root / 'index.html').read_text())


    def test_missing_domain_provisions_with_a_file_recovery_callback(self):
        site = {'name': 'my.example.com', 'kind': 'subdomain', 'hosting_account_id': 5,
                'parent_domain': 'example.com', 'document_root': '/home/customer/domains/my/public_html',
                'php_version': '8.4', 'ssl_requested': 1, 'created_by': 4}
        manager = Mock(operation={'id': 23})
        manager.agent.sql.side_effect = ['', '', '9']
        manager.agent.sql_text.side_effect = repr
        worker = Mock()
        worker.record.return_value = {**site, 'id': 9}
        worker.create.side_effect = lambda row, **options: options['restore_files'](row)
        account = SimpleNamespace(account_id=5)
        base = {'backup_id': 381}

        with patch.object(self.restore, 'restore_files') as restore_files:
            self.restore.recreate_website(manager, account, base, 'RESTORE', worker, site)

        self.assertEqual(23, worker.create.call_args.kwargs['restore_operation'])
        restore_files.assert_called_once_with(manager, account, base, 'RESTORE',
                                              missing_primary=True, website_domain='my.example.com')
