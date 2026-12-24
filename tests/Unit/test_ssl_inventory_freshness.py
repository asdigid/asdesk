import datetime
import importlib.util
from pathlib import Path
import unittest

specification = importlib.util.spec_from_file_location(
    'server_settings_ssl_freshness_test',
    Path(__file__).resolve().parents[2] / 'server-agent/server_settings.py',
)
server_settings = importlib.util.module_from_spec(specification)
specification.loader.exec_module(server_settings)


class SslInventoryFreshnessTest(unittest.TestCase):
    def setUp(self):
        self.now = datetime.datetime(2026, 12, 22, 18, 0, tzinfo=datetime.timezone.utc)

    def test_missing_or_invalid_snapshot_is_due_for_refresh(self):
        self.assertTrue(server_settings.ssl_inventory_due(None, self.now))
        self.assertTrue(server_settings.ssl_inventory_due('not-a-timestamp', self.now))

    def test_snapshot_is_fresh_until_five_minutes(self):
        checked = (self.now - datetime.timedelta(seconds=299)).isoformat()
        self.assertFalse(server_settings.ssl_inventory_due(checked, self.now))

    def test_snapshot_is_due_at_five_minutes_and_if_clock_is_ahead(self):
        checked = (self.now - datetime.timedelta(seconds=300)).isoformat()
        future = (self.now + datetime.timedelta(seconds=1)).isoformat()
        self.assertTrue(server_settings.ssl_inventory_due(checked, self.now))
        self.assertTrue(server_settings.ssl_inventory_due(future, self.now))


if __name__ == '__main__':
    unittest.main()
