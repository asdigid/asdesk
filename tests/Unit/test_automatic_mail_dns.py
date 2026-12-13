import base64
import importlib.util
import tempfile
from pathlib import Path
import unittest
from types import SimpleNamespace
from unittest.mock import Mock, patch

specification = importlib.util.spec_from_file_location('automatic_mail_dns_test', Path(__file__).resolve().parents[2] / 'server-agent/automatic_mail_dns.py')
mail_dns = importlib.util.module_from_spec(specification)
specification.loader.exec_module(mail_dns)


def row(name, kind, value):
    return {'name': name, 'type': kind, 'value': value}


class AutomaticMailDnsTest(unittest.TestCase):
    def test_new_local_domain_gets_spf_dmarc_and_actual_supplied_public_key(self):
        key = base64.b64encode(bytes(range(256)) + bytes(range(38))).decode()
        self.assertEqual([
            ('customer.example.', 'v=spf1 ip4:8.8.8.8 ~all'),
            ('_dmarc.customer.example.', 'v=DMARC1; p=none'),
            ('asdig._domainkey.customer.example.', 'v=DKIM1; k=rsa; p=' + key),
        ], mail_dns.additions([], 'customer.example', '8.8.8.8', key))

    def test_existing_authentication_policies_are_preserved_byte_for_byte(self):
        rows = [row('customer.example.', 'TXT', '"v=spf1 include:external.example -all"'),
                row('_dmarc.customer.example.', 'TXT', '"v=DMARC1; p=reject; rua=mailto:reports@external.example"'),
                row('asdig._domainkey.customer.example.', 'TXT', '"v=DKIM1; p=existing"')]
        before = [dict(item) for item in rows]
        self.assertEqual([], mail_dns.additions(rows, 'customer.example', '8.8.8.8', 'unused-existing-selector'))
        self.assertEqual(before, rows)

    def test_cname_delegated_dmarc_and_dkim_are_not_overwritten(self):
        rows = [row('_dmarc.customer.example.', 'CNAME', 'policy.external.example.'),
                row('asdig._domainkey.customer.example.', 'CNAME', 'key.external.example.')]
        self.assertEqual([('customer.example.', 'v=spf1 ip4:8.8.8.8 ~all')], mail_dns.additions(rows, 'customer.example', '8.8.8.8', 'unused'))

    def test_split_or_escaped_spf_is_recognized_and_not_duplicated(self):
        for value in ('"v=sp" "f1 include:external.example -all"', '"v=spf1\\032include:external.example -all"'):
            with self.subTest(value=value):
                additions = mail_dns.additions([row('customer.example.', 'TXT', value)], 'customer.example', '8.8.8.8')
                self.assertFalse(any(name == 'customer.example.' for name, _ in additions))

    def test_other_txt_records_are_preserved_while_spf_is_added(self):
        rows = [row('customer.example.', 'TXT', '"google-site-verification=keep"')]
        self.assertIn(('customer.example.', 'v=spf1 ip4:8.8.8.8 ~all'), mail_dns.additions(rows, 'customer.example', '8.8.8.8'))
        self.assertEqual('"google-site-verification=keep"', rows[0]['value'])

    def test_no_dkim_is_invented_without_an_actual_key(self):
        self.assertFalse(any('_domainkey' in name for name, _ in mail_dns.additions([], 'customer.example', '8.8.8.8')))

    def test_invalid_public_key_is_rejected(self):
        for key in ('not!base64', base64.b64encode(b'too small').decode()):
            with self.subTest(key=key), self.assertRaises(ValueError):
                mail_dns.additions([], 'customer.example', '8.8.8.8', key)

    def test_local_mail_requires_matching_address(self):
        rows = [row('customer.example.', 'MX', '10 mail.customer.example.'), row('mail.customer.example.', 'A', '8.8.8.8')]
        self.assertTrue(mail_dns.local_mail(rows, 'customer.example', '8.8.8.8', 'mail.provider.example'))
        self.assertFalse(mail_dns.local_mail(rows, 'customer.example', '1.1.1.1', 'mail.provider.example'))

    def test_external_null_or_mixed_mx_is_skipped(self):
        for records in (['0 .'], ['10 external.example.'], ['10 mail.customer.example.', '20 backup.external.example.'], []):
            with self.subTest(records=records):
                rows = [row('customer.example.', 'MX', value) for value in records] + [row('mail.customer.example.', 'A', '8.8.8.8')]
                self.assertFalse(mail_dns.local_mail(rows, 'customer.example', '8.8.8.8', 'mail.provider.example'))

    def test_public_external_mx_prevents_local_mail_registration_and_key_creation(self):
        agent = Mock()
        agent.sql.return_value = '0'
        def run(command, *args):
            if command[0] == '/usr/bin/dig':
                return '10 mx.external.example.\n'
            return 'smtp' if command[-1] == 'default_transport' else ''
        agent.run.side_effect = run
        mail = Mock()
        mail.options = {'server_ip': '8.8.8.8', 'hostname': 'mail.provider.example'}
        mail.registry = {'domains': {}}
        dns = SimpleNamespace(zones={'customer.example': '/unused.zone'})
        rows = [row('customer.example.', 'MX', '10 mail.customer.example.'), row('mail.customer.example.', 'A', '8.8.8.8')]
        manager_module = Mock()
        manager_module.ZoneManager.return_value.canonical.return_value = (Path('/unused.zone'), '', rows, set())
        owner = {'domain': 'customer.example', 'id': 7, 'username': 'customer', 'primary_domain': 'customer.example'}
        with patch.object(Path, 'exists', return_value=True), patch.object(mail_dns, 'candidates', return_value=[owner]), patch.object(mail_dns, 'load', return_value=manager_module):
            result = mail_dns.provision(agent, dns, 'customer.example', {'server_ip': '8.8.8.8'}, mail)
        self.assertIn('Public DNS uses external', result)
        mail.sql_insert.assert_not_called()
        mail.dkim.assert_not_called()
        agent.create_file.assert_not_called()

    def test_managed_mailman_transport_allows_automatic_publication(self):
        domain = 'customer.example'
        key = base64.b64encode(bytes(range(256)) + bytes(range(38))).decode()
        owner = {'domain': domain, 'id': 7, 'username': 'customer', 'primary_domain': domain}
        meta = {'owner': 7, 'username': 'customer', 'routing': 'local', 'public_key': key}
        canonical = f'{domain}. 300 IN SOA ns.example. admin.example. 42 3600 900 1209600 300\n'
        rows = [row(domain + '.', 'MX', f'10 mail.{domain}.'), row(f'mail.{domain}.', 'A', '8.8.8.8')]
        manager_module = Mock()
        manager = manager_module.ZoneManager.return_value
        rules = Mock()
        rules.txt_value.side_effect = lambda value: '"' + value + '"'
        mail = Mock()
        mail.options = {'hostname': 'mail.provider.example', 'server_ip': '8.8.8.8'}
        mail.registry = {'domains': {domain: meta}}
        agent = Mock()
        agent.sql.return_value = '0'

        def run(command, *args):
            if command[0] == '/usr/sbin/postmap':
                return 'lists.provider.example\tlmtp:[127.0.0.1]:8024\n'
            if command[0] == '/usr/bin/dig':
                return f'10 mail.{domain}.\n'
            return {'default_transport': 'smtp', 'transport_maps': 'hash:/etc/postfix/asdesk-mailman-transport'}.get(command[-1], '')

        agent.run.side_effect = run
        with tempfile.TemporaryDirectory() as directory:
            agent.STATE = Path(directory)
            zone_path = agent.STATE / 'customer.zone'
            zone_path.write_text(canonical)
            manager.canonical.return_value = (zone_path, canonical, rows, set())
            dns = Mock()
            dns.zones = {domain: zone_path}
            modules = {'dns_manager': manager_module, 'zone_records': rules, 'mail_manager': Mock()}
            path_exists = Path.exists

            def exists(path):
                return path == Path('/etc/asdesk-mail/foundation.json') or path_exists(path)

            with patch.object(mail_dns, 'candidates', return_value=[owner]), \
                    patch.object(mail_dns, 'load', side_effect=lambda agent, name: modules[name]), \
                    patch.object(mail_dns, 'KEY_ROOT', agent.STATE / 'dkim'), \
                    patch.object(Path, 'exists', autospec=True, side_effect=exists):
                result = mail_dns.provision(agent, dns, domain, {'server_ip': '8.8.8.8'}, mail, verify_public=True)

        self.assertIn('records published', result)
        published = dns.atomic.call_args.args[1]
        self.assertIn('admin.example. 43 ', published)
        self.assertIn(f'{domain}.\t300\tIN\tTXT\t"v=spf1 ip4:8.8.8.8 ~all"', published)
        self.assertIn(f'_dmarc.{domain}.\t300\tIN\tTXT\t"v=DMARC1; p=none"', published)
        self.assertIn(f'asdig._domainkey.{domain}.\t300\tIN\tTXT\t"v=DKIM1; k=rsa; p={key}"', published)
        mail.dns.assert_called_once_with(domain, meta)
        manager.refresh.assert_called_once_with(domain)

    def test_custom_transport_remains_ineligible_for_automatic_spf(self):
        managed_map = 'hash:/etc/postfix/asdesk-mailman-transport'
        cases = [
            ({'relayhost': '[smtp.provider.example]'}, ''),
            ({'transport_maps': 'hash:/etc/postfix/custom'}, ''),
            ({'transport_maps': managed_map + ', hash:/etc/postfix/custom'}, ''),
            ({'transport_maps': managed_map}, 'lists.example smtp:[external.example]'),
            ({'transport_maps': managed_map}, '* lmtp:[127.0.0.1]:8024'),
        ]
        for settings, entries in cases:
            with self.subTest(settings=settings, entries=entries):
                agent = Mock()
                agent.run.side_effect = lambda command, *args: (
                    entries if command[0] == '/usr/sbin/postmap'
                    else settings.get(command[-1], 'smtp' if command[-1] == 'default_transport' else '')
                )
                self.assertTrue(mail_dns.has_custom_transport(agent))

    def test_custom_mail_alias_or_ipv6_requires_review(self):
        for kind, value in (('CNAME', 'mail.external.example.'), ('AAAA', '2001:db8::1')):
            rows = [row('customer.example.', 'MX', '10 mail.customer.example.'), row('mail.customer.example.', 'A', '8.8.8.8'), row('mail.customer.example.', kind, value)]
            self.assertFalse(mail_dns.local_mail(rows, 'customer.example', '8.8.8.8', 'mail.provider.example'))


if __name__ == '__main__':
    unittest.main()
