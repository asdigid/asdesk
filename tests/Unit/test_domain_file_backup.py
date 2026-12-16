import importlib.util
import json
import os
from pathlib import Path
import tempfile
import types
import unittest
from contextlib import contextmanager
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('domain_file_backup_test', ROOT / 'server-agent/domain_delete.py')
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)


class DomainFileBackupTest(unittest.TestCase):
    @contextmanager
    def fixture(self, other_roots=()):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            home = root / 'home'
            target = home / 'customer/domains/shop/public_html'
            target.mkdir(parents=True)
            (target / 'index.html').write_text('website data')
            outside = root / 'outside.txt'
            outside.write_text('unrelated data')
            (target / 'outside-link').symlink_to(outside)
            backup = root / 'operation'
            backup.mkdir(mode=0o700)
            actions = Mock()
            actions.directory = backup
            actions.a.sql.return_value = '\n'.join(json.dumps({'root': item}) for item in other_roots)
            p = {'id': 7, 'username': 'customer', 'root': '/home/customer/domains/shop/public_html', 'uid': os.getuid(), 'name': 'shop.example.com'}
            original_open = os.open
            def opened(path, *args, **kwargs):
                return original_open(home if path == '/home' else path, *args, **kwargs)
            with patch.object(worker.os, 'open', side_effect=opened):
                yield actions, p, target, outside

    def close(self, plan):
        for descriptor in reversed(plan['descriptors']):
            os.close(descriptor)

    def test_backup_move_removes_live_directory_and_restores_files_without_following_links(self):
        with self.fixture() as (actions, p, target, outside):
            plan = worker.file_backup_plan(actions, p)
            try:
                worker.move_files_to_backup(plan)
                self.assertFalse(target.exists())
                self.assertEqual('website data', (Path(plan['backup']) / 'index.html').read_text())
                self.assertTrue((Path(plan['backup']) / 'outside-link').is_symlink())
                self.assertEqual('unrelated data', outside.read_text())
                worker.restore_files(plan)
                self.assertEqual('website data', (target / 'index.html').read_text())
                self.assertFalse(Path(plan['backup']).exists())
            finally:
                self.close(plan)

    def test_shared_primary_nested_and_identical_document_roots_are_refused(self):
        for other in ('/home/customer/domains/shop/public_html', '/home/customer/domains/shop', '/home/customer/domains/shop/public_html/other'):
            with self.subTest(other=other), self.fixture([other]) as (actions, p, target, _):
                with self.assertRaisesRegex(ValueError, 'shared'):
                    worker.file_backup_plan(actions, p)
                self.assertTrue(target.exists())

    def test_symlink_website_directory_is_refused(self):
        with self.fixture() as (actions, p, target, _):
            renamed = target.with_name('actual')
            target.rename(renamed)
            target.symlink_to(renamed, target_is_directory=True)
            with self.assertRaises(OSError):
                worker.file_backup_plan(actions, p)
            self.assertEqual('website data', (renamed / 'index.html').read_text())

    def test_directory_replaced_after_validation_does_not_move_the_replacement(self):
        with self.fixture() as (actions, p, target, _):
            plan = worker.file_backup_plan(actions, p)
            try:
                target.rename(target.with_name('original'))
                target.mkdir()
                with self.assertRaisesRegex(ValueError, 'changed after confirmation'):
                    worker.move_files_to_backup(plan)
                self.assertTrue(target.exists())
                self.assertFalse(Path(plan['backup']).exists())
            finally:
                self.close(plan)

    def test_restore_never_overwrites_a_recreated_path(self):
        with self.fixture() as (actions, p, target, _):
            plan = worker.file_backup_plan(actions, p)
            try:
                worker.move_files_to_backup(plan)
                target.mkdir()
                (target / 'new.html').write_text('new data')
                with self.assertRaisesRegex(ValueError, 'recreated'):
                    worker.restore_files(plan)
                self.assertEqual('new data', (target / 'new.html').read_text())
                self.assertEqual('website data', (Path(plan['backup']) / 'index.html').read_text())
            finally:
                self.close(plan)

    def test_database_failure_restores_both_website_files_and_configuration(self):
        with self.fixture() as (actions, p, target, _), patch.object(worker, 'dns_plan', return_value=None):
            configuration = actions.directory / 'site.conf'
            configuration.write_text('original nginx configuration')
            def query(sql):
                if sql.startswith('DELETE FROM hosting_domains'):
                    raise RuntimeError('Database unavailable')
                return ''
            actions.a.sql.side_effect = query
            with self.assertRaisesRegex(RuntimeError, 'Database unavailable'):
                worker.delete(actions, {'changes': worker.FILES_SCOPE}, {}, p, None, {}, actions.directory / 'domain.json', False, configuration)
            self.assertEqual('website data', (target / 'index.html').read_text())
            self.assertEqual('original nginx configuration', configuration.read_text())

    def test_keep_files_scope_does_not_move_or_inspect_customer_files(self):
        with self.fixture() as (actions, p, target, _), patch.object(worker, 'dns_plan', return_value=None), \
                patch.object(worker, 'file_backup_plan') as backup:
            configuration = actions.directory / 'site.conf'
            configuration.write_text('nginx configuration')
            actions.a.sql.return_value = ''
            message = worker.delete(actions, {'changes': worker.SCOPE}, {}, p, None, {}, actions.directory / 'domain.json', False, configuration)
            self.assertIn('Website files were kept', message)
            self.assertTrue(target.exists())
            backup.assert_not_called()

    def test_empty_mail_registration_is_removed_for_the_confirmed_scope(self):
        with self.fixture() as (actions, p, target, _), patch.object(worker, 'dns_plan', return_value=None) as dns:
            p['account_id'] = 49
            actions.m.ROOT = ROOT
            actions.m.identifier.side_effect = int
            actions.op = {'requested_by': 2}
            actions.a.sql.side_effect = ['', '81', '', '']
            mail = Mock()
            mail.foundation.return_value = True
            mail.trusted.return_value = ({'routing': 'local'}, {'owner': 49, 'enabled': 1})
            mail.rows.return_value = []
            mail.registry = {'domains': {p['name']: {'routing': 'local'}}, 'aliases': {}, 'mailboxes': {}}
            mail.sql.side_effect = ['', '0']
            mail.condition.return_value = "CAST(name AS BINARY)=0x6161"
            actions.m.load.return_value.Manager.return_value = mail
            configuration = actions.directory / 'site.conf'
            configuration.write_text('nginx configuration')
            result = worker.delete(actions, {'changes': worker.RESELLER_MAIL_SCOPE}, {}, p, None, {}, actions.directory / 'domain.json', False, configuration)
            self.assertIn('Empty mail registration removed', result)
            self.assertNotIn(p['name'], mail.registry['domains'])
            dns.assert_called_once_with(actions, p, 81)
            self.assertTrue(target.exists())

    def test_mail_dependent_domain_is_refused_before_web_or_mail_changes(self):
        with self.fixture() as (actions, p, target, _):
            p['account_id'] = 49
            actions.m.ROOT = ROOT
            actions.m.identifier.side_effect = int
            actions.op = {'requested_by': 2}
            actions.m.DomainDeletionBlocked = ValueError
            actions.a.sql.return_value = '81'
            mail = Mock()
            mail.trusted.return_value = ({'routing': 'local'}, {'owner': 49, 'enabled': 1})
            mail.rows.return_value = [{'domain': p['name']}]
            actions.m.load.return_value.Manager.return_value = mail
            with self.assertRaisesRegex(ValueError, 'mail resources'):
                worker.empty_reseller_mail_domain(actions, p)
            mail.sql.assert_not_called()
            mail.save.assert_not_called()
            self.assertTrue(target.exists())

    def test_worker_refuses_file_removal_without_its_separate_confirmation(self):
        for changes in ({'delete_scope': 'website_files_backup_v3'}, {'delete_scope': 'website_files_backup_v3', 'files_confirmation': 'DELETE'}):
            with self.subTest(changes=changes), self.assertRaisesRegex(ValueError, 'Review and confirm'):
                worker.delete(Mock(), {'changes': changes}, {}, {}, None, {}, None, False, None)

    def test_cross_filesystem_backup_is_refused_before_moving_files(self):
        with self.fixture() as (actions, p, target, _):
            original_fstat = os.fstat
            def fstat(descriptor):
                info = original_fstat(descriptor)
                if os.readlink('/proc/self/fd/' + str(descriptor)) == str(actions.directory):
                    return types.SimpleNamespace(st_dev=info.st_dev + 1)
                return info
            with patch.object(worker.os, 'fstat', side_effect=fstat):
                with self.assertRaisesRegex(ValueError, 'different filesystems'):
                    worker.file_backup_plan(actions, p)
            self.assertTrue(target.exists())


if __name__ == '__main__':
    unittest.main()
