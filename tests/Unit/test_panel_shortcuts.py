import importlib.util
import json
from contextlib import nullcontext
from pathlib import Path
import tempfile
import subprocess
import unittest
from unittest.mock import Mock, patch

spec = importlib.util.spec_from_file_location('panel_shortcuts_web', Path(__file__).resolve().parents[2] / 'server-agent/web_server.py')
web = importlib.util.module_from_spec(spec)
spec.loader.exec_module(web)


class PanelShortcutsTest(unittest.TestCase):
    def site(self, root):
        return 'server {\n    listen 443 ssl;\n    server_name customer.example;\n    root ' + str(root) + ';\n}\n'

    def worker(self):
        worker = Mock()
        worker.configuration = {'server_ip': '192.0.2.40'}
        worker.operation = {'action': 'web_host_apply'}
        return worker

    def test_panel_and_whm_alias_configuration_passes_real_nginx_validation(self):
        specification = importlib.util.spec_from_file_location('panel_whm_proxy', Path(__file__).resolve().parents[2] / 'server-agent/global_service_proxy.py')
        proxy = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(proxy)
        with tempfile.TemporaryDirectory(prefix='asdig-panel-shortcut-nginx-') as directory:
            root = Path(directory)
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=whm.customer.example', '-keyout', str(root / 'privkey.pem'), '-out', str(root / 'fullchain.pem')], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            aliases = proxy.whm_server('customer.example', 'whm-cert').replace('/etc/letsencrypt/live/whm-cert/', str(root) + '/')
            aliases = aliases.replace('listen 80;', 'listen 18080;').replace('listen 443 ssl;', 'listen 18443 ssl;').replace('listen 2087 ssl;', 'listen 12087 ssl;')
            redirects = web.redirect_text([], {'_' + name + '_default': 1 for name in web.PANEL_SHORTCUTS})
            text = f'pid {root}/nginx.pid;\nerror_log stderr;\nevents {{}}\nhttp {{ access_log off;\n'
            for kind in ('client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'):
                text += f'{kind}_temp_path {root}/{kind};\n'
            text += 'server { listen 18081; server_name customer.example;\n' + redirects + '}\n' + aliases + '}\n'
            path = root / 'nginx.conf'
            path.write_text(text)
            result = subprocess.run(['nginx', '-t', '-p', str(root), '-c', str(path), '-e', 'stderr'], capture_output=True, text=True)
            if 'syntax is ok' in result.stderr and 'socket()' in result.stderr and 'Operation not permitted' in result.stderr:
                self.skipTest('NGINX accepted the syntax; this session forbids opening listener sockets')
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertNotIn('conflicting server name', result.stderr)

    def test_each_exact_shortcut_and_trailing_slash_keep_hostname_and_select_correct_destination(self):
        destinations = {
            'manage': '/', 'whm': ':2087/admin/login',
            'cpanel': ':2083/client/login', 'panel': ':2083/client/login', 'cwp': ':2083/client/login',
        }
        for name, destination in destinations.items():
            text = web.redirect_text([], {'_' + name + '_default': 1})
            for suffix in ('', '/'):
                self.assertIn('location = /' + name + suffix + ' { return 302 https://manage.$server_name' + destination + '; }', text)
            self.assertNotIn('location /' + name, text)

    def test_internal_settings_round_trip_with_mail_settings_and_explicit_disabled_override(self):
        overrides = {'_' + name + '_default': 1 for name in web.PANEL_SHORTCUTS}
        overrides.update(webmail_path=0, _webmail_lite_default=1)
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'SITES', Path(directory)):
            path = Path(directory) / ('asdig-account-1-' + 'a' * 64 + '.redirects')
            path.write_text(web.redirect_text([], overrides))
            agent = Mock()
            self.assertEqual(overrides, web.inspect_redirects(agent, '    include ' + str(path) + ';\n')[2])

    def test_files_and_dangling_symlinks_are_preserved_without_network_checks(self):
        for relative in ('cpanel', 'cpanel.php', 'cpanel.html', 'cpanel.htm'):
            with tempfile.TemporaryDirectory() as directory, patch.object(web, 'command') as command:
                (Path(directory) / relative).symlink_to('/does-not-exist')
                with self.assertRaisesRegex(ValueError, 'file or directory'):
                    web.check_panel_shortcut(self.worker(), self.site(directory), [], 'cpanel')
                command.assert_not_called()

    def test_existing_redirect_subtrees_are_preserved(self):
        with self.assertRaisesRegex(ValueError, 'Existing redirect'):
            web.check_panel_shortcut(self.worker(), '', [{'source': '/cpanel/custom'}], 'cpanel')

    def test_dynamic_routes_and_unverifiable_routes_are_skipped(self):
        for code, status in ((0, '200'), (0, '302'), (0, '403'), (60, '000')):
            with tempfile.TemporaryDirectory() as directory, patch.object(web, 'command', return_value=(code, status, '')):
                with self.assertRaisesRegex(ValueError, 'Existing route'):
                    web.check_panel_shortcut(self.worker(), self.site(directory), [], 'cpanel')

    def test_absent_paths_require_verified_customer_manage_login_without_following_redirects(self):
        dns = [(2, 1, 6, '', ('192.0.2.40', 2083))]
        for name in ('cpanel', 'whm'):
            with tempfile.TemporaryDirectory() as directory, patch.object(web.socket, 'getaddrinfo', return_value=dns), patch.object(web, 'command', side_effect=[(0, '404', ''), (0, '410', ''), (0, '200', '')]) as command:
                web.check_panel_shortcut(self.worker(), self.site(directory), [], name)
                expected = ':2087/admin/login' if name == 'whm' else ':2083/client/login'
                self.assertIn('https://manage.customer.example' + expected, command.call_args.args[0])
                for call in command.call_args_list:
                    self.assertNotIn('-k', call.args[0])
                    self.assertNotIn('--location', call.args[0])

    def test_unready_manage_dns_is_skipped(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(web.socket, 'getaddrinfo', return_value=[]), patch.object(web, 'command', return_value=(0, '404', '')):
            with self.assertRaisesRegex(ValueError, 'not ready in DNS'):
                web.check_panel_shortcut(self.worker(), self.site(directory), [], 'panel')

    def test_verification_requires_the_exact_customer_redirect_and_both_path_forms(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'command', return_value=(0, '302\nhttps://manage.customer.example:2087/admin/login', '')) as command:
            web.verify_panel_shortcuts(self.site(directory), {'_whm_default': 1}, None)
        self.assertEqual(2, command.call_count)

    def test_wrong_redirect_is_rejected_so_the_existing_transaction_rolls_back(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'command', return_value=(0, '302\nhttps://wrong.example/', '')), patch.object(web.time, 'monotonic', side_effect=[0, 16]):
            with self.assertRaisesRegex(ValueError, 'rolled back'):
                web.verify_panel_shortcuts(self.site(directory), {'_panel_default': 1}, None)

    def test_each_global_policy_has_its_own_persistent_file_and_does_not_enable_mail(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = Mock()
            agent.STATE = Path(directory)
            agent.create_file.side_effect = lambda path, text, mode: path.write_text(text)
            policy = {'version': 1, 'enabled': True, 'requested_by': 1, 'needs_reconcile': True}
            for name in web.PANEL_SHORTCUTS:
                web.save_shortcut_policy(agent, policy, name)
                self.assertEqual(policy, web.read_shortcut_policy(agent, name))
                self.assertTrue((Path(directory) / ('website-' + name + '-policy.json')).exists())
            self.assertFalse(web.read_webmail_policy(agent)['enabled'])

    def test_whm_alias_discovery_queues_existing_service_worker_and_respects_unchanged_inventory(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = Mock()
            agent.STATE = Path(directory)
            agent.create_file.side_effect = lambda path, text, mode: path.write_text(text)
            agent.queue_lock.return_value = nullcontext(True)
            agent.run.return_value = 'medina.example'
            agent.sql_text.side_effect = repr
            def sql(query):
                if query.startswith('SELECT 1 FROM'):
                    return ''
                if query.startswith('SELECT COUNT'):
                    return '1'
                if query.startswith('SELECT email'):
                    return 'admin@example.com'
                return ''
            agent.sql.side_effect = sql
            policy = {'version': 1, 'enabled': True, 'requested_by': 1, 'needs_reconcile': False, 'alias_enabled': True, 'manage_target': 'https://manage.example.com:2087'}
            web.save_shortcut_policy(agent, policy, 'whm')
            with patch.object(web, 'webmail_candidates', return_value=[{'name': 'customer.example'}]):
                self.assertTrue(web.queue_whm_aliases(agent))
                self.assertFalse(web.queue_whm_aliases(agent))
            inserts = [call.args[0] for call in agent.sql.call_args_list if call.args[0].startswith('INSERT')]
            self.assertEqual(1, len(inserts))
            self.assertIn('service_proxy_apply', inserts[0])
            payload = json.loads(agent.sql_text.call_args.args[0])
            self.assertEqual('whm', payload['proxy_service'])
            self.assertEqual('https://manage.example.com:2087', payload['whm_target'])

    def test_one_conflict_does_not_block_other_shortcuts_and_existing_website_rollback_is_used(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'SITES', Path(directory)):
            root = Path(directory)
            rules = root / ('asdig-account-1-' + 'a' * 64 + '.redirects')
            old = self.site(root)
            worker = self.worker()
            def render(enabled, logs=None):
                return old + ('    include ' + str(rules) + ';\n' if enabled else '')
            def check(worker, site, redirects, shortcut):
                if shortcut == 'cpanel':
                    raise ValueError('Existing route /cpanel returned HTTP 200.')
            with patch.object(web, 'redirect_target', return_value=(rules, render)), patch.object(web, 'read_redirect_file', side_effect=lambda agent, path: None if path == rules else old), patch.object(web, 'read_shortcut_policy', side_effect=lambda agent, name: {'enabled': name in web.PANEL_SHORTCUTS}), patch.object(web, 'check_panel_shortcut', side_effect=check), patch.object(web, 'require_running_nginx'), patch.object(web, 'redirect_state') as write, patch.object(web, 'verify_panel_shortcuts'):
                message = web.apply_redirects(worker, {'site': 'customer.example.conf', 'revision': web.redirect_revision(old, None), 'overrides': {}}, root)
            self.assertIn('Skipped: /cpanel:', message)
            saved = write.call_args.args[1]['new_rules']
            self.assertNotIn('location = /cpanel', saved)
            for name in ('panel', 'cwp', 'whm'):
                self.assertIn('location = /' + name, saved)
            worker.save.assert_any_call(root / 'redirects-before.json', write.call_args.args[1])


if __name__ == '__main__':
    unittest.main()
