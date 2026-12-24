import base64
import hashlib
import importlib.util
from pathlib import Path
import unittest
from unittest.mock import Mock, patch

specification = importlib.util.spec_from_file_location('mail_auth_report_test', Path(__file__).resolve().parents[2] / 'server-agent/mail_auth_verification.py')
report = importlib.util.module_from_spec(specification)
specification.loader.exec_module(report)


class MailAuthVerificationTest(unittest.TestCase):
    def records(self, public=b'public-key'):
        return {'spf': ['v=spf1 ip4:8.8.8.8 ~all'], 'dmarc': ['v=DMARC1; p=none'], 'dkim': ['v=DKIM1; k=rsa; p=' + base64.b64encode(public).decode()]}

    def test_expected_dns_values_match_actual_supplied_public_key(self):
        self.assertEqual({'spf': 'pass', 'dkim': 'pass', 'dmarc': 'pass'}, report.evaluate(self.records(), '8.8.8.8', b'public-key'))

    def test_spf_mechanism_order_does_not_authorize_ip_after_all(self):
        records = self.records()
        records['spf'] = ['v=spf1 -all ip4:8.8.8.8']
        self.assertEqual('fail', report.evaluate(records, '8.8.8.8', b'public-key')['spf'])
        records['spf'] = ['v=spf1 -ip4:8.8.8.8 ip4:8.8.8.8 ~all']
        self.assertEqual('fail', report.evaluate(records, '8.8.8.8', b'public-key')['spf'])

    def test_spf_includes_require_review_and_duplicate_records_fail(self):
        records = self.records()
        records['spf'] = ['v=spf1 include:external.example ~all']
        self.assertEqual('review', report.evaluate(records, '8.8.8.8', b'public-key')['spf'])
        records['spf'].append('v=spf1 ip4:8.8.8.8 ~all')
        self.assertEqual('fail', report.evaluate(records, '8.8.8.8', b'public-key')['spf'])

    def test_dkim_mismatch_or_missing_actual_key_cannot_pass(self):
        self.assertEqual('fail', report.evaluate(self.records(), '8.8.8.8', b'other-key')['dkim'])
        self.assertEqual('unavailable', report.evaluate(self.records(), '8.8.8.8', None)['dkim'])

    def test_duplicate_dmarc_policy_tags_fail(self):
        records = self.records()
        records['dmarc'] = ['v=DMARC1; p=none; p=reject']
        self.assertEqual('fail', report.evaluate(records, '8.8.8.8', b'public-key')['dmarc'])

    def verify(self, *, changed=False, unavailable=False, signing=True, previously_verified=False, servfail=False):
        mail = Mock()
        mail.options = {'server_ip': '8.8.8.8'}
        public = b'actual-public-DER-key'
        encoded = base64.b64encode(public).decode()
        calls = []
        def run(command, *args):
            calls.append(command)
            if command[0] == '/usr/bin/openssl':
                return '-----BEGIN PUBLIC KEY-----\n' + encoded + '\n-----END PUBLIC KEY-----'
            if servfail and '@8.8.8.8' in command:
                return ';; ->>HEADER<<- opcode: QUERY, status: SERVFAIL, id: 1'
            if unavailable and '@8.8.8.8' in command:
                raise RuntimeError('Timeout')
            owner, kind = command[-2:]
            if kind == 'MX':return '10 mail.customer.example.'
            if owner.startswith('asdig.'):
                return '"v=DKIM1; k=rsa; p=' + encoded[:12] + '" "' + encoded[12:] + '"'
            if owner.startswith('_dmarc.'):return '"v=DMARC1; p=none"'
            return '"v=spf1 ip4:8.8.8.8 ~all"'
        mail.a.run.side_effect = run
        meta = {'key_hash': 'wrong' if changed else hashlib.sha256(b'private-material').hexdigest(), 'dkim_verified': previously_verified}
        config = 'enabled = true;\ndomain { "customer.example" { selector = "asdig"; path = "/var/lib/asdesk-mail/dkim/customer.example.asdig.key"; } }' if signing else 'enabled = true;\ndomain {}'
        with patch.object(Path, 'read_bytes', return_value=b'private-material'), patch.object(Path, 'read_text', return_value=config):
            result = report.verify(mail, 'customer.example', meta)
        return result, meta, calls

    def test_two_resolver_report_checks_real_key_derivation_and_omits_private_material(self):
        result, meta, calls = self.verify()
        self.assertTrue(result['verified'])
        self.assertTrue(meta['dkim_verified'])
        self.assertEqual(['1.1.1.1', '8.8.8.8'], [row['resolver'] for row in result['resolvers']])
        self.assertNotIn('private-material', repr(result))
        self.assertTrue(any(command[0] == '/usr/bin/openssl' and '-pubout' in command for command in calls))

    def test_second_resolver_failure_cannot_retain_previous_verified_result(self):
        result, meta, _ = self.verify(unavailable=True)
        self.assertFalse(result['verified'])
        self.assertFalse(meta['dkim_verified'])
        self.assertEqual('unavailable', result['resolvers'][1]['dkim'])

    def test_resolver_outage_reports_review_without_disabling_an_unchanged_verified_key(self):
        result, meta, _ = self.verify(unavailable=True, previously_verified=True)
        self.assertFalse(result['verified'])
        self.assertTrue(meta['dkim_verified'])

    def test_report_reflects_signing_configuration_after_worker_reconciliation(self):
        result, meta, _ = self.verify(signing=False)
        mail = Mock(registry={'domains': {'customer.example': meta}})
        config = 'enabled = true;\ndomain { "customer.example" { selector = "asdig"; path = "/var/lib/asdesk-mail/dkim/customer.example.asdig.key"; } }'
        with patch.object(Path, 'read_text', return_value=config):
            report.refresh_signing_state(mail)
        self.assertTrue(result['verified'])
        self.assertTrue(result['signing_configured'])
        mail.save.assert_called_once()

    def test_servfail_is_lookup_unavailable_rather_than_missing_dns(self):
        result, meta, _ = self.verify(servfail=True, previously_verified=True)
        self.assertFalse(result['verified'])
        self.assertTrue(meta['dkim_verified'])
        self.assertEqual('unavailable', result['resolvers'][1]['spf'])
        self.assertEqual('unavailable', result['resolvers'][1]['dkim'])

    def test_changed_key_is_not_read_by_openssl_or_reported_as_matching(self):
        result, meta, calls = self.verify(changed=True)
        self.assertFalse(result['verified'])
        self.assertFalse(meta['dkim_verified'])
        self.assertEqual('changed', result['key_status'])
        self.assertFalse(any(command[0] == '/usr/bin/openssl' for command in calls))

    def test_matching_dns_does_not_imply_signing_is_configured(self):
        result, meta, _ = self.verify(signing=False)
        self.assertTrue(meta['dkim_verified'])
        self.assertFalse(result['verified'])
        self.assertFalse(result['signing_configured'])


if __name__ == '__main__':
    unittest.main()
