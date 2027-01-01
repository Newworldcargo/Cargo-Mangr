from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest

compare = runpy.run_path(str(Path(__file__).resolve().parents[2] / "scripts/check-release-drift.py"))["compare"]


class DriftTest(unittest.TestCase):
    def test_compares_commit_and_reports_changes_without_reading_env(self):
        with tempfile.TemporaryDirectory() as folder:
            base = Path(folder)
            repo, stage = base / "repo", base / "stage"
            for root in (repo, stage):
                (root / "app").mkdir(parents=True)
            for name, content in (("equal.php", "same"), ("changed.php", "old"), ("missing.php", "gone")):
                (repo / "app" / name).write_text(content)
            (repo / "composer.lock").write_text("lock")
            def git(*args):
                return subprocess.check_output(["git", "-C", str(repo), *args], stderr=subprocess.DEVNULL)
            git("init")
            git("add", ".")
            git("-c", "user.name=Test", "-c", "user.email=test@example.invalid", "commit", "-m", "fixture")
            # Dirty local bytes must not alter the candidate baseline.
            (repo / "app/equal.php").write_text("dirty")
            (stage / "app/equal.php").write_text("same")
            (stage / "app/changed.php").write_text("different")
            (stage / "app/extra.php").write_text("new")
            (stage / "composer.lock").write_text("lock")
            (stage / ".env").write_text("secret fixture")
            result = compare(repo, stage)
            self.assertEqual(result["tracked"], 4)
            self.assertEqual(result["changed"], ["app/changed.php"])
            self.assertEqual(result["missing"], ["app/missing.php"])
            self.assertEqual(result["stage_only"], ["app/extra.php"])
            self.assertNotIn("secret", str(result))
            (stage / "app/equal.php").unlink()
            (stage / "app/equal.php").symlink_to(repo / "app/equal.php")
            self.assertIn("app/equal.php", compare(repo, stage)["changed"])
