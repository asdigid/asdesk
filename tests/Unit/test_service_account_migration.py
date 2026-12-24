from contextlib import nullcontext
import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

SOURCE = Path(__file__).resolve().parents[2] / 'server-agent/migrate_service_account.py'
spec = importlib.util.spec_from_file_location('service_account_migration', SOURCE)
migration = importlib.util.module_from_spec(spec)
spec.loader.exec_module(migration)


class ServiceAccountMigrationTest(unittest.TestCase):
    def test_rewrites_identity_fields_without_changing_service_resources(self):
        examples = [
            ('/etc/opt/remi/php84/php-fpm.d/asdig.conf',
             '[asdig]\nuser = asdig\ngroup = asdig ; asdig\nlisten = /run/asdig.sock\nlisten.acl_users = nginx,asdig\n',
             '[asdig]\nuser = asdesk\ngroup = asdesk ; asdig\nlisten = /run/asdig.sock\nlisten.acl_users = nginx,asdesk\n'),
            ('/etc/systemd/system/asdig-example.service',
             'User=asdig\nGroup=asdig\nWorkingDirectory=/opt/asdig/desk\nExecStart=/usr/bin/php artisan asdig:test\n',
             'User=asdesk\nGroup=asdesk\nWorkingDirectory=/opt/asdig/desk\nExecStart=/usr/bin/php artisan asdig:test\n'),
            ('/etc/sudoers.d/asdig-agent',
             'User_Alias PANEL = asdig, hosting\n%asdig ALL=(root) /usr/local/bin/asdig-agent\nroot ALL=(asdig : asdig) /usr/bin/id\n',
             'User_Alias PANEL = asdesk, hosting\n%asdesk ALL=(root) /usr/local/bin/asdig-agent\nroot ALL=(asdesk : asdesk) /usr/bin/id\n'),
            ('/etc/tmpfiles.d/asdig-queue.conf', 'f /run/asdig-queue/mail 0660 root asdig -\n',
             'f /run/asdig-queue/mail 0660 root asdesk -\n'),
            ('/etc/cron.d/asdig', '@daily asdig /usr/bin/php /opt/asdig/desk/artisan\n',
             '@daily asdesk /usr/bin/php /opt/asdig/desk/artisan\n'),
            ('/etc/ssh/sshd_config.d/service.conf', 'AllowUsers asdig@192.0.2.* customer\nMatch User asdig Group asdig\n',
             'AllowUsers asdesk@192.0.2.* customer\nMatch User asdesk Group asdesk\n'),
            ('/usr/local/sbin/deploy', 'chown asdig:asdig file\ngetent group asdig\nsudo -u asdig true\n',
             'chown asdesk:asdesk file\ngetent group asdesk\nsudo -u asdesk true\n'),
            ('/usr/local/libexec/asdig-agent/client_tool_workspaces.py',
             "group = grp.getgrnam('asdig').gr_gid\nselector = 'asdig'\npath = '/var/vmail/asdig'\n",
             "group = grp.getgrnam('asdesk').gr_gid\nselector = 'asdig'\npath = '/var/vmail/asdig'\n"),
            ('/usr/local/libexec/asdig-agent/agent.py', "RESERVED = set('root asdig nginx'.split())\n",
             "RESERVED = set('root asdig asdesk nginx'.split())\n"),
            ('/usr/local/sbin/asdig-server-migration',
             "#!/usr/bin/python3 -I\nos.chown(temporary, 0, grp.getgrnam('asdig').gr_gid)\n",
             "#!/usr/bin/python3 -I\nos.chown(temporary, 0, grp.getgrnam('asdesk').gr_gid)\n"),
            ('/usr/local/libexec/asdig-agent/monitoring_logs.py',
             "run(['/usr/sbin/runuser', '-u', 'asdig', '--', 'id'])\nrun(['mariadb', '-u', 'asdig'])\n",
             "run(['/usr/sbin/runuser', '-u', 'asdesk', '--', 'id'])\nrun(['mariadb', '-u', 'asdig'])\n"),
        ]
        for name, before, after in examples:
            with self.subTest(path=name):
                path = Path(name)
                self.assertEqual(after, migration.rewrite(path, before))
                self.assertEqual(after, migration.rewrite(path, after))

    def test_rollback_restores_partial_rename_and_original_configuration(self):
        with tempfile.TemporaryDirectory() as directory:
            backup = Path(directory)
            path = backup / 'live.conf'
            saved = backup / 'file-0'
            before, after = b'User=asdig\n', b'User=asdesk\n'
            path.write_bytes(after)
            saved.write_bytes(before)
            journal = {'files': [{'path': str(path), 'backup': saved.name, 'before': migration.digest(before),
                                  'after': migration.digest(after)}], 'identity': {}, 'services': [], 'triggers': []}
            with patch.multiple(migration, root_file=lambda path: path.stat(),
                                affected_services=lambda paths: ([], [], []),
                                worker_lock=nullcontext,
                                no_account_processes=lambda: None, identity=lambda name: {},
                                move_cron=lambda *args: None, validate=lambda *args, **kwargs: None):
                with patch.object(migration, 'rename_identity') as rename:
                    migration.restore(backup, journal)
            rename.assert_called_once_with('asdig')
            self.assertEqual(before, path.read_bytes())
            self.assertEqual('rolled-back', journal['phase'])

    def test_rollback_refuses_to_overwrite_an_operator_change(self):
        with tempfile.TemporaryDirectory() as directory:
            backup = Path(directory)
            path = backup / 'live.conf'
            saved = backup / 'file-0'
            path.write_bytes(b'User=customer\n')
            saved.write_bytes(b'User=asdig\n')
            journal = {'files': [{'path': str(path), 'backup': saved.name,
                                  'before': migration.digest(saved.read_bytes()),
                                  'after': migration.digest(b'User=asdesk\n')}]}
            with patch.object(migration, 'root_file', side_effect=lambda path: path.stat()):
                with patch.object(migration, 'affected_services') as services:
                    with self.assertRaisesRegex(RuntimeError, 'Configuration changed'):
                        migration.restore(backup, journal)
            services.assert_not_called()
            self.assertEqual(b'User=customer\n', path.read_bytes())
