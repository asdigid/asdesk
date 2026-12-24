import importlib.util
import json
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock


path = Path(__file__).resolve().parents[2] / 'server-agent' / 'dns_manager.py'
spec = importlib.util.spec_from_file_location('dns_manager_under_test', path)
dns_manager = importlib.util.module_from_spec(spec)
spec.loader.exec_module(dns_manager)


def txt(name, value):
    return {'name': name, 'type': 'TXT', 'ttl': 300, 'value': value}


class CustomDnsRecoveryTest(unittest.TestCase):
    def setUp(self):
        self.worker = dns_manager.ZoneManager.__new__(dns_manager.ZoneManager)
        self.worker.a = Mock()
        self.worker.dns = SimpleNamespace(zones={'kerja.site': '/var/named/kerja.site'})
        self.worker.r = Mock()
        self.worker.r.editable.return_value = True
        self.worker.r.record.side_effect = lambda row, zone: row
        self.worker.account_txt_scope = Mock(return_value=(
            {'explore.kerja.site'},
            {'explore.kerja.site': {7}, 'other.explore.kerja.site': {8}},
        ))
        self.worker.publish_candidate = Mock()
        self.worker.refresh = Mock()
        self.record = txt('_restore-test.explore.kerja.site.', '"asdesk-restore-test"')

    def test_snapshot_filters_shared_zone_and_managed_txt_records(self):
        rows = [
            self.record,
            txt('_verify.other.explore.kerja.site.', '"another account"'),
            txt('_dmarc.explore.kerja.site.', '"v=DMARC1; p=reject"'),
            txt('_verify.another.kerja.site.', '"another site"'),
            txt('_verify.delegated.explore.kerja.site.', '"delegated"'),
            {'name': 'delegated.explore.kerja.site.', 'type': 'NS'},
        ]
        self.worker.canonical = Mock(return_value=(None, '', rows, set()))

        self.assertEqual([self.record], self.worker.account_txt_snapshot(7))

    def test_restore_publishes_missing_txt_and_skips_identical_values(self):
        with tempfile.TemporaryDirectory() as directory:
            folder = Path(directory)
            zone = folder / 'kerja.site'
            zone.write_text('existing zone')
            self.worker.canonical = Mock(return_value=(zone, 'existing zone', [], set()))
            self.worker.r.single_serial.side_effect = lambda candidate, current: candidate

            self.assertEqual(1, self.worker.restore_account_txt(7, [self.record], folder))
            _, _, candidate, original = self.worker.publish_candidate.call_args.args
            self.assertIn(self.record['name'] + '\t300\tIN\tTXT\t"asdesk-restore-test"', candidate)
            self.assertEqual('existing zone', original)

            self.worker.publish_candidate.reset_mock()
            self.worker.canonical.return_value = (zone, 'existing zone', [self.record], set())
            self.assertEqual(0, self.worker.restore_account_txt(7, [self.record], folder))
            self.worker.publish_candidate.assert_not_called()

    def test_restore_refuses_destination_conflict_and_foreign_records(self):
        conflict = txt(self.record['name'], '"destination value"')
        self.worker.canonical = Mock(return_value=(None, '', [conflict], set()))
        with self.assertRaisesRegex(ValueError, 'already exists'):
            self.worker.restore_account_txt(7, [self.record], Path('/unused'))
        with self.assertRaisesRegex(ValueError, 'outside an approved'):
            self.worker.restore_account_txt(7, [txt('_verify.other.explore.kerja.site.', '"foreign"')], Path('/unused'))
        self.worker.publish_candidate.assert_not_called()

    def test_public_dns_verification_reports_match_pending_and_unavailable(self):
        self.worker.a.run.side_effect = [
            'ns1.example.net. hostmaster.example.net. 2026122201 3600 600 86400 300\n',
            'ns1.example.net. hostmaster.example.net. 2026122201 3600 600 86400 300\n',
        ]
        self.assertIn('Public DNS resolver confirms the current zone serial.',
                      self.worker.public_verification_message('example.net'))

        self.worker.a.run.side_effect = [
            'ns1.example.net. hostmaster.example.net. 2026122202 3600 600 86400 300\n',
            'ns1.example.net. hostmaster.example.net. 2026122201 3600 600 86400 300\n',
        ]
        self.assertIn('not confirmed', self.worker.public_verification_message('example.net'))

        self.worker.a.run.side_effect = [RuntimeError('resolver timeout')]
        self.assertIn('pending', self.worker.public_verification_message('example.net'))

    def test_pending_public_verification_updates_the_saved_operation_message(self):
        self.worker.a.sql.return_value = json.dumps({
            'id': 42,
            'zone_name': 'example.net',
            'message': 'DNS record saved. BIND is serving the new serial. Public DNS check is pending; local verification succeeded. Checked at 2026-12-22 17:28:27 UTC.',
        })
        self.worker.public_verification_message = Mock(
            return_value='Public DNS resolver confirms the current zone serial. Checked at 2026-12-22 17:29:27 UTC.'
        )
        self.worker.update = Mock()

        self.worker.retry_public_verifications()

        self.worker.update.assert_called_once_with(
            'dns_operations',
            42,
            message='DNS record saved. BIND is serving the new serial. Public DNS resolver confirms the current zone serial. Checked at 2026-12-22 17:29:27 UTC.',
        )
