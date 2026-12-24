import importlib.util
from pathlib import Path
import unittest
from unittest.mock import Mock, patch

MODULE_PATH = Path(__file__).resolve().parents[2] / 'server-agent' / 'mail_manager.py'
loader = importlib.util.spec_from_file_location('mail_manager_sogo_alias_test', MODULE_PATH)
mail_manager = importlib.util.module_from_spec(loader)
loader.loader.exec_module(mail_manager)


class SogoMailAliasSetupTest(unittest.TestCase):
    def test_sogo_mail_alias_helper_uses_the_verified_alias_installer(self):
        common = Mock()
        with patch.object(mail_manager, 'load', return_value=common) as load:
            mail_manager.configure_sogo_mail_alias('admin@example.com')

        load.assert_called_once_with('asdig_sogo_mail_alias', mail_manager.ROOT / 'configure_sogo.py')
        common.main.assert_called_once_with(
            ['--apply', '--add-alias', '--webmail-host', 'mail.asdesk.web.id', '--certificate-email', 'admin@example.com'],
            queue_locked=True,
        )
