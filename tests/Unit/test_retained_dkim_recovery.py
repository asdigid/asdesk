import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

specification = importlib.util.spec_from_file_location('retained_key_recovery', Path(__file__).resolve().parents[2] / 'server-agent/automatic_mail_dns.py')
module = importlib.util.module_from_spec(specification)
specification.loader.exec_module(module)


class RetainedDkimRecoveryTest(unittest.TestCase):
    def fixture(self, root, *, changed=False, completed=True, domain='customer.example'):
        key_root = root / 'keys'
        key_root.mkdir()
        key = key_root / 'customer.example.asdig.key'
        key.write_bytes(b'changed-key' if changed else b'original-private-key')
        old_hash = hashlib.sha256(b'original-private-key').hexdigest()
        operation = root / 'operations' / '92'
        operation.mkdir(parents=True)
        (operation / 'mail-registry-before.json').write_text(json.dumps({'version': 1, 'domains': {domain: {'owner': 27, 'username': 'olduser', 'key_hash': old_hash}}}))
        (operation / 'retired-account.json').write_text(json.dumps({'spec': {'account_id': 27, 'username': 'olduser'}}))
        (operation / 'operation.json').write_text(json.dumps({'action': 'delete', 'operation_id': 92, 'account_id': 27, 'stage': 'complete'}))
        if completed:
            (operation / 'account-delete-complete.json').write_text(json.dumps({'account_id': 27}))
        journal = root / 'journal'
        journal.mkdir()
        mail = Mock()
        mail.a.STATE = root
        mail.a.sql.side_effect = ['0', '1']
        mail.a.create_file.side_effect = lambda path, text, mode: path.write_text(text)
        meta = {'owner': 38, 'username': 'newuser', 'routing': 'local'}
        return key_root, key, journal, mail, meta, operation

    def test_completed_deletion_proves_unchanged_key_and_recovers_registration_without_rotating_key(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            key_root, key, journal, mail, meta, _ = self.fixture(root)
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertTrue(module.recover_retired_key(mail, 'customer.example', meta, journal))
            self.assertEqual(b'original-private-key', key.read_bytes())
            self.assertEqual(hashlib.sha256(b'original-private-key').hexdigest(), meta['key_hash'])
            self.assertEqual(92, meta['retained_key_deletion_id'])
            self.assertFalse(meta['dkim_verified'])
            audit = json.loads((journal / 'retained-key-registration.json').read_text())
            self.assertEqual(27, audit['previous_account_id'])
            self.assertEqual(38, audit['account_id'])
            self.assertNotIn('original-private-key', json.dumps(audit))
            mail.save.assert_called_once()

    def test_changed_key_is_preserved_without_adoption(self):
        with tempfile.TemporaryDirectory() as temporary:
            key_root, key, journal, mail, meta, _ = self.fixture(Path(temporary), changed=True)
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertFalse(module.recover_retired_key(mail, 'customer.example', meta, journal))
            self.assertEqual(b'changed-key', key.read_bytes())
            self.assertNotIn('key_hash', meta)
            mail.save.assert_not_called()

    def test_incomplete_deletion_does_not_transfer_key_ownership(self):
        with tempfile.TemporaryDirectory() as temporary:
            key_root, _, journal, mail, meta, _ = self.fixture(Path(temporary), completed=False)
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertFalse(module.recover_retired_key(mail, 'customer.example', meta, journal))
            mail.save.assert_not_called()

    def test_old_account_still_existing_prevents_recovery(self):
        with tempfile.TemporaryDirectory() as temporary:
            key_root, _, journal, mail, meta, _ = self.fixture(Path(temporary))
            mail.a.sql.side_effect = ['1']
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertFalse(module.recover_retired_key(mail, 'customer.example', meta, journal))
            mail.save.assert_not_called()

    def test_failed_operation_does_not_transfer_key_even_with_a_completion_file(self):
        with tempfile.TemporaryDirectory() as temporary:
            key_root, _, journal, mail, meta, _ = self.fixture(Path(temporary))
            mail.a.sql.side_effect = ['0', '0']
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertFalse(module.recover_retired_key(mail, 'customer.example', meta, journal))
            mail.save.assert_not_called()

    def test_key_registered_for_another_domain_is_not_adopted(self):
        with tempfile.TemporaryDirectory() as temporary:
            key_root, _, journal, mail, meta, _ = self.fixture(Path(temporary), domain='other.example')
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertFalse(module.recover_retired_key(mail, 'customer.example', meta, journal))
            mail.save.assert_not_called()

    def test_existing_registration_is_not_overwritten(self):
        with tempfile.TemporaryDirectory() as temporary:
            key_root, _, journal, mail, meta, _ = self.fixture(Path(temporary))
            meta['key_hash'] = 'existing-hash'
            with patch.object(module, 'KEY_ROOT', key_root):
                self.assertFalse(module.recover_retired_key(mail, 'customer.example', meta, journal))
            self.assertEqual('existing-hash', meta['key_hash'])
            mail.save.assert_not_called()


if __name__ == '__main__':
    unittest.main()
