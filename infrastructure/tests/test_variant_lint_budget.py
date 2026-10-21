"""Offline orchestration regressions; no linter subprocesses, AWS calls or sleeps."""
from pathlib import Path
import runpy
import subprocess
import io
from contextlib import redirect_stdout
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
RUNNER = ROOT / 'infrastructure/tests/lint_staff_key_variants.py'


class VariantLintBudgetTests(unittest.TestCase):
    def test_all_twelve_variants_keep_individual_deadlines_and_parent_covers_them(self):
        variants = runpy.run_path(str(RUNNER))
        calls = []
        with redirect_stdout(io.StringIO()), patch('subprocess.run', side_effect=lambda *a, **kw: calls.append((a, kw))):
            variants['main']()
        self.assertEqual(12, len(calls))
        self.assertTrue(all(call[1]['check'] for call in calls))
        self.assertTrue(all(call[1]['timeout'] == 120 for call in calls))
        parent_calls = []
        with redirect_stdout(io.StringIO()), patch('subprocess.run', side_effect=lambda *a, **kw: parent_calls.append((a, kw))):
            runpy.run_path(str(ROOT / 'infrastructure/validate_staging.py'), run_name='__main__')
        child = [c for c in parent_calls if 'infrastructure/tests/lint_staff_key_variants.py' in c[0][0]]
        self.assertEqual(1, len(child))
        self.assertTrue(child[0][1]['check'])
        self.assertGreaterEqual(child[0][1]['timeout'], sum(c[1]['timeout'] for c in calls))
        self.assertLessEqual(child[0][1]['timeout'], 1500)

    def test_individual_lint_failure_and_timeout_remain_failures(self):
        variants = runpy.run_path(str(RUNNER))
        for error in [subprocess.CalledProcessError(1, ['lint']), subprocess.TimeoutExpired(['lint'], 120)]:
            with self.subTest(error=type(error).__name__):
                with redirect_stdout(io.StringIO()), patch('subprocess.run', side_effect=error) as lint:
                    with self.assertRaises(type(error)):
                        variants['main']()
                self.assertEqual(1, lint.call_count)


if __name__ == '__main__':
    unittest.main()
