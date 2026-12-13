import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('login_landing', Path(__file__).resolve().parents[2] / 'server-agent/login_landing.py')
landing = importlib.util.module_from_spec(spec)
spec.loader.exec_module(landing)


class LoginLandingTest(unittest.TestCase):
    def test_http_redirect_changes_only_canonical_manage_server_and_preserves_acme(self):
        canonical = '''server {
 listen 80;
 server_name manage.xkar.web.id;
 location ^~ /.well-known/acme-challenge/ { root /var/www/acme; }
 location / { return 302 https://$host:2087$request_uri; }
}'''
        customer = canonical.replace('manage.xkar.web.id', 'manage.customer.test')
        actual = landing.http_landing(canonical + '\n' + customer)
        self.assertIn('return 302 https://$host$request_uri;', actual)
        self.assertIn(customer, actual)
        self.assertIn('location ^~ /.well-known/acme-challenge/ { root /var/www/acme; }', actual)
        self.assertEqual(actual, landing.http_landing(actual))

    def test_quoted_braces_and_comments_do_not_end_server_block(self):
        blocks = list(landing.server_blocks('server { # }\n listen 443 ssl; server_name manage.xkar.web.id; set $x "}"; location / { return 200; } }'))
        self.assertEqual(1, len(blocks))
        self.assertIn('location / { return 200; }', blocks[0])

    def test_specific_https_addresses_are_included_without_duplicate_wildcards(self):
        loaded = "listen 127.0.0.1:443 ssl;\nlisten 104.168.82.69:443 ssl;\nlisten 0.0.0.0:443 ssl;\nlisten 104.168.82.69:443 ssl;"
        bindings = landing.https_bindings(loaded)
        self.assertEqual(['104.168.82.69', '127.0.0.1'], bindings)
        text = landing.config(bindings)
        self.assertIn('proxy_ssl_verify on;', text)
        self.assertIn('proxy_ssl_verify_depth 3;', text)
        self.assertIn('listen 127.0.0.1:443 ssl;', text)
        self.assertIn('listen 104.168.82.69:443 ssl;', text)

    def test_reload_check_retries_old_certificate_until_new_worker_is_ready(self):
        failure = subprocess.CalledProcessError(60, ['curl'], stderr='certificate hostname mismatch')
        with patch.object(landing, 'verify', side_effect=[failure, None]) as verify, patch.object(landing.time, 'sleep'):
            landing.verify_ready([(443, '/', 'data-login-landing')])
        self.assertEqual(2, verify.call_count)

    def test_persistent_certificate_failure_reports_curl_error(self):
        failure = subprocess.CalledProcessError(60, ['curl'], stderr='certificate hostname mismatch')
        with patch.object(landing, 'verify', side_effect=failure), patch.object(landing.time, 'monotonic', side_effect=[0, 21]):
            with self.assertRaisesRegex(RuntimeError, 'certificate hostname mismatch'):
                landing.verify_ready([(443, '/', 'data-login-landing')])

    def test_generated_https_config_passes_nginx_validation(self):
        with tempfile.TemporaryDirectory(prefix='asdig-login-nginx-') as name:
            root = Path(name)
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=manage.xkar.web.id', '-keyout', str(root / 'privkey.pem'), '-out', str(root / 'fullchain.pem')], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            text = landing.config(['127.0.0.1']).replace('listen 443 ssl;', 'listen 18443 ssl;').replace(':443 ssl;', ':18443 ssl;').replace('/var/log/nginx/asdig-login-landing.error.log', str(root / 'landing.error.log')).replace('/etc/letsencrypt/live/asdig-manage-panel/', str(root) + '/')
            text = text.replace('/etc/pki/tls/certs/ca-bundle.crt', str(root / 'fullchain.pem'))
            settings = f'pid {root}/nginx.pid;\nerror_log stderr;\nevents {{}}\nhttp {{ access_log off;\n'
            for kind in ('client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'):
                settings += f'{kind}_temp_path {root}/{kind};\n'
            config = root / 'nginx.conf'
            config.write_text(settings + text + '\n}\n')
            result = subprocess.run(['nginx', '-t', '-p', str(root), '-c', str(config), '-e', 'stderr'], capture_output=True, text=True)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertNotIn('conflicting server name', result.stderr)


if __name__ == '__main__':
    unittest.main()
