import importlib.util
import re
from pathlib import Path
import tempfile
import shutil
import subprocess
import unittest
from unittest.mock import Mock, patch

MODULE_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'global_service_proxy.py'
loader = importlib.util.spec_from_file_location('global_service_proxy_under_test', MODULE_PATH)
proxy = importlib.util.module_from_spec(loader)
loader.loader.exec_module(proxy)


class GlobalServiceProxyTest(unittest.TestCase):
    def setUp(self):
        self.manage = {'host': 'manage.xkar.web.id', 'port': 2087}

    def test_certificate_dns_guard_requires_exact_server_address(self):
        worker = Mock(configuration={'server_ip': '8.8.8.8'})
        header = ';; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 1\n'

        def reply(addresses):
            a_records = ''.join('manage.customer.example. 300 IN A ' + address + '\n' for address in addresses if ':' not in address)
            aaaa_records = ''.join('manage.customer.example. 300 IN AAAA ' + address + '\n' for address in addresses if ':' in address)
            return [header + a_records, header + aaaa_records]

        worker.a.run.side_effect = reply({'8.8.8.8'})
        proxy.require_public_dns(worker, 'manage.customer.example')
        for addresses in (set(), {'8.8.4.4'}, {'8.8.8.8', '2001:db8::1'}):
            with self.subTest(addresses=addresses):
                worker.a.run.side_effect = reply(addresses)
                with self.assertRaisesRegex(ValueError, 'before SSL issuance'):
                    proxy.require_public_dns(worker, 'manage.customer.example')

    def test_mail_root_routes_rewrite_navigation_cookies_and_javascript(self):
        text = proxy.proxy_server('mail.customer.example', {'host': 'mail.xkar.web.id', 'port': 443}, 'mail-cert', mail=True)
        self.assertIn('proxy_pass http://127.0.0.1:20000/SOGo/;', text)
        self.assertIn('location ^~ /SOGo/ {', text)
        self.assertIn('proxy_pass http://127.0.0.1:20000;', text)
        self.assertIn('proxy_redirect ~^/SOGo/(.*)$ /$1;', text)
        self.assertIn('proxy_cookie_path ~^/SOGo(?:/|$)(.*) /$1;', text)
        self.assertIn("sub_filter '/SOGo/' '/';", text)
        self.assertIn('sub_filter_types application/javascript text/javascript;', text)
        self.assertIn('alias /usr/lib64/GNUstep/SOGo/WebServerResources/;', text)
        self.assertNotIn('return 302 /SOGo/', text)
        self.assertNotIn('sub_filter_types *', text)
        self.assertIn('proxy_set_header Host $host;', text)

    def test_mail_login_root_is_direct_and_legacy_login_urls_preserve_query_strings(self):
        text = proxy.mail_root_locations({'host': 'mail.xkar.web.id'})
        self.assertIn('location = / {\n        proxy_pass http://127.0.0.1:20000/SOGo/so/;', text)
        for path in ('/so', '/so/', '/SOGo/so', '/SOGo/so/', '/space', '/space/'):
            self.assertIn('location = ' + path + ' { return 308 /$is_args$args; }', text)
        self.assertIn('proxy_cookie_path ~^/(?:(?:SOGo/)?so|space)/?$ /;', text)
        self.assertLess(text.index('proxy_redirect ~^/(?:(?:SOGo/)?so|space)/'), text.index('proxy_redirect ~^/SOGo/(.*)'))

    def test_title_branding_is_injected_for_canonical_and_customer_mail_only(self):
        branding = proxy.mail_title_branding()
        for host in ('mail.xkar.web.id', 'mail.customer.example'):
            text = proxy.proxy_server(host, {'host': 'mail.xkar.web.id'}, 'mail-cert', mail=True)
            self.assertIn(branding + proxy.mail_favicon_branding() + '</head>', text)
        self.assertNotIn(branding, proxy.panel_port_server('manage.customer.example', self.manage, 'manage-cert', 2087))

    def test_space_mapping_preserves_legacy_requests_and_translates_cookie_paths(self):
        import re
        text = proxy.mail_root_locations({'host': 'mail.xkar.web.id'})
        self.assertIn('location ^~ /space/ {\n        proxy_pass http://127.0.0.1:20000/SOGo/so/;', text)
        for prefix in ('so', 'SOGo/so'):
            self.assertIn('if ($request_uri ~ ^/' + prefix + '/(.*)$) { return 308 /space/$1; }', text)
        rules = re.findall(r'proxy_cookie_path ~([^;\s]+) ([^;]+);', text)
        for path, expected in [('/SOGo/so/', '/'), ('/SOGo/so/alice', '/space/alice'), ('/SOGo/so/alice/', '/space/alice/'), ('/SOGo', '/')]:
            for pattern, replacement in rules:
                match = re.search(pattern, path)
                if match:
                    value = replacement.replace('$1', match[1] or '') if match.lastindex else replacement
                    self.assertEqual(expected, value)
                    break
            else:
                self.fail('Cookie path was not translated: ' + path)
        for section in text.split('sub_filter_once off;')[1:]:
            self.assertLess(section.index("sub_filter '/SOGo/so/'"), section.index("sub_filter '/SOGo/'"))

    def test_logout_redirect_rules_canonicalize_only_login_endpoints(self):
        import re
        text = proxy.mail_root_locations({'host': 'mail.xkar.web.id'})
        rules = re.findall(r'proxy_redirect ~([^;\s]+) ([^;]+);', text)

        def redirect(url):
            for pattern, replacement in rules:
                match = re.search(pattern, url)
                if match:
                    return replacement.replace('$1', match[1] or '')
            return url

        for path in ('/SOGo/so', '/SOGo/so/', '/so', '/so/'):
            for origin in ('', 'https://mail.customer.example', 'http://127.0.0.1:20000'):
                self.assertEqual('/', redirect(origin + path))
                self.assertEqual('/?loggedOut=1', redirect(origin + path + '?loggedOut=1'))
        self.assertEqual('/space/alice/Mail/view', redirect('/SOGo/so/alice/Mail/view'))
        self.assertEqual('/connect', redirect('/SOGo/connect'))

    def test_login_logout_and_legacy_links_through_nginx(self):
        import http.client
        import http.server
        import socket
        import threading
        import time
        from urllib.parse import urlsplit

        if not shutil.which('nginx'):
            self.skipTest('NGINX is not installed')
        received = []

        class Backend(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                received.append(('GET', self.path))
                path = urlsplit(self.path).path
                if path.endswith('/logoff'):
                    self.send_response(302)
                    self.send_header('Location', '/SOGo/so/?loggedOut=1')
                    self.send_header('Set-Cookie', 'session=; Path=/SOGo/so/; Max-Age=0')
                elif path == '/SOGo/':
                    self.send_response(302)
                    self.send_header('Location', '/SOGo/so/')
                else:
                    self.send_response(200)
                    self.send_header('Content-Type', 'text/html')
                    self.send_header('Set-Cookie', 'csrf=test; Path=/SOGo/so/; Secure')
                self.end_headers()
                self.wfile.write(b'<html><head></head><body><a href="/SOGo/so/alice/Mail/view">Mail</a><script>var base="/SOGo/so/";</script></body></html>')

            def do_POST(self):
                received.append(('POST', self.path))
                self.rfile.read(int(self.headers.get('Content-Length', '0')))
                self.send_response(302)
                self.send_header('Location', 'https://mail.customer.example/SOGo/so/alice/Mail/view')
                self.end_headers()

            def log_message(self, *args):
                pass

        try:
            backend = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Backend)
            listener = socket.socket()
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
            listener.close()
        except OSError as error:
            self.skipTest('This session cannot open listener sockets: ' + str(error))
        thread = threading.Thread(target=backend.serve_forever, daemon=True)
        thread.start()
        self.addCleanup(backend.server_close)
        self.addCleanup(backend.shutdown)
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            locations = proxy.mail_root_locations({'host': 'mail.xkar.web.id'}).replace('127.0.0.1:20000', '127.0.0.1:' + str(backend.server_port))
            configuration = root / 'nginx.conf'
            configuration.write_text('pid ' + str(root / 'nginx.pid') + ';\nerror_log stderr;\nevents {}\nhttp {\naccess_log off;\nproxy_temp_path ' + str(root / 'proxy') + ';\nclient_body_temp_path ' + str(root / 'body') + ';\nserver {\nlisten 127.0.0.1:' + str(port) + ';\nserver_name mail.customer.example;\n' + locations + '}\n}\n')
            process = subprocess.Popen(['nginx', '-p', directory, '-c', str(configuration), '-g', 'daemon off;'], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            try:
                def request(method, path):
                    connection = http.client.HTTPConnection('127.0.0.1', port, timeout=3)
                    try:
                        connection.request(method, path, body='user=fixture' if method == 'POST' else None, headers={'Host': 'mail.customer.example'})
                        response = connection.getresponse()
                        return response.status, dict(response.getheaders()), response.read()
                    finally:
                        connection.close()

                for attempt in range(40):
                    if process.poll() is not None:
                        self.fail(process.communicate()[1].decode())
                    try:
                        status, headers, body = request('GET', '/')
                        break
                    except ConnectionRefusedError:
                        time.sleep(0.05)
                else:
                    self.fail('NGINX did not start')
                self.assertEqual(200, status)
                self.assertNotIn('Location', headers)
                self.assertIn(b'/space/alice/Mail/view', body)
                self.assertIn(b'var base="/space/"', body)
                self.assertIn('Path=/;', headers['Set-Cookie'])
                self.assertIn(('GET', '/SOGo/so/'), received)
                for path in ('/so/', '/SOGo/so/', '/space/'):
                    status, headers, _ = request('GET', path + '?language=en')
                    self.assertEqual(308, status)
                    self.assertEqual('/?language=en', urlsplit(headers['Location']).path + '?' + urlsplit(headers['Location']).query)
                for path in ('/connect', '/SOGo/connect'):
                    status, headers, _ = request('POST', path)
                    self.assertEqual(302, status)
                    self.assertEqual('/space/alice/Mail/view', urlsplit(headers['Location']).path)
                    self.assertEqual(('POST', '/SOGo/connect'), received[-1])
                status, headers, _ = request('GET', '/space/alice/Mail/view?folder=INBOX')
                self.assertEqual(200, status)
                self.assertEqual(('GET', '/SOGo/so/alice/Mail/view?folder=INBOX'), received[-1])
                for prefix in ('/so/', '/SOGo/so/'):
                    status, headers, _ = request('POST', prefix + 'alice/Mail/view?folder=a%2Fb')
                    self.assertEqual(308, status)
                    self.assertEqual('/space/alice/Mail/view?folder=a%2Fb', urlsplit(headers['Location']).path + '?' + urlsplit(headers['Location']).query)
                status, headers, _ = request('GET', '/space/alice/logoff')
                self.assertEqual(302, status)
                self.assertEqual('/?loggedOut=1', headers['Location'])
                self.assertIn('Path=/;', headers['Set-Cookie'])
                status, headers, _ = request('GET', '/SOGo/')
                self.assertEqual(302, status)
                self.assertEqual('/', headers['Location'])
            finally:
                process.terminate()
                process.communicate(timeout=5)

    def test_upgrade_existing_mail_preserves_manage_certificates_and_is_repeatable(self):
        before_mail = """server {
    listen 443 ssl;
    server_name mail.customer.example;
    ssl_certificate /etc/letsencrypt/live/existing-mail-cert/fullchain.pem;
    location = / { return 302 /SOGo/; }
    location / { proxy_pass http://127.0.0.1:20000; }
}
"""
        manage = proxy.panel_port_server('manage.customer.example', self.manage, 'existing-manage-cert', 2087)
        before = proxy.MARKER + '\n' + proxy.acme_server() + manage + before_mail
        updated, count = proxy.upgrade_mail_servers(before, 'mail.xkar.web.id')
        self.assertEqual(1, count)
        self.assertNotIn('return 302 /SOGo/', updated)
        self.assertIn(manage, updated)
        self.assertIn('/existing-mail-cert/fullchain.pem;', updated)
        self.assertIn('server_name mail.customer.example;', updated)
        self.assertEqual((updated, 1), proxy.upgrade_mail_servers(updated, 'mail.xkar.web.id'))

    def test_canonical_mail_uses_same_root_routes_as_customer_mail(self):
        import types
        module_path = MODULE_PATH.with_name('configure_sogo.py')
        specification = importlib.util.spec_from_file_location('configure_sogo_root_test', module_path)
        configure = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(configure)
        with patch.object(configure, 'AGENT', MODULE_PATH.with_name('agent.py')), \
                patch.object(Path, 'lstat', return_value=types.SimpleNamespace(st_uid=0, st_mode=0o100644)):
            text = configure.nginx_config('mail.xkar.web.id', 'canonical-cert')
        self.assertIn(proxy.mail_root_locations({'host': 'mail.xkar.web.id'}), text)
        self.assertIn('/canonical-cert/fullchain.pem;', text)
        self.assertNotIn('listen 80;', text)

    def test_panel_ports_route_to_matching_backends_without_changing_paths(self):
        for port in (2083, 2087):
            with self.subTest(port=port):
                text = proxy.panel_port_server('manage.kerja.site', self.manage, 'customer-cert', port)
                self.assertIn(f'listen {port} ssl;', text)
                self.assertIn('error_page 497 =302 https://$host:$server_port$request_uri;', text)
                self.assertIn(f'proxy_pass https://127.0.0.1:{port};', text)
                self.assertIn('proxy_set_header Host manage.xkar.web.id;', text)
                self.assertIn('proxy_set_header X-Forwarded-Host $host:$server_port;', text)
                self.assertIn(f'proxy_set_header X-Forwarded-Port {port};', text)
                self.assertIn('proxy_ssl_verify on;', text)
                self.assertIn('proxy_ssl_name manage.xkar.web.id;', text)
                self.assertIn('proxy_set_header X-Forwarded-For $remote_addr;', text)
                for destination in (2083, 2087):
                    self.assertIn(f'proxy_redirect https://manage.xkar.web.id:{destination}/ https://$host:{destination}/;', text)
                self.assertIn('proxy_cookie_domain manage.xkar.web.id $host;', text)

    def test_customer_manage_entry_uses_client_chooser_and_preserves_other_services(self):
        customer = proxy.proxy_server('manage.kerja.site', self.manage, 'customer-cert')
        mail = proxy.proxy_server('mail.kerja.site', {'host': 'mail.xkar.web.id'}, 'mail-cert', mail=True)
        ports = proxy.panel_port_server('manage.kerja.site', self.manage, 'customer-cert', 2087)
        legacy = re.sub(r'    location = /(?:login)? \{\n.*?    \}\n', '', customer, flags=re.S)
        actual, count = proxy.upgrade_manage_login_servers(legacy + mail + ports, self.manage['host'])
        self.assertEqual(1, count)
        self.assertIn('location = / {\n        proxy_pass https://127.0.0.1:2083/login;', actual)
        self.assertIn('location = /login {\n        proxy_pass https://127.0.0.1:2083/login;', actual)
        self.assertNotIn('return 302 https://$host:2083/login;', actual)
        self.assertIn(mail, actual)
        self.assertIn(ports, actual)
        self.assertEqual(actual, proxy.upgrade_manage_login_servers(actual, self.manage['host'])[0])

    def test_whm_aliases_use_their_own_certificate_and_customer_admin_destination(self):
        manage = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'manage-cert'})
        mail = proxy.render(['kerja.site'], {'host': 'mail.xkar.web.id'}, {'kerja.site': 'mail-cert'}, manage, 'mail')
        result = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'whm-cert'}, mail, 'whm')
        self.assertIn('server_name whm.kerja.site;', result)
        self.assertIn('/whm-cert/fullchain.pem;', result)
        self.assertIn('return 302 https://manage.kerja.site:2087/admin/login;', result)
        self.assertIn(proxy.panel_port_server('manage.kerja.site', self.manage, 'manage-cert', 2083), result)
        self.assertIn('server_name mail.kerja.site;', result)
        self.assertEqual(result, proxy.render(['kerja.site'], self.manage, {'kerja.site': 'whm-cert'}, result, 'whm'))
        self.assertIn('server_name whm.kerja.site;', proxy.render(['kerja.site'], self.manage, {'kerja.site': 'manage-cert'}, result))

    def test_custom_whm_virtual_hosts_are_reserved_but_our_own_proxies_can_be_refreshed(self):
        agent = Mock()
        agent.run.return_value = '# configuration file /etc/nginx/conf.d/custom.conf:\nserver { server_name whm.customer.example; }\n# configuration file ' + str(proxy.CONFIG) + ':\nserver { server_name whm.managed.example; }\n'
        self.assertEqual({'whm.customer.example'}, proxy.unmanaged_whm_names(agent))

    def test_whm_does_not_request_a_certificate_or_dns_for_a_hosted_hostname_conflict(self):
        worker = self.worker()
        payload = {'proxy_service': 'whm', 'expected_hostname': 'medina.xkar.web.id', 'whm_target': 'https://manage.xkar.web.id:2087', 'email': 'admin@example.com'}
        with tempfile.TemporaryDirectory() as directory, patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), patch.object(proxy, 'customer_domains', return_value=[{'domain': 'kerja.site', 'account_id': 1}]), patch.object(proxy, 'reserved_domain_names', return_value={'whm.kerja.site'}), patch.object(proxy, 'unmanaged_whm_names', return_value=set()):
            with self.assertRaisesRegex(ValueError, 'already assigned'):
                proxy.apply(worker, payload, Path(directory))
        worker.create_dns.assert_not_called()
        self.assertFalse(any(call.args[0][0] == '/usr/bin/certbot' for call in worker.a.run.call_args_list))

    def test_cpanel_aliases_have_their_own_ssl_and_redirect_to_the_customers_client_login(self):
        existing = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'manage-cert'})
        existing = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'whm-cert'}, existing, 'whm')
        text = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'cpanel-cert'}, existing, 'cpanel')
        self.assertIn('server_name cpanel.kerja.site;', text)
        self.assertIn('/cpanel-cert/fullchain.pem;', text)
        self.assertIn('return 302 https://manage.kerja.site:2083/client/login;', text)
        self.assertIn(proxy.whm_server('kerja.site', 'whm-cert'), text)
        self.assertIn(proxy.panel_port_server('manage.kerja.site', self.manage, 'manage-cert', 2087), text)
        self.assertNotIn('listen 2087 ssl;', proxy.cpanel_server('kerja.site', 'cpanel-cert'))
        self.assertEqual(text, proxy.render(['kerja.site'], self.manage, {'kerja.site': 'cpanel-cert'}, text, 'cpanel'))

    def test_new_cpanel_challenge_fallback_replaces_the_old_block_without_duplicates(self):
        old = proxy.acme_server().replace(' whm.* cpanel.*;', ' whm.*;')
        site = proxy.whm_server('kerja.site', 'whm-cert')
        updated = proxy.ensure_acme(proxy.MARKER + '\n' + old + site)
        self.assertEqual(1, updated.count('server_name manage.*'))
        self.assertIn('whm.* cpanel.*;', updated)
        self.assertIn(site, updated)
        self.assertEqual(updated, proxy.ensure_acme(updated))

    def test_unsupported_panel_ports_are_rejected(self):
        with self.assertRaises(ValueError):
            proxy.panel_port_server('manage.kerja.site', self.manage, 'customer-cert', 443)

    def test_render_enables_both_ports_for_each_customer_and_preserves_apex_website(self):
        text = proxy.render(['kerja.site', 'customer.example'], self.manage, {
            'kerja.site': 'first-cert', 'customer.example': 'second-cert',
        })
        self.assertEqual(2, text.count('listen 2083 ssl;'))
        self.assertEqual(2, text.count('listen 2087 ssl;'))
        self.assertIn('server_name manage.kerja.site;', text)
        self.assertIn('server_name manage.customer.example;', text)
        self.assertNotIn('server_name kerja.site;', text)
        self.assertNotIn('server_name mail.kerja.site;', text)
        self.assertNotIn('proxy_pass http://127.0.0.1:20000;', text)
        for server in text.split('server {')[1:]:
            if 'server_name kerja.site;' in server:
                self.assertNotIn('listen 443', server)
                self.assertNotIn('listen 80;', server)

    def test_canonical_backend_never_proxies_to_itself(self):
        text = proxy.render(['xkar.web.id', 'kerja.site'], self.manage, {
            'xkar.web.id': 'certificate', 'kerja.site': 'certificate',
        })
        self.assertNotIn('server_name manage.xkar.web.id;', text)
        self.assertIn('server_name manage.kerja.site;', text)

    def test_https_manage_alias_uses_canonical_host_to_avoid_proxy_recursion(self):
        text = proxy.proxy_server('manage.kerja.site', self.manage, 'certificate')
        self.assertIn('proxy_set_header Host manage.xkar.web.id;', text)
        self.assertIn('proxy_set_header X-Forwarded-Host $host;', text)
        self.assertIn('proxy_set_header X-Forwarded-Port 443;', text)

    @unittest.skipUnless(shutil.which('nginx') and shutil.which('openssl'), 'NGINX and OpenSSL are required')
    def test_generated_configuration_passes_real_nginx_validation(self):
        with tempfile.TemporaryDirectory(prefix='asdig-proxy-nginx-') as name:
            root = Path(name)
            subprocess.run([
                'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                '-subj', '/CN=manage.kerja.site', '-keyout', str(root / 'privkey.pem'),
                '-out', str(root / 'fullchain.pem'),
            ], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            text = proxy.render(['kerja.site', 'xkar.web.id'], self.manage, {
                'kerja.site': 'test-cert', 'xkar.web.id': 'test-cert',
            }).replace('/etc/letsencrypt/live/test-cert/', str(root) + '/')
            text = proxy.render(['kerja.site'], {'host': 'mail.xkar.web.id', 'port': 443}, {'kerja.site': 'test-cert'}, text, 'mail').replace('/etc/letsencrypt/live/test-cert/', str(root) + '/')
            text = proxy.render(['kerja.site'], {'host': 'webmail.xkar.web.id', 'port': 443}, {'kerja.site': 'test-cert'}, text, 'webmail').replace('/etc/letsencrypt/live/test-cert/', str(root) + '/')
            config = root / 'nginx.conf'
            settings = f'pid {root}/nginx.pid;\nerror_log stderr;\nevents {{}}\nhttp {{\naccess_log off;\n'
            for kind in ('client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'):
                settings += f'{kind}_temp_path {root}/{kind};\n'
            config.write_text(settings + text + '\n}\n')
            result = subprocess.run([
                'nginx', '-t', '-p', str(root), '-c', str(config), '-e', 'stderr',
            ], capture_output=True, text=True)
            if 'syntax is ok' in result.stderr and 'socket()' in result.stderr and 'Operation not permitted' in result.stderr:
                self.skipTest('NGINX accepted the syntax; this session forbids opening listener sockets')
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertNotIn('conflicting server name', result.stderr)

    def worker(self):
        temporary = tempfile.TemporaryDirectory(prefix='asdig-service-test-')
        self.addCleanup(temporary.cleanup)
        dns_guard = patch.object(proxy, 'require_public_dns')
        dns_guard.start()
        self.addCleanup(dns_guard.stop)
        worker = Mock()
        worker.a.STATE = Path(temporary.name)
        worker.identity.return_value = {'hostname': 'medina.xkar.web.id'}
        worker.configuration = {'server_ip': '8.8.8.8'}
        return worker

    def payload(self):
        return {
            'expected_hostname': 'medina.xkar.web.id',
            'manage_target': 'https://manage.xkar.web.id:2087',
            'email': 'admin@example.com',
        }

    def test_more_than_thirty_domains_receive_separate_certificates_and_both_ports(self):
        worker = self.worker()
        rows = [{'domain': f'customer{index}.example', 'account_id': index + 1} for index in range(31)]
        before = proxy.MARKER + '\n' + proxy.acme_server()
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), \
                patch.object(proxy, 'customer_domains', return_value=rows), \
                patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                patch.object(proxy, 'read_config', return_value=before), \
                patch.object(proxy, 'write_config') as write, \
                patch.object(proxy, 'reload_nginx') as reload:
            result, _ = proxy.apply(worker, self.payload(), Path(directory))
        self.assertEqual(31, len(result['enabled_domains']))
        requests = [call.args[0] for call in worker.a.run.call_args_list if call.args[0][0] == '/usr/bin/certbot']
        self.assertEqual([30, 1], [request.count('-d') for request in requests])
        text = write.call_args.args[1]
        self.assertEqual(31, text.count('listen 2087 ssl;'))
        self.assertEqual(31, text.count('listen 2083 ssl;'))
        reload.assert_called_once_with(worker.a)

    def test_manage_works_with_external_apex_mail_dns_and_stopped_sogo(self):
        worker = self.worker()
        commands = []

        def run(command, *args):
            commands.append(command)
            if 'sogod' in command or any('20000' in part for part in command):
                raise RuntimeError('SOGo is stopped')
            return ''

        worker.a.run.side_effect = run
        dns = {'manage.xkar.web.id': {'8.8.8.8'}, 'manage.kerja.site': {'8.8.8.8'},
               'kerja.site': {'1.1.1.1'}, 'mail.kerja.site': set()}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', side_effect=lambda name: dns.get(name, set())) as resolve, \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'xkar.web.id', 'account_id': 2}, {'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value={'mail.kerja.site'}), \
                patch.object(proxy, 'read_config', return_value=None), \
                patch.object(proxy, 'write_config') as write, \
                patch.object(proxy, 'reload_nginx'):
            result, _ = proxy.apply(worker, self.payload(), Path(directory))
        self.assertEqual(['kerja.site'], result['enabled_domains'])
        self.assertEqual('xkar.web.id', result['skipped_domains'][0]['domain'])
        self.assertIn('already serves the service directly', result['skipped_domains'][0]['reason'])
        self.assertEqual({'manage.xkar.web.id', 'manage.kerja.site'}, {call.args[0] for call in resolve.call_args_list})
        request = next(command for command in commands if command[0] == '/usr/bin/certbot')
        names = [request[index + 1] for index, arg in enumerate(request) if arg == '-d']
        self.assertEqual(['manage.kerja.site'], names)
        text = write.call_args.args[1]
        self.assertIn('listen 2083 ssl;', text)
        self.assertIn('listen 2087 ssl;', text)
        self.assertNotIn('server_name mail.kerja.site;', text)
        self.assertNotIn('server_name kerja.site;', text)

    def test_existing_mail_and_apex_proxies_are_preserved_without_reusing_their_certificate_for_manage(self):
        mail = proxy.proxy_server('mail.kerja.site', None, 'old-mail-cert', mail=True)
        apex = proxy.panel_port_server('kerja.site', self.manage, 'old-apex-cert', 2083)
        old_manage = proxy.panel_port_server('manage.kerja.site', self.manage, 'old-manage-cert', 2087)
        before = proxy.MARKER + '\n' + proxy.acme_server() + mail + apex + old_manage
        text = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'new-manage-cert'}, before)
        self.assertIn(mail, text)
        self.assertIn(apex, text)
        self.assertNotIn('old-manage-cert', text)
        self.assertEqual(3, text.count('/new-manage-cert/fullchain.pem;'))
        self.assertEqual(text, proxy.render(['kerja.site'], self.manage, {'kerja.site': 'new-manage-cert'}, text))

    def test_missing_or_foreign_manage_dns_reports_the_hostname_without_issuing_certificates(self):
        for addresses in (set(), {'1.1.1.1'}, {'8.8.8.8', '1.1.1.1'}):
            with self.subTest(addresses=addresses):
                worker = self.worker()
                with tempfile.TemporaryDirectory() as directory, \
                        patch.object(proxy, 'resolve_addresses', side_effect=lambda name: {'8.8.8.8'} if name == self.manage['host'] else addresses), \
                        patch.object(proxy, 'customer_domains', return_value=[{'domain': 'kerja.site', 'account_id': 1}]), \
                        patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                        patch.object(proxy, 'write_config') as write:
                    with self.assertRaisesRegex(ValueError, 'manage.kerja.site must resolve only to this server'):
                        proxy.apply(worker, self.payload(), Path(directory))
                    write.assert_not_called()
                self.assertFalse(any(call.args[0][0] == '/usr/bin/certbot' for call in worker.a.run.call_args_list))

    def test_manage_website_collision_is_rejected_without_overwriting_the_website(self):
        worker = self.worker()
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value={'manage.kerja.site'}), \
                patch.object(proxy, 'write_config') as write:
            with self.assertRaisesRegex(ValueError, 'already assigned to a hosted website'):
                proxy.apply(worker, self.payload(), Path(directory))
            write.assert_not_called()

    def test_initial_acme_configuration_failure_is_rolled_back(self):
        worker = self.worker()
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                patch.object(proxy, 'read_config', return_value=None), \
                patch.object(proxy, 'write_config'), \
                patch.object(proxy, 'reload_nginx', side_effect=RuntimeError('NGINX failed')), \
                patch.object(proxy, 'recover') as recover:
            with self.assertRaisesRegex(RuntimeError, 'NGINX failed'):
                proxy.apply(worker, self.payload(), Path(directory))
            recover.assert_called_once_with(worker, Path(directory))

    def run_webmail_dns(self, worker, resolver):
        payload = {'expected_hostname': 'medina.xkar.web.id', 'webmail_target': 'https://webmail.xkar.web.id',
                   'email': 'admin@example.com', 'proxy_service': 'webmail'}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', side_effect=resolver), \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                patch.object(proxy, 'read_config', return_value=None), \
                patch.object(proxy, 'write_config') as write, patch.object(proxy, 'reload_nginx'):
            result, _ = proxy.apply(worker, payload, Path(directory))
            self.assertIn('server_name webmail.kerja.site;', write.call_args.args[1])
            return result

    def test_missing_webmail_dns_uses_verified_dns_manager_before_certificate_creation(self):
        worker = self.worker()
        dns = {'webmail.xkar.web.id': {'8.8.8.8'}}
        worker.create_dns.side_effect = lambda payload: dns.update({payload['hostname']: {'8.8.8.8'}})
        result = self.run_webmail_dns(worker, lambda name: dns.get(name, set()))
        self.assertEqual(['kerja.site'], result['enabled_domains'])
        worker.create_dns.assert_called_once_with({'hostname': 'webmail.kerja.site', 'expected_hostname': 'medina.xkar.web.id'})
        self.assertTrue(any(call.args[0][0] == '/usr/bin/certbot' for call in worker.a.run.call_args_list))

    def test_external_webmail_dns_reports_the_exact_record_without_requesting_certificate(self):
        worker = self.worker()
        worker.create_dns.side_effect = ValueError('This zone is managed by an external DNS provider.')
        with self.assertRaisesRegex(ValueError, 'A record required: webmail.kerja.site -> 8.8.8.8, TTL 300'):
            self.run_webmail_dns(worker, lambda name: {'8.8.8.8'} if name == 'webmail.xkar.web.id' else set())
        self.assertFalse(any(call.args[0][0] == '/usr/bin/certbot' for call in worker.a.run.call_args_list))

    def test_webmail_dns_propagation_must_finish_before_issuing_a_certificate(self):
        worker = self.worker()
        worker.create_dns.return_value = 'A record created.'
        with self.assertRaisesRegex(ValueError, 'wait for public DNS propagation'):
            self.run_webmail_dns(worker, lambda name: {'8.8.8.8'} if name == 'webmail.xkar.web.id' else set())
        self.assertFalse(any(call.args[0][0] == '/usr/bin/certbot' for call in worker.a.run.call_args_list))

    def test_conflicting_webmail_dns_is_not_overwritten(self):
        worker = self.worker()
        with self.assertRaisesRegex(ValueError, 'Existing DNS records were preserved'):
            self.run_webmail_dns(worker, lambda name: {'8.8.8.8'} if name == 'webmail.xkar.web.id' else {'1.1.1.1'})
        worker.create_dns.assert_not_called()

    def test_webmail_apply_uses_independent_dns_certificates_and_preserves_manage_proxies(self):
        worker = self.worker()
        manage_text = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'existing-manage-cert'})
        dns = {'webmail.xkar.web.id': {'8.8.8.8'}, 'webmail.kerja.site': {'8.8.8.8'}}
        payload = {'expected_hostname': 'medina.xkar.web.id', 'webmail_target': 'https://webmail.xkar.web.id',
                   'email': 'admin@example.com', 'proxy_service': 'webmail'}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', side_effect=lambda name: dns.get(name, set())) as resolve, \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'xkar.web.id', 'account_id': 2}, {'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                patch.object(proxy, 'read_config', return_value=manage_text), \
                patch.object(proxy, 'write_config') as write, \
                patch.object(proxy, 'reload_nginx'):
            result, _ = proxy.apply(worker, payload, Path(directory))
        self.assertEqual(['kerja.site'], result['enabled_domains'])
        self.assertEqual('webmail', result['proxy_service'])
        self.assertEqual({'webmail.xkar.web.id', 'webmail.kerja.site'}, {call.args[0] for call in resolve.call_args_list})
        request = next(call.args[0] for call in worker.a.run.call_args_list if call.args[0][0] == '/usr/bin/certbot')
        self.assertEqual(['webmail.kerja.site'], [request[index + 1] for index, arg in enumerate(request) if arg == '-d'])
        text = write.call_args.args[1]
        self.assertIn('server_name webmail.kerja.site;', text)
        self.assertNotIn('server_name webmail.xkar.web.id;', text)
        self.assertEqual(1, text.count('listen 2083 ssl;'))
        self.assertEqual(1, text.count('listen 2087 ssl;'))
        self.assertIn('/existing-manage-cert/fullchain.pem;', text)
        self.assertIn('proxy_pass https://127.0.0.1:443;', text)
        self.assertIn('proxy_ssl_name webmail.xkar.web.id;', text)
        self.assertIn('proxy_ssl_verify on;', text)
        self.assertNotIn('127.0.0.1:20000', text)
        self.assertNotIn('asdig-space-title', text)

    def test_mail_apply_requires_only_mail_dns_and_preserves_manage_proxies(self):
        worker = self.worker()
        manage_text = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'existing-manage-cert'})
        dns = {'mail.xkar.web.id': {'8.8.8.8'}, 'mail.kerja.site': {'8.8.8.8'}}
        payload = {'expected_hostname': 'medina.xkar.web.id', 'mail_target': 'https://mail.xkar.web.id',
                   'email': 'admin@example.com', 'proxy_service': 'mail'}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', side_effect=lambda name: dns.get(name, set())) as resolve, \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'xkar.web.id', 'account_id': 2}, {'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                patch.object(proxy, 'read_config', return_value=manage_text), \
                patch.object(proxy, 'write_config') as write, \
                patch.object(proxy, 'reload_nginx'):
            result, _ = proxy.apply(worker, payload, Path(directory))
        self.assertEqual(['kerja.site'], result['enabled_domains'])
        self.assertEqual('mail', result['proxy_service'])
        self.assertEqual({'mail.xkar.web.id', 'mail.kerja.site'}, {call.args[0] for call in resolve.call_args_list})
        request = next(call.args[0] for call in worker.a.run.call_args_list if call.args[0][0] == '/usr/bin/certbot')
        self.assertEqual(['mail.kerja.site'], [request[index + 1] for index, arg in enumerate(request) if arg == '-d'])
        text = write.call_args.args[1]
        self.assertIn('server_name mail.kerja.site;', text)
        self.assertNotIn('server_name mail.xkar.web.id;', text)
        self.assertEqual(1, text.count('listen 2083 ssl;'))
        self.assertEqual(1, text.count('listen 2087 ssl;'))
        self.assertIn('/existing-manage-cert/fullchain.pem;', text)
        self.assertIn('proxy_set_header x-webobjects-server-name $host;', text)
        self.assertIn('proxy_set_header x-webobjects-server-url https://$host;', text)
        self.assertIn('proxy_redirect https://mail.xkar.web.id/ https://$host/;', text)
        self.assertIn('proxy_cookie_domain mail.xkar.web.id $host;', text)
        self.assertIn('proxy_pass http://127.0.0.1:20000;', text)
        self.assertEqual(text, proxy.render(['kerja.site'], {'host': 'mail.xkar.web.id', 'port': 443},
                                          {'kerja.site': proxy.cert_name(['kerja.site'], 'mail')}, text, 'mail'))
        # Applying Manage again must retain the Mail proxy and its certificate.
        reapplied = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'existing-manage-cert'}, text)
        self.assertIn('/' + proxy.cert_name(['kerja.site'], 'mail') + '/fullchain.pem;', reapplied)
        self.assertIn('server_name mail.kerja.site;', reapplied)

    def test_unavailable_mail_backend_stops_before_writing_configuration(self):
        worker = self.worker()
        worker.a.run.side_effect = RuntimeError('Webmail unavailable')
        payload = {'expected_hostname': 'medina.xkar.web.id', 'mail_target': 'https://mail.xkar.web.id',
                   'email': 'admin@example.com', 'proxy_service': 'mail'}
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), \
                patch.object(proxy, 'write_config') as write:
            with self.assertRaisesRegex(RuntimeError, 'Webmail unavailable'):
                proxy.apply(worker, payload, Path(directory))
            write.assert_not_called()

    def test_applying_each_proxy_service_preserves_the_other_two(self):
        mail = proxy.render(['kerja.site'], {'host': 'mail.xkar.web.id'}, {'kerja.site': 'mail-cert'}, service='mail')
        both = proxy.render(['kerja.site'], {'host': 'webmail.xkar.web.id'}, {'kerja.site': 'webmail-cert'}, mail, 'webmail')
        all_three = proxy.render(['kerja.site'], self.manage, {'kerja.site': 'manage-cert'}, both, 'manage')
        for service, target in [('manage', self.manage), ('mail', {'host': 'mail.xkar.web.id'}), ('webmail', {'host': 'webmail.xkar.web.id'})]:
            result = proxy.render(['kerja.site'], target, {'kerja.site': service + '-cert'}, all_three, service)
            for prefix in ('manage', 'mail', 'webmail'):
                self.assertIn('server_name ' + prefix + '.kerja.site;', result)
                self.assertIn('/' + prefix + '-cert/fullchain.pem;', result)

    def test_mail_target_only_allows_standard_https_port(self):
        self.assertEqual({'host': 'mail.xkar.web.id', 'port': 443}, proxy.parse_target('https://mail.xkar.web.id', 'Mail'))
        for value in ('http://mail.xkar.web.id', 'https://mail.xkar.web.id:2087', 'https://user:pass@mail.xkar.web.id'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                proxy.parse_target(value, 'Mail')
        self.assertNotEqual(proxy.cert_name(['kerja.site']), proxy.cert_name(['kerja.site'], 'mail'))

    def test_certificate_failure_rolls_back_without_enabling_uncertified_domains(self):
        worker = self.worker()
        worker.a.run.side_effect = lambda args, *rest: (_ for _ in ()).throw(RuntimeError('issuance failed')) if args[0] == '/usr/bin/certbot' else ''
        with tempfile.TemporaryDirectory() as directory, \
                patch.object(proxy, 'resolve_addresses', return_value={'8.8.8.8'}), \
                patch.object(proxy, 'customer_domains', return_value=[{'domain': 'kerja.site', 'account_id': 1}]), \
                patch.object(proxy, 'reserved_domain_names', return_value=set()), \
                patch.object(proxy, 'read_config', return_value=proxy.MARKER + '\n' + proxy.acme_server()), \
                patch.object(proxy, 'write_config') as write, \
                patch.object(proxy, 'recover') as recover:
            with self.assertRaisesRegex(ValueError, 'could not be issued'):
                proxy.apply(worker, self.payload(), Path(directory))
            write.assert_not_called()
            recover.assert_called_once_with(worker, Path(directory))


if __name__ == '__main__':
    unittest.main()
