import contextlib
import io
from pathlib import Path
import runpy
import unittest

check = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/check-mobile-contracts.py'))['check']


class MobileHeadsTest(unittest.TestCase):
    def test_heads(self):
        clients = {role: dict(repo='example/' + role, sha='a' * 40)
                   for role in ('customer', 'agent', 'driver')}
        heads = {role: client['sha'] for role, client in clients.items()}
        with contextlib.redirect_stdout(io.StringIO()) as output:
            self.assertEqual(check(clients, lambda role, _: heads[role]), 0)
            heads['driver'] = 'b' * 40
            self.assertEqual(check(clients, lambda role, _: heads[role]), 1)
            self.assertIn('example/driver/compare/', output.getvalue())
            del heads['agent']
            self.assertEqual(check(clients, lambda role, _: heads[role]), 2)
            self.assertEqual(check(clients, lambda role, _: None), 2)
            def unavailable(role, client):
                raise TimeoutError
            self.assertEqual(check(clients, unavailable), 2)


if __name__ == '__main__':
    unittest.main()
