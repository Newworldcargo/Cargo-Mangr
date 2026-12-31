import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import os

spec = importlib.util.spec_from_file_location('trial', Path(__file__).resolve().parents[2] / 'scripts/staging-lipila.py')
trial = importlib.util.module_from_spec(spec)
spec.loader.exec_module(trial)


class CollectionSetup(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        trial.APP = Path(directory.name)
        trial.ENV = trial.APP / '.env'
        self.original = b'APP_ENV=staging\nLIPILA_ENABLED=false\n'
        trial.write_env(self.original)

    def invoke(self, action, states):
        with patch.object(trial, 'probe', side_effect=states), patch('sys.argv', ['trial', action]), \
                patch('pwd.getpwnam') as user, patch('sys.stdin.isatty', return_value=True), \
                patch('getpass.getpass', side_effect=['lsk_' + 'X'*32, 'A'*43 + '=']):
            user.return_value.pw_uid = os.geteuid()
            trial.main()

    def test_isolated_settings_and_pause(self):
        self.invoke('enable', ['inactive', 'enabled'])
        self.assertEqual(trial.ENV.stat().st_mode & 0o777, 0o600)
        self.assertTrue(trial.ENV.read_bytes().startswith(self.original))
        self.assertIn("NWC_LIPILA_LIVE_ENABLED=true", trial.ENV.read_text())
        self.assertNotIn('\nLIPILA_SECRET_KEY=', trial.ENV.read_text())
        with self.assertRaises(ValueError):
            self.invoke('enable', ['enabled'])
        self.invoke('pause', ['enabled', 'paused'])
        self.assertIn("NWC_LIPILA_LIVE_ENABLED=false", trial.ENV.read_text())

        self.invoke('rotate', ['paused', 'paused'])
        self.invoke('resume', ['paused', 'enabled'])
        self.assertEqual(self.original.count(b'NWC_LIPILA_LIVE_ENABLED='), 0)
        self.assertEqual(trial.ENV.read_bytes().count(b'NWC_LIPILA_LIVE_ENABLED='), 1)

    def test_rollback(self):
        with self.assertRaises(ValueError):
            self.invoke('enable', ['inactive', 'inactive'])
        self.assertEqual(self.original, trial.ENV.read_bytes())


if __name__ == '__main__':
    unittest.main()
