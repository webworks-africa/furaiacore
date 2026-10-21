"""Portable offline validation entry point (Python 3.10+). No AWS calls."""
from pathlib import Path
import hashlib
import json
import subprocess
import runpy
import sys

root = Path(__file__).resolve().parents[1]
provenance = json.loads((root / 'infrastructure/container/rds-ca-provenance.json').read_text())
actual = hashlib.sha256((root / 'infrastructure/container/rds-global-bundle.pem').read_bytes()).hexdigest()
if actual != provenance['sha256']:
    raise SystemExit('RDS CA bundle hash mismatch')
subprocess.run([sys.executable, '-c', 'from cfnlint.runner import main; main()', '-r', 'af-south-1', '-t', 'infrastructure/cloudformation/staging-foundation.json', 'infrastructure/cloudformation/staging-workloads.json', 'infrastructure/cloudformation/staging-staff-identity.json', 'infrastructure/cloudformation/staging-staff-key-publisher.json', 'infrastructure/cloudformation/staging-staff-session-broker.json', 'infrastructure/cloudformation/staging-appconfig-approval.json'], cwd=root, check=True, timeout=120)
# The child executes twelve lint commands, each with its own 120-second limit.
# A 120-second aggregate deadline incorrectly cuts off healthy Windows runs.
variant_limits = runpy.run_path(str(root / 'infrastructure/tests/lint_staff_key_variants.py'))
subprocess.run([sys.executable, 'infrastructure/tests/lint_staff_key_variants.py'], cwd=root, check=True,
               timeout=variant_limits['RUNNER_TIMEOUT_SECONDS'])
subprocess.run([sys.executable, '-m', 'unittest', 'discover', '-s', 'infrastructure/tests', '-p', 'test_*.py', '-v'], cwd=root, check=True, timeout=30)
print('Offline template validation, security contracts and CA hash passed. No resources created.')
