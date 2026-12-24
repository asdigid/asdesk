import importlib.util
import os
from pathlib import Path
from types import SimpleNamespace
import tempfile
import unittest
from unittest.mock import Mock, patch

specification = importlib.util.spec_from_file_location('desk_path_migration', Path(__file__).resolve().parents[2] / 'server-agent/migrate_installation.py')
migration = importlib.util.module_from_spec(specification)
specification.loader.exec_module(migration)


class DeskPathMigrationTest(unittest.TestCase):
    def test_rewrite_updates_only_the_application_path_prefix(self):
        self.assertEqual('root /opt/asdig/desk/public;\nWorkingDirectory=/opt/asdig/desk\n/opt/asdig/panel-other/data', migration.rewrite('root /opt/asdig/panel/public;\nWorkingDirectory=/opt/asdig/panel\n/opt/asdig/panel-other/data'))

    def test_plan_is_read_only_and_includes_absolute_storage_links(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config = root / 'site.conf'
            original = 'root /opt/asdig/panel/public;'
            config.write_text(original)
            link = root / 'storage'
            link.symlink_to('/opt/asdig/panel/storage/app/public')
            with patch.object(migration, 'candidates', return_value=[config, link]):
                changes = migration.plan()
            self.assertEqual(original, config.read_text())
            self.assertEqual('/opt/asdig/panel/storage/app/public', os.readlink(link))
            self.assertEqual(['file', 'link'], [change['kind'] for change in changes])
            self.assertEqual('/opt/asdig/desk/storage/app/public', changes[1]['after'])

    def test_atomic_replacement_preserves_file_owner_and_mode(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / 'config'
            path.write_text('before')
            path.chmod(0o640)
            original = path.stat()
            migration.replace(path, 'after')
            self.assertEqual('after', path.read_text())
            self.assertEqual(original.st_uid, path.stat().st_uid)
            self.assertEqual(original.st_gid, path.stat().st_gid)
            self.assertEqual(0o640, path.stat().st_mode & 0o777)

    def test_selinux_rules_preserve_context_and_ignore_similarly_named_applications(self):
        output = '/opt/asdig/panel(/.*)? all files system_u:object_r:httpd_sys_content_t:s0\n/opt/asdig/panel/storage(/.*)? all files system_u:object_r:httpd_sys_rw_content_t:s0\n/opt/asdig/panel-other(/.*)? all files system_u:object_r:other_t:s0\n'
        with patch.object(migration, 'run', return_value=output), patch.object(Path, 'exists', return_value=True):
            rules = migration.selinux_rules()
        self.assertEqual(2, len(rules))
        self.assertEqual('/opt/asdig/desk/storage(/.*)?', rules[1]['new'])
        self.assertEqual('httpd_sys_rw_content_t', rules[1]['type'])

    def test_ambiguous_selinux_equivalence_is_refused_before_changes(self):
        with patch.object(migration, 'run', return_value='/opt/asdig/panel = /var/www\n'), patch.object(Path, 'exists', return_value=True), self.assertRaisesRegex(ValueError, 'administrator review'):
            migration.selinux_rules()

    def test_https_checks_cover_chooser_and_both_login_ports(self):
        def run(command, **kwargs):
            return 'data-login-landing ASDIG Desk\n200'
        with patch.object(Path, 'read_text', return_value='server_name manage.customer.example;'), patch.object(migration, 'run', side_effect=run) as command:
            migration.health()
        urls = [call.args[0][-1] for call in command.call_args_list]
        self.assertEqual(['https://manage.customer.example:443/', 'https://manage.customer.example:2083/login', 'https://manage.customer.example:2083/client/login', 'https://manage.customer.example:2087/admin/login'], urls)

    def test_wrong_application_cannot_pass_https_check(self):
        with patch.object(Path, 'read_text', return_value='server_name manage.customer.example;'), patch.object(migration, 'run', return_value='Other application\n200'), self.assertRaisesRegex(ValueError, 'HTTPS check failed'):
            migration.health()

    def test_atomic_link_replacement_preserves_link_ownership(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / 'storage'
            path.symlink_to('/opt/asdig/panel/storage/app/public')
            owner = path.lstat().st_uid
            migration.replace(path, '/opt/asdig/desk/storage/app/public')
            self.assertTrue(path.is_symlink())
            self.assertEqual(owner, path.lstat().st_uid)
            self.assertEqual('/opt/asdig/desk/storage/app/public', os.readlink(path))

    def test_environment_path_changes_do_not_rewrite_password_values(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            old, new = root / 'panel', root / 'desk'
            old.mkdir()
            env = old / '.env'
            env.write_text('APP_BASE_PATH=' + str(old) + '\nDB_PASSWORD=' + str(old) + '/secret\n')
            with patch.object(migration, 'OLD', old), patch.object(migration, 'NEW', new), patch.object(migration, 'candidates', return_value=[env]):
                changes = migration.plan()
            self.assertIn('APP_BASE_PATH=' + str(new), changes[0]['after'])
            self.assertIn('DB_PASSWORD=' + str(old) + '/secret', changes[0]['after'])

    def test_stale_bootstrap_paths_are_backed_up_before_laravel_is_restarted(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            cache = root / 'desk/bootstrap/cache'
            cache.mkdir(parents=True)
            backup = root / 'backup'
            backup.mkdir()
            (cache / 'config.php').write_text('cached old absolute path')
            (cache / 'routes-v7.php').write_text('cached route paths')
            (cache / 'services.php').write_text('provider names')
            migration.clear_bootstrap_caches(root / 'desk', backup)
            self.assertFalse((cache / 'config.php').exists())
            self.assertFalse((cache / 'routes-v7.php').exists())
            self.assertEqual('provider names', (cache / 'services.php').read_text())
            saved = next(backup.glob('bootstrap-cache-*/config.php'))
            self.assertEqual('cached old absolute path', saved.read_text())
            self.assertEqual(0o600, saved.stat().st_mode & 0o777)

    def test_home_change_preserves_uid_gid_shell_password_and_other_accounts(self):
        before = 'root:x:0:0:root:/root:/bin/bash\nasdig:x:995:995:Service user:/opt/asdig/panel:/bin/bash\ncustomer:x:1001:1001::/home/customer:/bin/bash\n'
        after = migration.home_entry(before, '/opt/asdig/panel', '/opt/asdig/desk', 995, 995)
        self.assertEqual(before.replace('Service user:/opt/asdig/panel:', 'Service user:/opt/asdig/desk:'), after)
        self.assertEqual(before, migration.home_entry(after, '/opt/asdig/desk', '/opt/asdig/panel', 995, 995))
        self.assertEqual(before, migration.home_entry(before, '/opt/asdig/desk', '/opt/asdig/panel', 995, 995))

    def test_home_change_refuses_changed_identity_or_duplicate_entries(self):
        before = 'asdig:x:995:995::/opt/asdig/panel:/bin/bash\n'
        for content, uid, home in ((before, 1000, '/opt/asdig/panel'), (before, 995, '/other'), (before + before, 995, '/opt/asdig/panel'), ('root:x:0:0::/root:/bin/bash\n', 995, '/opt/asdig/panel')):
            with self.subTest(content=content, uid=uid, home=home), self.assertRaises(ValueError):
                migration.home_entry(content, home, '/opt/asdig/desk', uid, 995)

    def test_home_change_cannot_point_to_an_unapproved_directory(self):
        before = 'asdig:x:995:995::/opt/asdig/panel:/bin/bash\n'
        with self.assertRaises(ValueError):
            migration.home_entry(before, '/opt/asdig/panel', '/root', 995, 995)

    def fixture(self, root):
        old, new, state = root / 'panel', root / 'desk', root / 'state'
        (old / 'storage/framework').mkdir(parents=True)
        (old / 'user-data').write_text('preserved customer-independent app data')
        config = root / 'nginx.conf'
        config.write_text('root ' + str(old) + '/public;')
        state.mkdir()
        account = SimpleNamespace(pw_uid=os.getuid(), pw_dir=str(old))
        def artisan(directory, *args):
            down = directory / 'storage/framework/down'
            if args[0] == 'down':down.write_text('{}')
            if args[0] == 'up':down.unlink(missing_ok=True)
            return ''
        return old, new, state, config, account, artisan

    def test_apply_moves_data_updates_home_and_leaves_no_legacy_symlink(self):
        with tempfile.TemporaryDirectory() as temporary:
            old, new, state, config, account, artisan = self.fixture(Path(temporary))
            def run(command, **kwargs):
                if str(command[0]) == '/usr/sbin/usermod':account.pw_dir = command[2]
                return ''
            with patch.object(migration, 'OLD', old), patch.object(migration, 'NEW', new), patch.object(migration, 'STATE', state), patch.object(migration, 'candidates', return_value=[config]), patch.object(migration.pwd, 'getpwnam', return_value=account), patch.object(migration, 'run', side_effect=run), patch.object(migration, 'artisan', side_effect=artisan), patch.object(migration, 'units', return_value=[]), patch.object(migration, 'health') as health, patch.object(migration, 'change_home', side_effect=lambda expected, destination, backup: setattr(account, 'pw_dir', str(destination))):
                migration.apply(migration.plan(), [])
            self.assertFalse(old.exists())
            self.assertFalse(old.is_symlink())
            self.assertEqual(str(new), account.pw_dir)
            self.assertEqual('preserved customer-independent app data', (new / 'user-data').read_text())
            self.assertEqual('root ' + str(new) + '/public;', config.read_text())
            self.assertFalse((new / 'storage/framework/down').exists())
            health.assert_called_once_with(False)

    def test_failed_nginx_validation_restores_directory_home_and_configuration(self):
        with tempfile.TemporaryDirectory() as temporary:
            old, new, state, config, account, artisan = self.fixture(Path(temporary))
            failures = [True]
            def run(command, **kwargs):
                if str(command[0]) == '/usr/sbin/usermod':account.pw_dir = command[2]
                if str(command[0]) == '/usr/sbin/nginx' and failures:
                    failures.pop()
                    raise RuntimeError('Nginx rejected new configuration')
                return ''
            with patch.object(migration, 'OLD', old), patch.object(migration, 'NEW', new), patch.object(migration, 'STATE', state), patch.object(migration, 'candidates', return_value=[config]), patch.object(migration.pwd, 'getpwnam', return_value=account), patch.object(migration, 'run', side_effect=run), patch.object(migration, 'artisan', side_effect=artisan), patch.object(migration, 'units', return_value=[]), patch.object(migration, 'health'), patch.object(migration.signal, 'signal'), patch.object(migration, 'change_home', side_effect=lambda expected, destination, backup: setattr(account, 'pw_dir', str(destination))), self.assertRaisesRegex(RuntimeError, 'Original installation restored'):
                migration.apply(migration.plan(), [])
            self.assertTrue(old.is_dir())
            self.assertFalse(new.exists())
            self.assertEqual(str(old), account.pw_dir)
            self.assertEqual('root ' + str(old) + '/public;', config.read_text())
            self.assertFalse((old / 'storage/framework/down').exists())

    def test_existing_destination_is_never_overwritten(self):
        with tempfile.TemporaryDirectory() as temporary:
            old, new, state, _, account, _ = self.fixture(Path(temporary))
            new.mkdir()
            with patch.object(migration, 'OLD', old), patch.object(migration, 'NEW', new), patch.object(migration, 'STATE', state), patch.object(migration.pwd, 'getpwnam', return_value=account), self.assertRaisesRegex(ValueError, 'Destination already exists'):
                migration.apply([], [])
            self.assertTrue(old.is_dir())


if __name__ == '__main__':
    unittest.main()
