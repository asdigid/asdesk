import importlib.util
from pathlib import Path
from types import SimpleNamespace
import unittest
from unittest.mock import patch

AGENT_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'agent.py'
specification = importlib.util.spec_from_file_location('account_ssl_pending_agent', AGENT_PATH)
agent = importlib.util.module_from_spec(specification)
specification.loader.exec_module(agent)


class AccountSslPendingTest(unittest.TestCase):
    def test_dns_mismatch_is_explained_in_account_progress_message(self):
        account = SimpleNamespace(account_id=19, ssl_requested=True, domain='unpointed.example.test', username='sample')
        journal = {}
        with patch.object(agent, 'issue_ssl', side_effect=agent.Refused(
            'Domain A/AAAA records must point only to this server before SSL issuance.'
        )), patch.object(agent, 'save_state') as save_state, patch.object(agent, 'update') as update:
            agent.finish(account, {}, journal)

        self.assertEqual('ssl_pending', journal['stage'])
        save_state.assert_called_once_with(account.account_id, journal)
        message = update.call_args.args[3]
        self.assertIn('Public DNS for unpointed.example.test does not point only to this server', message)
        self.assertIn('SSL will retry automatically.', message)
        update.assert_called_once_with(account.account_id, 'ssl_pending', 'pending', message, True)
