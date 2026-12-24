import importlib.util
from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch

specification = importlib.util.spec_from_file_location(
    'mail_manager_https_status_test',
    Path(__file__).resolve().parents[2] / 'server-agent/mail_manager.py',
)
mail_manager = importlib.util.module_from_spec(specification)
specification.loader.exec_module(mail_manager)


class MailHttpsStatusTest(unittest.TestCase):
    def test_https_endpoint_is_ready_when_curl_succeeds(self):
        with patch.object(mail_manager.subprocess, 'run') as run:
            self.assertTrue(mail_manager.https_ready('https://mail.example.test/'))
        self.assertEqual('/usr/bin/curl', run.call_args.args[0][0])
        self.assertTrue(run.call_args.kwargs['check'])

    def test_https_endpoint_is_unavailable_when_curl_fails(self):
        with patch.object(mail_manager.subprocess, 'run', side_effect=subprocess.CalledProcessError(22, 'curl')):
            self.assertFalse(mail_manager.https_ready('https://mail.example.test/'))

    def test_endpoint_must_be_a_safe_https_root_url(self):
        with patch.object(mail_manager.subprocess, 'run') as run:
            self.assertFalse(mail_manager.https_ready('http://mail.example.test/'))
            self.assertFalse(mail_manager.https_ready('https://mail.example.test/path'))
        run.assert_not_called()

    def test_sogo_root_path_is_supported(self):
        with patch.object(mail_manager.subprocess, 'run'):
            self.assertTrue(mail_manager.https_ready('https://sogo.example.test/SOGo/'))


if __name__ == '__main__':
    unittest.main()
