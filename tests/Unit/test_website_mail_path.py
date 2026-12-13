import importlib.util
import json
from contextlib import contextmanager
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest.mock import Mock, patch

MODULE_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'web_server.py'
loader = importlib.util.spec_from_file_location('website_webmail_under_test', MODULE_PATH)
web = importlib.util.module_from_spec(loader)
loader.loader.exec_module(web)


class WebsiteMailPathTest(unittest.TestCase):
    def worker(self):
        worker = Mock()
        worker.configuration = {'server_ip': '104.168.82.69'}
        worker.a.STATE = Path('/tmp/asdig-webmail-no-policy-fixture')
        worker.operation = {'action': 'web_host_apply'}
        worker.a.root_owned.side_effect = lambda path: Path(path).lstat()
        return worker

    def site(self, root, tls=True):
        listener = '443 ssl' if tls else '80'
        return f'server {{\n    listen {listener};\n    server_name customer.example;\n    root {root};\n}}\n'

    def dns(self, address='104.168.82.69'):
        return [(2, 1, 6, '', (address, 443))]

    def test_setting_defaults_off_and_explicit_disabled_value_is_preserved(self):
        self.assertIsNone(web.redirect_text([], {}))
        self.assertEqual({'webmail_path': 0}, web.validate_overrides({'webmail_path': 0}))
        self.assertEqual({'webmail_path': 1}, web.validate_overrides({'webmail_path': 1}))
        for value in (True, False, '1', 2, -1, None):
            with self.subTest(value=value), self.assertRaises(ValueError):
                web.validate_overrides({'webmail_path': value})

    def test_webmail_setting_round_trips_with_existing_overrides_and_redirects(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'SITES', Path(directory)):
            agent = Mock()
            rules = [{'source': '/old', 'target': '/new', 'code': 302}]
            overrides = {'client_max_body_size': 25, 'webmail_path': 1}
            text = web.redirect_text(rules, overrides)
            path = web.SITES / ('asdig-account-1-' + 'a' * 64 + '.redirects')
            path.write_text(text)
            loaded = web.inspect_redirects(agent, f'    include {path};\n')
            self.assertEqual(text, loaded[0])
            self.assertEqual(rules, loaded[1])
            self.assertEqual(overrides, loaded[2])
            self.assertIn('proxy_set_header x-webobjects-server-url https://$host;', text)
            self.assertIn('location = /mail { absolute_redirect off; return 308 /mail/$is_args$args; }', text)
            self.assertNotIn('mail.xkar.web.id', text)
            path.write_text(text.replace('proxy_set_header Host $host;', 'proxy_set_header Host attacker.example;'))
            with self.assertRaisesRegex(ValueError, 'customized'):
                web.inspect_redirects(agent, f'    include {path};\n')

    def test_legacy_sogo_rules_are_recognized_for_migration_without_accepting_customizations(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'SITES', Path(directory)):
            agent = Mock()
            path = Path(directory) / ('asdig-account-1-' + 'a' * 64 + '.redirects')
            legacy = web.REDIRECT_HEADER + web.WEBMAIL_INHERITED + web.LEGACY_WEBMAIL_SNIPPET
            path.write_text(legacy)
            saved, rows, overrides = web.inspect_redirects(agent, f'    include {path};\n')
            self.assertEqual(legacy, saved)
            self.assertEqual({'_webmail_default': 1}, overrides)
            upgraded = web.redirect_text(rows, overrides)
            self.assertIn('return 308 /mail/$is_args$args;', upgraded)
            self.assertNotIn('return 302 /SOGo/;', upgraded)
            path.write_text(legacy.replace('proxy_set_header Host $host;', 'proxy_set_header Host custom.example;'))
            with self.assertRaisesRegex(ValueError, 'customized'):
                web.inspect_redirects(agent, f'    include {path};\n')

    def test_mail_prefix_covers_login_authenticated_navigation_logout_cookies_assets_and_old_links(self):
        text = web.WEBMAIL_SNIPPET
        self.assertIn('rewrite ^/mail/$ /SOGo/so/ break;', text)
        self.assertIn('rewrite ^/mail/space/(.*)$ /SOGo/so/$1 break;', text)
        self.assertIn('rewrite ^/mail/(.*)$ /SOGo/$1 break;', text)
        self.assertIn('proxy_redirect ~^/SOGo/so/(.*)$ /mail/space/$1;', text)
        self.assertIn('proxy_redirect ~^/SOGo/(.*)$ /mail/$1;', text)
        self.assertIn('proxy_cookie_path ~^/SOGo/so/?$ /mail/;', text)
        self.assertIn('proxy_cookie_path ~^/SOGo(?:/|$)(.*) /mail/$1;', text)
        self.assertIn("sub_filter '/SOGo/so/' '/mail/space/';", text)
        self.assertIn('return 308 /mail/space/$1;', text)
        self.assertIn('ASDIG Space', text)
        self.assertIn('asdig-space-favicon', text)
        self.assertNotIn('location / {', text)

    def test_all_shortcuts_and_maximum_redirect_paths_fit_the_readback_and_rollback_bound(self):
        overrides = {web.shortcut_settings(name)[1]: 1 for name in web.SHORTCUTS}
        rules = web.redirect_rules([{'source': '/' + chr(97 + index) * 159, 'target': '/t' + chr(97 + index) * 158, 'code': 302} for index in range(8)])
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'SITES', Path(directory)):
            path = Path(directory) / ('asdig-account-1-' + 'a' * 64 + '.redirects')
            text = web.redirect_text(rules, overrides)
            path.write_text(text)
            self.assertEqual((text, rules, overrides), web.inspect_redirects(Mock(), f'    include {path};\n'))

    def test_conflicting_managed_redirects_are_rejected(self):
        for source in ('/mail', '/mail/', '/SOGo', '/SOGo/login', '/SOGo.woa/WebServerResources/test.css'):
            with self.subTest(source=source), self.assertRaisesRegex(ValueError, 'conflicts'):
                web.webmail_redirect_conflicts([{'source': source, 'target': '/other', 'code': 302}])
        web.webmail_redirect_conflicts([{'source': '/email', 'target': '/mail', 'code': 302}])

    def test_successful_probe_checks_public_routes_and_sogo_without_following_redirects(self):
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                patch.object(web, 'command', return_value=(0, '404', '')) as command:
            web.check_webmail_path(self.worker(), self.site(directory))
        self.assertEqual(6, command.call_count)
        urls = [call.args[0][-1] for call in command.call_args_list[:-1]]
        self.assertEqual(['https://customer.example' + path for path in web.WEBMAIL_PATHS], urls)
        for call in command.call_args_list:
            self.assertNotIn('-k', call.args[0])
            self.assertNotIn('-L', call.args[0])
        self.assertIn('http://127.0.0.1:20000/SOGo/', command.call_args.args[0])

    def test_existing_files_directories_and_symlinks_block_enable_before_network_calls(self):
        for name in ('mail', 'mail.php', 'mail.html', 'SOGo', 'SOGo.woa'):
            with self.subTest(name=name), tempfile.TemporaryDirectory() as directory, patch.object(web, 'command') as command:
                (Path(directory) / name).mkdir()
                with self.assertRaisesRegex(ValueError, 'Existing website file or directory'):
                    web.check_webmail_path(self.worker(), self.site(directory))
                command.assert_not_called()
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'command') as command:
            (Path(directory) / 'mail').symlink_to('/missing-target')
            with self.assertRaisesRegex(ValueError, 'conflicts'):
                web.check_webmail_path(self.worker(), self.site(directory))
            command.assert_not_called()

    def test_existing_application_routes_and_ambiguous_responses_block_enable(self):
        for path in web.WEBMAIL_PATHS:
            for status in ('200', '301', '302', '401', '403', '500'):
                with self.subTest(path=path, status=status), tempfile.TemporaryDirectory() as directory, \
                        patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                        patch.object(web, 'command', side_effect=lambda args: (0, status if args[-1].endswith(path) else '404', '')):
                    with self.assertRaisesRegex(ValueError, 'Existing website route'):
                        web.check_webmail_path(self.worker(), self.site(directory))

    def test_http_only_sites_foreign_dns_and_failed_https_probes_are_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaisesRegex(ValueError, 'valid HTTPS'):
                web.check_webmail_path(self.worker(), self.site(directory, tls=False))
            with patch.object(web.socket, 'getaddrinfo', return_value=self.dns('192.0.2.1')):
                with self.assertRaisesRegex(ValueError, 'resolve only to this server'):
                    web.check_webmail_path(self.worker(), self.site(directory))
            with patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                    patch.object(web, 'command', return_value=(60, '000', 'certificate failed')):
                with self.assertRaisesRegex(ValueError, 'could not be checked'):
                    web.check_webmail_path(self.worker(), self.site(directory))

    def test_stopped_webmail_backend_blocks_enable(self):
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                patch.object(web, 'command', side_effect=lambda args: (7, '', '') if 'http://127.0.0.1:20000/SOGo/' in args else (0, '404', '')):
            with self.assertRaisesRegex(ValueError, 'webmail service is unavailable'):
                web.check_webmail_path(self.worker(), self.site(directory))

    @contextmanager
    def managed_site(self, *, enabled=False, reject_new=False):
        with tempfile.TemporaryDirectory() as directory, patch.object(web, 'SITES', Path(directory)):
            root = Path(directory)
            rules = root / ('asdig-account-1-' + 'a' * 64 + '.redirects')
            site = root / 'asdig-account-customer.conf'
            mail_subdomain = root / 'asdig-global-service-proxy.conf'
            mail_subdomain.write_text('existing mail.customer.example proxy\n')
            worker = self.worker()

            def render(include, logs=None):
                text = self.site(root)
                return text.replace('    root ', f'    include {rules};\n    root ') if include else text

            previous_rules = web.redirect_text([], {'webmail_path': 1} if enabled else {})
            if previous_rules:
                rules.write_text(previous_rules)
            previous_site = render(bool(previous_rules))
            site.write_text(previous_site)

            def command(args):
                if args[:2] == ['/usr/sbin/nginx', '-T']:
                    if reject_new and rules.exists() and web.WEBMAIL_SNIPPET in rules.read_text():
                        return 1, '', 'configuration rejected'
                    return 0, f'# configuration file {site}:\n# configuration file {rules}:\n', ''
                return 0, '', ''

            payload = {'site': site.name, 'revision': web.redirect_revision(previous_site, previous_rules), 'overrides': {'webmail_path': 0 if enabled else 1}}
            with patch.object(web, 'redirect_target', return_value=(rules, render)), \
                    patch.object(web, 'command', side_effect=command), \
                    patch.object(web, 'check_webmail_path') as probe:
                yield worker, payload, root, site, rules, previous_site, mail_subdomain, probe

    def test_enable_and_disable_persist_per_site_and_leave_mail_subdomain_untouched(self):
        for enabled in (False, True):
            with self.subTest(enabled=enabled), self.managed_site(enabled=enabled) as data:
                worker, payload, root, site, rules, _, subdomain, probe = data
                web.apply_redirects(worker, payload, root)
                self.assertTrue(rules.exists())
                if not enabled:
                    self.assertIn(web.WEBMAIL_SNIPPET, rules.read_text())
                    probe.assert_called_once()
                else:
                    self.assertIn(web.WEBMAIL_DISABLED, rules.read_text())
                    self.assertNotIn(web.WEBMAIL_SNIPPET, rules.read_text())
                    probe.assert_not_called()
                self.assertEqual('existing mail.customer.example proxy\n', subdomain.read_text())

    def test_failed_nginx_validation_restores_the_original_website(self):
        with self.managed_site(reject_new=True) as data:
            worker, payload, root, site, rules, previous_site, subdomain, _ = data
            with self.assertRaisesRegex(ValueError, 'NGINX rejected'):
                web.apply_redirects(worker, payload, root)
            self.assertEqual(previous_site, site.read_text())
            self.assertFalse(rules.exists())
            self.assertEqual('existing mail.customer.example proxy\n', subdomain.read_text())

    def test_inheriting_the_global_default_is_persisted_without_an_explicit_override(self):
        with self.managed_site() as data, patch.object(web, 'read_webmail_policy', return_value={'enabled': True}):
            worker, payload, root, site, rules, _, _, probe = data
            payload['overrides'] = {}
            web.apply_redirects(worker, payload, root)
            _, _, overrides = web.inspect_redirects(worker.a, site.read_text())
            self.assertEqual({'_webmail_default': 1}, overrides)
            self.assertIn(web.WEBMAIL_INHERITED, rules.read_text())
            probe.assert_called_once()

    def test_inherited_webmail_is_removed_when_the_global_default_is_disabled(self):
        with self.managed_site(enabled=True) as data, patch.object(web, 'read_webmail_policy', return_value={'enabled': False}):
            worker, payload, root, site, rules, _, _, probe = data
            rules.write_text(web.redirect_text([], {'_webmail_default': 1}))
            payload['revision'] = web.redirect_revision(site.read_text(), rules.read_text())
            payload['overrides'] = {}
            web.apply_redirects(worker, payload, root)
            self.assertFalse(rules.exists())
            probe.assert_not_called()

    def test_editing_other_settings_does_not_probe_the_existing_webmail_route_again(self):
        with self.managed_site(enabled=True) as data:
            worker, payload, root, _, rules, _, _, probe = data
            payload['overrides'] = {'webmail_path': 1, 'client_max_body_size': 50}
            web.apply_redirects(worker, payload, root)
            self.assertIn(web.WEBMAIL_SNIPPET, rules.read_text())
            probe.assert_not_called()

    def test_webmail_lite_can_be_enabled_and_disabled_without_changing_mail(self):
        with self.managed_site(enabled=True) as data, \
                patch.object(web, 'check_lite_path') as check, patch.object(web, 'verify_lite_path') as verify:
            worker, payload, root, site, rules, _, subdomain, _ = data
            payload['overrides'] = {'webmail_path': 1, 'webmail_lite_path': 1}
            web.apply_redirects(worker, payload, root)
            self.assertIn(web.LITE_SNIPPET, rules.read_text())
            self.assertIn(web.WEBMAIL_SNIPPET, rules.read_text())
            self.assertEqual({'webmail_path': 1, 'webmail_lite_path': 1}, web.inspect_redirects(worker.a, site.read_text())[2])
            payload['revision'] = web.redirect_revision(site.read_text(), rules.read_text())
            payload['overrides']['webmail_lite_path'] = 0
            web.apply_redirects(worker, payload, root)
            self.assertNotIn(web.LITE_SNIPPET, rules.read_text())
            self.assertIn(web.WEBMAIL_SNIPPET, rules.read_text())
            self.assertIn(web.LITE_DISABLED, rules.read_text())
            self.assertEqual('existing mail.customer.example proxy\n', subdomain.read_text())
            check.assert_called_once()
            verify.assert_called_once()

    def test_failed_webmail_lite_live_probe_rolls_back_the_website(self):
        with self.managed_site() as data, patch.object(web, 'check_lite_path'), \
                patch.object(web, 'verify_lite_path', side_effect=ValueError('Webmail probe failed')):
            worker, payload, root, site, rules, previous, _, _ = data
            payload['overrides'] = {'webmail_lite_path': 1}
            with self.assertRaisesRegex(ValueError, 'Webmail probe failed'):
                web.apply_redirects(worker, payload, root)
            self.assertEqual(previous, site.read_text())
            self.assertFalse(rules.exists())

    def test_webmail_lite_conflicts_and_backend_failures_block_enable(self):
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                patch.object(web, 'command', return_value=(0, '404', '')):
            web.check_lite_path(self.worker(), self.site(directory))
            (Path(directory) / 'webmail').mkdir()
            with self.assertRaisesRegex(ValueError, 'conflicts'):
                web.check_lite_path(self.worker(), self.site(directory))
        for response in ((0, '200', ''), (60, '', 'TLS failed')):
            with tempfile.TemporaryDirectory() as directory, \
                    patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                    patch.object(web, 'command', return_value=response):
                with self.assertRaisesRegex(ValueError, 'conflicts'):
                    web.check_lite_path(self.worker(), self.site(directory))

    def test_webmail_lite_requires_valid_https_local_dns_and_running_php_service(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaisesRegex(ValueError, 'valid HTTPS'):
                web.check_lite_path(self.worker(), self.site(directory, tls=False))
            with patch.object(web.socket, 'getaddrinfo', return_value=self.dns('192.0.2.1')):
                with self.assertRaisesRegex(ValueError, 'resolve only'):
                    web.check_lite_path(self.worker(), self.site(directory))
            with patch.object(web.socket, 'getaddrinfo', return_value=self.dns()), \
                    patch.object(web, 'command', side_effect=[(0, '404', ''), (0, '404', ''), (3, '', '')]):
                with self.assertRaisesRegex(ValueError, 'PHP service is unavailable'):
                    web.check_lite_path(self.worker(), self.site(directory))

    def test_webmail_lite_verification_requires_success_on_the_same_hostname_and_path(self):
        for output in ('200\nhttps://customer.example/webmail/', '200\nhttps://customer.example/webmail/?login'):
            with patch.object(web, 'command', return_value=(0, output, '')):
                web.verify_lite_path(self.site('/tmp'))
        for output in ('502\nhttps://customer.example/webmail/', '200\nhttps://webmail.xkar.web.id/', '200\nhttps://customer.example/'):
            with patch.object(web, 'command', return_value=(0, output, '')):
                with self.assertRaisesRegex(ValueError, 'rolled back'):
                    web.verify_lite_path(self.site('/tmp'))

    def test_reserved_redirect_cannot_be_added_while_webmail_is_enabled(self):
        with self.managed_site(enabled=True) as data:
            worker, payload, root, site, rules, previous_site, _, _ = data
            worker.operation = {'action': 'web_redirect_apply'}
            del payload['overrides']
            payload['rules'] = [{'source': '/mail', 'target': '/other', 'code': 302}]
            with self.assertRaisesRegex(ValueError, 'conflicts'):
                web.apply_redirects(worker, payload, root)
            self.assertEqual(previous_site, site.read_text())
            self.assertIn(web.WEBMAIL_SNIPPET, rules.read_text())

    @unittest.skipUnless(shutil.which('nginx') and shutil.which('openssl'), 'NGINX and OpenSSL are required')
    def test_generated_nginx_locations_have_valid_syntax(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=customer.example',
                            '-keyout', str(root / 'key.pem'), '-out', str(root / 'cert.pem')], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            config = f'pid {root}/nginx.pid;\nerror_log stderr;\nevents {{}}\nhttp {{ access_log off;\n'
            for kind in ('client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'):
                config += f'{kind}_temp_path {root}/{kind};\n'
            config += f'server {{ listen 443 ssl; ssl_certificate {root}/cert.pem; ssl_certificate_key {root}/key.pem;\n'
            config += web.redirect_text([], {'webmail_path': 1, 'webmail_lite_path': 1}) + '\nlocation / { return 404; }\n}\n}\n'
            path = root / 'nginx.conf'
            path.write_text(config)
            result = subprocess.run(['nginx', '-t', '-p', str(root), '-c', str(path), '-e', 'stderr'], capture_output=True, text=True)
            if 'syntax is ok' in result.stderr and 'socket()' in result.stderr and 'Operation not permitted' in result.stderr:
                self.skipTest('Syntax accepted; listener sockets are restricted in this session')
            self.assertEqual(0, result.returncode, result.stderr)


if __name__ == '__main__':
    unittest.main()
