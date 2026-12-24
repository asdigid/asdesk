import importlib.util
import json
from contextlib import contextmanager
from pathlib import Path
import sys
import tempfile
import time
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2]
loader = importlib.util.spec_from_file_location('global_website_webmail_under_test', ROOT / 'server-agent/web_server.py')
web = importlib.util.module_from_spec(loader)
loader.loader.exec_module(web)


@contextmanager
def acquired(*args, **kwargs):
    yield True


def candidate(number, name):
    return {'kind': 'account', 'id': number, 'name': name, 'username': 'customer' + str(number), 'ssl': 'issued'}


class GlobalWebsiteWebmailTest(unittest.TestCase):
    def agent(self, root):
        agent = Mock()
        agent.STATE = root
        agent.foreground_waiting.return_value = False
        agent.root_owned.side_effect = lambda path, *args: path.lstat()
        agent.queue_lock = acquired
        agent.sql_text.side_effect = repr

        def create(path, text, mode):
            with path.open('x') as stream:
                stream.write(text)
            path.chmod(mode)

        agent.create_file.side_effect = create
        return agent

    def policy(self, enabled=True):
        return {'version': 1, 'enabled': enabled, 'requested_by': 3, 'needs_reconcile': False}

    def test_command_does_not_limit_nginx_log_file_sizes(self):
        with tempfile.TemporaryDirectory() as directory:
            log = Path(directory) / 'existing.log'
            log.write_bytes(b'x' * 365209)
            code, _, error = web.command([sys.executable, '-c', 'import sys; open(sys.argv[1], "ab").write(b"x")', str(log)])
            self.assertEqual(0, code, error)
            self.assertEqual(365210, log.stat().st_size)

    def test_command_drains_large_stdout_and_stderr_with_bounded_capture(self):
        code, out, error = web.command([sys.executable, '-c', 'import sys; sys.stdout.write("x" * 400000); sys.stderr.write("y" * 400000)'])
        self.assertEqual(0, code)
        self.assertEqual(256 * 1024, len(out))
        self.assertEqual(256 * 1024, len(error))

    def test_snapshot_preview_is_compatible_with_the_real_renderer_without_customer_settings(self):
        spec = importlib.util.spec_from_file_location('asdig_preview_renderer_test', ROOT / 'server-agent/agent.py')
        agent = importlib.util.module_from_spec(spec)
        sys.modules[spec.name] = agent
        spec.loader.exec_module(agent)
        with patch.object(agent, 'manual_website_certificate', return_value=None) as certificate, \
                patch.object(agent, 'modsecurity_site_rules') as waf, \
                patch.object(agent, 'site_logs_enabled') as logs:
            templates = web.preview_templates(agent)
        self.assertIn('server_name example.com;', templates['http'])
        self.assertIn('listen 443 ssl;', templates['https'])
        certificate.assert_called_once_with(web.SITES / '.asdig-template-preview.conf', 'example.com')
        waf.assert_not_called()
        logs.assert_not_called()

    def test_nginx_configuration_and_service_errors_are_reported_separately(self):
        with patch.object(web, 'command', return_value=(1, '', 'syntax error')):
            with self.assertRaisesRegex(ValueError, 'configuration test failed'):
                web.require_running_nginx()
        with patch.object(web, 'command', side_effect=[(0, '', ''), (3, '', 'inactive')]):
            with self.assertRaisesRegex(ValueError, 'could not confirm nginx.service is active'):
                web.require_running_nginx()

    def test_policy_defaults_disabled_and_is_saved_privately(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            agent = self.agent(root)
            self.assertFalse(web.read_webmail_policy(agent)['enabled'])
            policy = self.policy()
            web.save_webmail_policy(agent, policy)
            self.assertEqual(policy, web.read_webmail_policy(agent))
            self.assertEqual(0o600, (root / web.WEBMAIL_POLICY_NAME).stat().st_mode & 0o777)

    def test_explicit_disabled_and_inherited_settings_have_different_persistent_representations(self):
        self.assertFalse(web.webmail_enabled({'webmail_path': 0, '_webmail_default': 1}))
        self.assertTrue(web.webmail_enabled({'_webmail_default': 1}))
        self.assertIn(web.WEBMAIL_DISABLED, web.redirect_text([], {'webmail_path': 0}))
        self.assertIn(web.WEBMAIL_INHERITED, web.redirect_text([], {'_webmail_default': 1}))
        with self.assertRaises(ValueError):
            web.validate_overrides({'_webmail_default': 1})

    def test_global_apply_preserves_overrides_updates_inheriting_sites_and_reports_conflicts(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            worker = Mock()
            worker.a = self.agent(root)
            worker.operation = {'action': 'web_mail_path_apply', 'requested_by': 3}
            rows = [candidate(1, 'disabled.example'), candidate(2, 'enabled.example'), candidate(3, 'ready.example'), candidate(4, 'conflict.example')]
            worker.a.account_site_file.side_effect = lambda number, username: root / f'customer{number}.conf'
            snapshots = [({}, {'webmail_path': 0}), ({}, {'webmail_path': 1}), ({}, {'client_max_body_size': 25}), ({}, {})]
            overrides = [item[1] for item in snapshots]
            calls = []

            def apply(current, payload, child):
                self.assertEqual('web_host_apply', current.operation['action'])
                calls.append(payload)
                if payload['site'] == 'customer4.conf':
                    raise ValueError('Existing website route /mail returned HTTP 200')
                self.assertEqual({'client_max_body_size': 25}, payload['overrides'])
                return 'Managed website configuration saved and NGINX reloaded.'

            with patch.object(web, 'require_running_nginx'), \
                    patch.object(web, 'webmail_candidates', return_value=rows), \
                    patch.object(web, 'redirect_target', return_value=(root / 'rules', Mock())), \
                    patch.object(web, 'read_redirect_file', return_value='trusted site'), \
                    patch.object(web, 'inspect_redirects', side_effect=[(None, [], item) for item in overrides]), \
                    patch.object(web, 'apply_redirects', side_effect=apply):
                result = web.apply_webmail_defaults(worker, {'enabled': 1}, root)
            self.assertEqual({'updated': 1, 'unchanged': 0, 'override': 2, 'skipped': 1}, result['counts'])
            self.assertEqual('conflict.example', result['rows'][0]['domain'])
            self.assertEqual(2, len(calls))
            self.assertEqual('web_mail_path_apply', worker.operation['action'])
            policy = web.read_webmail_policy(worker.a)
            self.assertTrue(policy['enabled'])
            self.assertFalse(policy['needs_reconcile'])
            self.assertEqual(web.webmail_candidates_revision(rows), policy['candidate_revision'])

    def test_lite_global_apply_preserves_its_own_overrides_and_leaves_mail_policy_disabled(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            worker = Mock()
            worker.a = self.agent(root)
            worker.operation = {'action': 'web_mail_path_apply', 'requested_by': 3}
            rows = [candidate(1, 'disabled.example'), candidate(2, 'enabled.example'), candidate(3, 'ready.example'), candidate(4, 'conflict.example')]
            worker.a.account_site_file.side_effect = lambda number, username: root / f'customer{number}.conf'
            snapshots = [({}, {'webmail_lite_path': 0}), ({}, {'webmail_lite_path': 1}), ({}, {'client_max_body_size': 25}), ({}, {})]
            overrides = [item[1] for item in snapshots]
            calls = []

            def apply(current, payload, child):
                self.assertEqual('web_host_apply', current.operation['action'])
                calls.append(payload)
                if payload['site'] == 'customer4.conf':
                    raise ValueError('Existing website route /mail returned HTTP 200')
                self.assertEqual({'client_max_body_size': 25}, payload['overrides'])
                return 'Managed website configuration saved and NGINX reloaded.'

            with patch.object(web, 'require_running_nginx'), \
                    patch.object(web, 'webmail_candidates', return_value=rows), \
                    patch.object(web, 'redirect_target', return_value=(root / 'rules', Mock())), \
                    patch.object(web, 'read_redirect_file', return_value='trusted site'), \
                    patch.object(web, 'inspect_redirects', side_effect=[(None, [], item) for item in overrides]), \
                    patch.object(web, 'apply_redirects', side_effect=apply):
                result = web.apply_webmail_defaults(worker, {'enabled': 1, 'shortcut': 'webmail'}, root)
            self.assertEqual({'updated': 1, 'unchanged': 0, 'override': 2, 'skipped': 1}, result['counts'])
            self.assertEqual('conflict.example', result['rows'][0]['domain'])
            self.assertEqual(2, len(calls))
            self.assertEqual('web_mail_path_apply', worker.operation['action'])
            policy = web.read_shortcut_policy(worker.a, 'webmail')
            self.assertTrue(policy['enabled'])
            self.assertFalse(web.read_webmail_policy(worker.a)['enabled'])
            self.assertFalse(policy['needs_reconcile'])
            self.assertEqual(web.webmail_candidates_revision(rows), policy['candidate_revision'])

    def test_batches_continue_automatically_after_yielding_to_other_server_work(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            worker = Mock()
            worker.a = self.agent(root)
            worker.a.foreground_waiting.side_effect = [True, False]
            worker.a.account_site_file.side_effect = lambda number, username: root / f'customer{number}.conf'
            worker.operation = {'action': 'web_mail_path_apply', 'requested_by': 3}
            rows = [candidate(1, 'first.example'), candidate(2, 'second.example')]
            first, second = root / 'operation-1', root / 'operation-2'
            first.mkdir()
            second.mkdir()
            with patch.object(web, 'require_running_nginx'), \
                    patch.object(web, 'webmail_candidates', return_value=rows), \
                    patch.object(web, 'redirect_target', return_value=(root / 'rules', Mock())), \
                    patch.object(web, 'read_redirect_file', return_value='trusted site'), \
                    patch.object(web, 'inspect_redirects', return_value=(None, [], {})), \
                    patch.object(web, 'apply_redirects', return_value='Website configuration saved.') as apply:
                initial = web.apply_webmail_defaults(worker, {'enabled': 1}, first)
                self.assertEqual(1, initial['remaining'])
                self.assertEqual(1, web.read_webmail_policy(worker.a)['cursor'])
                self.assertTrue(web.read_webmail_policy(worker.a)['needs_reconcile'])
                continuation = web.apply_webmail_defaults(worker, {'enabled': 1, 'automatic': True}, second)
            self.assertEqual(0, continuation['remaining'])
            self.assertEqual(2, continuation['counts']['updated'])
            self.assertFalse(web.read_webmail_policy(worker.a)['needs_reconcile'])
            self.assertEqual(['customer1.conf', 'customer2.conf'], [call.args[1]['site'] for call in apply.call_args_list])

    def test_stale_automatic_job_does_not_reenable_a_disabled_global_policy(self):
        worker = Mock()
        worker.operation = {'requested_by': 3}
        with patch.object(web, 'read_webmail_policy', return_value=self.policy(False)), patch.object(web, 'require_running_nginx') as check:
            result = web.apply_webmail_defaults(worker, {'enabled': 1, 'automatic': True}, Path('/unused'))
        self.assertIn('policy changed', result['message'])
        check.assert_not_called()

    def test_invalid_nginx_leaves_the_global_policy_unchanged(self):
        worker = Mock()
        with patch.object(web, 'read_webmail_policy', return_value=self.policy(False)), \
                patch.object(web, 'require_running_nginx', side_effect=ValueError('configuration test failed')), \
                patch.object(web, 'save_webmail_policy') as save:
            with self.assertRaisesRegex(ValueError, 'configuration test failed'):
                web.apply_webmail_defaults(worker, {'enabled': 1}, Path('/unused'))
            save.assert_not_called()

    def discover(self, policy, rows, *, authorized=True):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            inserts = []

            def sql(query):
                if query.startswith('SELECT COUNT(*) FROM users'):
                    return '1' if authorized else '0'
                if query.startswith('INSERT INTO server_settings_operations'):
                    inserts.append(query)
                return ''

            agent.sql.side_effect = sql
            with patch.object(web, 'read_webmail_policy', return_value=policy.copy()), \
                    patch.object(web, 'webmail_candidates', return_value=rows), \
                    patch.object(web, 'save_webmail_policy'), patch.object(web.time, 'time', return_value=2000):
                queued = web.queue_webmail_defaults(agent)
            return queued, inserts

    def test_future_webmail_sites_queue_the_webmail_policy_independently_of_mail(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            web.save_shortcut_policy(agent, self.policy(), 'webmail')
            inserts = []
            def sql(query):
                if query.startswith('SELECT COUNT(*) FROM users'):
                    return '1'
                if query.startswith('INSERT INTO server_settings_operations'):
                    inserts.append(query)
                return ''
            agent.sql.side_effect = sql
            with patch.object(web, 'webmail_candidates', return_value=[candidate(1, 'new.example')]):
                self.assertTrue(web.queue_webmail_defaults(agent, 'webmail'))
            self.assertEqual(1, len(inserts))
            self.assertIn('"shortcut": "webmail"', inserts[0])
            self.assertFalse(web.read_webmail_policy(agent)['enabled'])
            self.assertTrue(web.read_shortcut_policy(agent, 'webmail')['enabled'])
            self.assertEqual(0o600, (Path(directory) / 'website-webmail-lite-policy.json').stat().st_mode & 0o777)

    def test_new_ready_domain_is_discovered_and_queued_automatically(self):
        policy = self.policy()
        policy.update(candidate_revision=web.webmail_candidates_revision([]), last_reconciled=1990)
        queued, inserts = self.discover(policy, [candidate(1, 'new.example')])
        self.assertTrue(queued)
        self.assertEqual(1, len(inserts))
        self.assertIn('web_mail_path_apply', inserts[0])
        self.assertIn('"automatic": true', inserts[0])
        self.assertIn('"enabled": 1', inserts[0])

    def test_unchanged_sites_are_not_queued_until_the_retry_interval(self):
        rows = [candidate(1, 'existing.example')]
        policy = self.policy()
        policy.update(candidate_revision=web.webmail_candidates_revision(rows), last_reconciled=1990)
        self.assertEqual((False, []), self.discover(policy, rows))
        policy['last_reconciled'] = -2000
        self.assertTrue(self.discover(policy, rows)[0])

    def test_disabled_default_and_revoked_administrator_cannot_queue_future_changes(self):
        self.assertEqual((False, []), self.discover(self.policy(False), []))
        self.assertEqual((False, []), self.discover(self.policy(), [candidate(1, 'new.example')], authorized=False))

    def test_interrupted_global_disable_is_retried_without_reenabling_it(self):
        policy = self.policy(False)
        policy['needs_reconcile'] = True
        queued, inserts = self.discover(policy, [candidate(1, 'existing.example')])
        self.assertTrue(queued)
        self.assertIn('"enabled": 0', inserts[0])

    def test_global_recovery_reconciles_each_site_journal(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'site-1').mkdir()
            (root / 'site-2').mkdir()
            worker = Mock()
            with patch.object(web, 'recover_redirects', return_value=(True, 'committed')) as recover:
                committed, message = web.recover_webmail_defaults(worker, root)
            self.assertFalse(committed)
            self.assertEqual(2, recover.call_count)
            self.assertIn('retried automatically', message)

    def test_queue_recovery_discovers_default_work_and_still_picks_up_other_queues(self):
        spec = importlib.util.spec_from_file_location('queue_webmail_under_test', ROOT / 'server-agent/queue_wakeup.py')
        queue = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(queue)
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'website-webmail-policy.json').write_text('{}')
            (root / 'web_server.py').write_text('def queue_webmail_defaults(agent, shortcut="mail"):\n    agent.discovered = True\n')
            agent = Mock()
            agent.STATE = root
            agent.discovered = False
            agent.sql.side_effect = lambda query: '1' if query == queue.QUERIES['server-settings'] else ''
            start = Mock()
            with patch.object(queue, 'ROOT', root), patch.object(queue, 'trusted'):
                queue.recover(agent, start)
            self.assertTrue(agent.discovered)
            start.assert_called_once_with(['/usr/bin/systemctl', 'start', '--no-block', 'asdig-queue@server-settings.service'])


if __name__ == '__main__':
    unittest.main()
