import importlib.util
import json
from contextlib import nullcontext
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

spec = importlib.util.spec_from_file_location('automatic_customer_proxy', Path(__file__).resolve().parents[2] / 'server-agent/global_service_proxy.py')
proxy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(proxy)


class ServiceAutomationTest(unittest.TestCase):
    def agent(self, root):
        agent = Mock()
        agent.STATE = root
        agent.queue_lock.return_value = nullcontext(True)
        agent.sql_text.side_effect = repr
        agent.sql.side_effect = lambda query: '' if query.startswith('SELECT 1 FROM') else '1'
        agent.run.return_value = 'medina.example'
        def create(path, text, mode):
            path.write_text(text)
            path.chmod(mode)
        agent.create_file.side_effect = create
        return agent

    def policy(self, agent, services=('manage',)):
        value = {'version': 1, 'requested_by': 1, 'services': {name: {'enabled': True, 'target': 'https://' + name + '.provider.example' + (':2087' if name == 'manage' else ':443'), 'email': 'admin@example.com', 'pending': True} for name in services}}
        proxy.save_automation(agent, value)
        return value

    def worker(self, agent):
        worker = Mock()
        worker.a = agent
        worker.operation = {'requested_by': 1}
        worker.configuration = {'server_ip': '8.8.8.8'}
        worker.identity.return_value = {'hostname': 'medina.example'}
        return worker

    def payload(self):
        return {'automatic': True, 'proxy_service': 'manage', 'expected_hostname': 'medina.example', 'manage_target': 'https://manage.provider.example:2087', 'email': 'admin@example.com'}

    def test_discovery_queues_manage_first_and_avoids_a_duplicate_pending_job(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent, ('manage', 'mail', 'webmail'))
            with patch.object(proxy, 'customer_domains', return_value=[{'domain': 'new.example', 'account_id': 1}]):
                self.assertTrue(proxy.queue_automatic(agent))
                payload = json.loads(agent.sql_text.call_args.args[0])
                self.assertEqual('manage', payload['proxy_service'])
                self.assertTrue(payload['automatic'])
                agent.sql.side_effect = lambda query: '1'
                self.assertFalse(proxy.queue_automatic(agent))
            self.assertEqual(1, sum(call.args[0].startswith('INSERT') for call in agent.sql.call_args_list))

    def test_pending_dns_retries_after_five_minutes_and_successful_inventory_waits_for_changes(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent)
            rows = [{'domain': 'new.example', 'account_id': 1}]
            with patch.object(proxy, 'customer_domains', return_value=rows), patch.object(proxy.time, 'time', return_value=1000):
                self.assertTrue(proxy.queue_automatic(agent))
                self.assertFalse(proxy.queue_automatic(agent))
            with patch.object(proxy, 'customer_domains', return_value=rows), patch.object(proxy.time, 'time', return_value=1301):
                self.assertTrue(proxy.queue_automatic(agent))
                proxy.automation_finished(self.worker(agent), 'manage', False)
            with patch.object(proxy, 'customer_domains', return_value=rows), patch.object(proxy.time, 'time', return_value=1400):
                self.assertFalse(proxy.queue_automatic(agent))
            with patch.object(proxy, 'customer_domains', return_value=rows + [{'domain': 'second.example', 'account_id': 2}]), patch.object(proxy.time, 'time', return_value=1400):
                self.assertTrue(proxy.queue_automatic(agent))

    def test_dns_not_ready_preserves_existing_proxies_and_marks_a_retry(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent)
            worker = self.worker(agent)
            before = proxy.render(['existing.example'], {'host': 'manage.provider.example', 'port': 2087}, {'existing.example': 'old-cert'})
            def resolve(host):
                return {'8.8.8.8'} if host == 'manage.provider.example' else set()
            with patch.object(proxy, 'resolve_addresses', side_effect=resolve), patch.object(proxy, 'customer_domains', return_value=[{'domain': 'new.example', 'account_id': 1}]), patch.object(proxy, 'reserved_domain_names', return_value=set()), patch.object(proxy, 'unmanaged_service_names', return_value=set()), patch.object(proxy, 'read_config', return_value=before), patch.object(proxy, 'write_config') as write:
                result, _ = proxy.apply(worker, self.payload(), Path(directory))
            self.assertEqual([], result['enabled_domains'])
            self.assertTrue(result['skipped_domains'])
            self.assertTrue(proxy.read_automation(agent)['services']['manage']['pending'])
            worker.create_dns.assert_called_once()
            write.assert_not_called()

    def test_one_failed_certificate_does_not_block_other_hosts_or_replace_working_services(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent)
            worker = self.worker(agent)
            before = proxy.render(['existing.example'], {'host': 'mail.provider.example', 'port': 443}, {'existing.example': 'mail-cert'}, service='mail')
            def run(args, *rest):
                if args[0] == '/usr/bin/certbot' and 'manage.bad.example' in args:
                    raise ValueError('CAA does not permit issuance')
                return ''
            agent.run.side_effect = run
            rows = [{'domain': 'bad.example', 'account_id': 1}, {'domain': 'good.example', 'account_id': 2}]
            with patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), patch.object(proxy, 'customer_domains', return_value=rows), patch.object(proxy, 'reserved_domain_names', return_value=set()), patch.object(proxy, 'unmanaged_service_names', return_value=set()), patch.object(proxy, 'read_config', return_value=before), patch.object(proxy, 'reload_nginx'), patch.object(proxy, 'write_config') as write:
                result, _ = proxy.apply(worker, self.payload(), Path(directory))
            installed = write.call_args.args[1]
            self.assertIn(before, installed)
            self.assertIn('server_name manage.good.example;', installed)
            self.assertNotIn('server_name manage.bad.example;', installed)
            self.assertEqual(['good.example'], result['enabled_domains'])
            self.assertEqual('bad.example', result['skipped_domains'][0]['domain'])
            self.assertTrue(proxy.read_automation(agent)['services']['manage']['pending'])

    def test_already_configured_hosts_are_not_reissued_and_custom_conflicts_are_skipped(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent)
            before = proxy.render(['existing.example'], {'host': 'manage.provider.example', 'port': 2087}, {'existing.example': 'old-cert'})
            rows = [{'domain': name, 'account_id': 1} for name in ('existing.example', 'custom.example')]
            with patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), patch.object(proxy, 'customer_domains', return_value=rows), patch.object(proxy, 'reserved_domain_names', return_value=set()), patch.object(proxy, 'unmanaged_service_names', return_value={'manage.custom.example'}), patch.object(proxy, 'read_config', return_value=before), patch.object(proxy, 'write_config') as write:
                result, _ = proxy.apply(self.worker(agent), self.payload(), Path(directory))
            write.assert_not_called()
            self.assertEqual('custom.example', result['skipped_domains'][0]['domain'])
            self.assertFalse(any(call.args[0][0] == '/usr/bin/certbot' for call in agent.run.call_args_list))

    def test_manual_target_changes_are_used_by_future_automatic_jobs(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent)
            payload = self.payload()
            del payload['automatic']
            payload['manage_target'] = 'https://manage.newprovider.example:2087'
            payload['email'] = 'new-admin@example.com'
            before = proxy.MARKER + '\n' + proxy.acme_server()
            with patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), patch.object(proxy, 'customer_domains', return_value=[{'domain': 'new.example', 'account_id': 1}]), patch.object(proxy, 'reserved_domain_names', return_value=set()), patch.object(proxy, 'read_config', return_value=before), patch.object(proxy, 'reload_nginx'), patch.object(proxy, 'write_config'):
                proxy.apply(self.worker(agent), payload, Path(directory))
            saved = proxy.read_automation(agent)['services']['manage']
            self.assertEqual(payload['manage_target'], saved['target'])
            self.assertEqual(payload['email'], saved['email'])

    def test_failed_https_verification_rolls_back_new_hosts_and_leaves_a_retry_pending(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            self.policy(agent)
            worker = self.worker(agent)
            before = proxy.MARKER + '\n' + proxy.acme_server()
            def run(args, *rest):
                if args[0] == '/usr/bin/curl' and 'https://manage.new.example:443/' in args:
                    raise ValueError('TLS verification failed')
                return ''
            agent.run.side_effect = run
            with patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), patch.object(proxy, 'customer_domains', return_value=[{'domain': 'new.example', 'account_id': 1}]), patch.object(proxy, 'reserved_domain_names', return_value=set()), patch.object(proxy, 'unmanaged_service_names', return_value=set()), patch.object(proxy, 'read_config', return_value=before), patch.object(proxy, 'reload_nginx'), patch.object(proxy, 'write_config'), patch.object(proxy, 'recover') as recover, patch.object(proxy.time, 'monotonic', side_effect=[0, 21]):
                with self.assertRaisesRegex(ValueError, 'did not pass verification'):
                    proxy.apply(worker, self.payload(), Path(directory))
            recover.assert_called_once_with(worker, Path(directory))
            self.assertTrue(proxy.read_automation(agent)['services']['manage']['pending'])

    def test_wildcard_custom_virtual_hosts_are_preserved(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            agent.run.return_value = '# configuration file /etc/nginx/conf.d/custom.conf:\nserver { server_name *.customer.example; }\n'
            self.assertEqual({'*.customer.example'}, proxy.unmanaged_service_names(agent, 'manage'))

    def test_cpanel_automation_checks_client_readiness_and_certifies_the_customer_alias(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            policy = self.policy(agent, ('cpanel',))
            policy['services']['cpanel']['target'] = 'https://manage.provider.example:2087'
            proxy.save_automation(agent, policy)
            worker = self.worker(agent)
            payload = {'automatic': True, 'proxy_service': 'cpanel', 'expected_hostname': 'medina.example', 'cpanel_target': 'https://manage.provider.example:2087', 'email': 'admin@example.com'}
            before = proxy.MARKER + '\n' + proxy.acme_server()
            agent.run.return_value = ''
            with patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), patch.object(proxy, 'customer_domains', return_value=[{'domain': 'customer.example', 'account_id': 1}]), patch.object(proxy, 'reserved_domain_names', return_value=set()), patch.object(proxy, 'unmanaged_service_names', return_value=set()), patch.object(proxy, 'read_config', return_value=before), patch.object(proxy, 'reload_nginx'), patch.object(proxy, 'write_config') as write:
                result, _ = proxy.apply(worker, payload, Path(directory))
            text = write.call_args.args[1]
            self.assertIn('server_name cpanel.customer.example;', text)
            self.assertIn('return 302 https://manage.customer.example:2083/client/login;', text)
            self.assertEqual(['customer.example'], result['enabled_domains'])
            calls = [call.args[0] for call in agent.run.call_args_list]
            self.assertTrue(any('https://manage.customer.example:2083/client/login' in args for args in calls))
            self.assertTrue(any('cpanel.customer.example' in args and args[0] == '/usr/bin/certbot' for args in calls))
            self.assertTrue(any('https://cpanel.customer.example:2083/' in args for args in calls))
            self.assertFalse(proxy.read_automation(agent)['services']['cpanel']['pending'])

    def test_policy_change_cancels_stale_queued_automation(self):
        with tempfile.TemporaryDirectory() as directory:
            agent = self.agent(Path(directory))
            policy = self.policy(agent)
            policy['services']['manage']['enabled'] = False
            proxy.save_automation(agent, policy)
            result, _ = proxy.apply(self.worker(agent), self.payload(), Path(directory))
            self.assertIn('policy changed', result['message'])
            agent.run.assert_not_called()


if __name__ == '__main__':
    unittest.main()
