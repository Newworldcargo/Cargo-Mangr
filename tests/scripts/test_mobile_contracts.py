import contextlib
import io
from pathlib import Path
import runpy
import unittest
from unittest.mock import patch
import subprocess

check = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/check-mobile-contracts.py'))['check']


class MobileHeadsTest(unittest.TestCase):
    @patch('subprocess.run')
    def test_git_checks_exact_branch_without_prompts(self, run):
        lookup = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/check-mobile-contracts.py'))['git_head']
        client = dict(repo='example/driver', branch='feature/mobile-staging-api')
        run.return_value.stdout = 'a'*40 + '\trefs/heads/feature/mobile-staging-api\n'
        self.assertEqual(lookup(client), 'a'*40)
        self.assertEqual(run.call_args.kwargs['env']['GIT_TERMINAL_PROMPT'], '0')
        run.return_value.stdout = 'a'*40 + '\trefs/heads/main\n'
        with self.assertRaises(ValueError):
            lookup(client)
        run.side_effect = subprocess.TimeoutExpired('git', 30)
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(check(dict.fromkeys(('customer','driver','agent'), client),
                                   lambda _, item: lookup(item)), 2)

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
