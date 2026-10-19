"""Offline report behavior and secret-free, disabled preparation boundaries."""
import contextlib
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import staging_preflight as preflight


class StagingPreflightTest(unittest.TestCase):
    def test_inventory_reports_all_actual_templates_and_missing_inputs_without_authorizing(self):
        result = preflight.review('123456789012', {})
        self.assertFalse(result['offline_inputs_complete'])
        self.assertFalse(result['deployment_authorized'])
        self.assertFalse(result['aws_state_verified'])
        self.assertEqual(len(result['stacks']), 6)
        self.assertTrue(all(s['missing_parameters'] for s in result['stacks']))
        self.assertTrue(all(e['status'] == 'pending' for e in result['evidence']))
        self.assertTrue(all(len(s['source_sha256']) == 64 for s in result['stacks']))

    def test_resolved_input_digest_changes_without_echoing_parameter_values(self):
        first = preflight.review('123456789012', {})
        second = preflight.review('123456789012', {'foundation': {'DbEngineVersion': '17.99'}})
        self.assertNotEqual(first['stacks'][0]['resolved_inputs_sha256'], second['stacks'][0]['resolved_inputs_sha256'])
        self.assertEqual(first['stacks'][0]['source_sha256'], second['stacks'][0]['source_sha256'])
        self.assertNotIn('17.99', json.dumps(second))

    def test_active_counts_flags_and_attestations_are_all_rejected(self):
        cases = [('workloads', 'ApiCount', '1'), ('workloads', 'WorkerCount', '1'),
                 ('workloads', 'RefresherCount', '2'), ('workloads', 'RuntimeAcceptance', 'verified'),
                 ('workloads', 'StaffKeysEnabled', 'true'), ('foundation', 'ReviewerHttpsEnabled', 'true'),
                 ('appconfig-approval', 'ExecutionEnabled', 'true'),
                 ('appconfig-approval', 'IdentitySeparationAcceptance', 'verified'),
                 ('staff-key-publisher', 'PublisherEnabled', 'true'),
                 ('staff-session-broker', 'SessionBrokerEnabled', 'true')]
        for stack, key, value in cases:
            with self.subTest(key=key):
                result = preflight.review('123456789012', {stack: {key: value}})
                self.assertTrue(any(key in issue for issue in result['issues']))

    def test_subnets_must_be_canonical_disjoint_and_inside_vpc(self):
        for value in ('10.42.20.0/24', '10.43.10.0/24', '10.42.10.1/24', '::/64', '10.42.0.0/16'):
            with self.subTest(value=value):
                result = preflight.review('123456789012', {'foundation': {'AppSubnetACidr': value}})
                self.assertIn('foundation:subnet-layout', result['issues'])

    def test_zones_are_two_distinct_in_region_but_not_claimed_available(self):
        for value in ('af-south-1a,af-south-1a', 'us-east-1a,us-east-1b', 'af-south-1a'):
            result = preflight.review('123456789012', {'foundation': {'AvailabilityZones': value}})
            self.assertIn('foundation:two-distinct-region-zones', result['issues'])
        result = preflight.review('123456789012', {'foundation': {'AvailabilityZones': 'af-south-1a,af-south-1b'}})
        self.assertFalse(result['aws_state_verified'])
        self.assertNotIn('foundation:two-distinct-region-zones', result['issues'])

    def test_account_arn_image_and_cross_stack_mismatch(self):
        result = preflight.review('123456789012', {
            'workloads': {'ExpectedAccountId': '999999999999', 'ImageUri': '123456789012.dkr.ecr.af-south-1.amazonaws.com/furaia:latest',
                          'KeyArn': 'arn:aws:kms:us-east-1:999999999999:key/abc', 'StaffPoolId': 'af-south-1_one'},
            'staff-session-broker': {'StaffPoolId': 'af-south-1_two'},
        })
        for issue in ('workloads:account-mismatch', 'workloads:image-scope-or-digest', 'workloads:KeyArn:arn-scope', 'cross-stack:StaffPoolId:mismatch'):
            self.assertIn(issue, result['issues'])

    def test_same_author_checker_role_is_not_independent(self):
        role = 'aws-reserved/sso.amazonaws.com/eu-west-1/AWSReservedSSO_Test_0123456789abcdef'
        result = preflight.review('123456789012', {'appconfig-approval': {'AuthorSsoRolePath': role, 'CheckerSsoRolePath': role}})
        self.assertIn('appconfig-approval:same-role', result['issues'])

    def test_unknown_account_template_or_secret_parameter_fails(self):
        for account, values in [('bad', {}), ('123456789012', {'unknown': {}}), ('123456789012', {'foundation': {'Password': 'never-print-me'}})]:
            with self.assertRaises(ValueError):
                preflight.review(account, values)

    def test_parameter_reader_refuses_duplicates_previous_values_and_untyped_rows(self):
        rows = ['[{"ParameterKey":"x","ParameterValue":"1"},{"ParameterKey":"x","ParameterValue":"2"}]',
                '[{"ParameterKey":"x","UsePreviousValue":true}]',
                '[{"ParameterKey":"x","ParameterValue":1}]',
                '[{"ParameterKey":"x","ParameterKey":"y","ParameterValue":"1"}]', '{}']
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'inputs.json'
            for raw in rows:
                path.write_text(raw)
                with self.assertRaises(ValueError):
                    preflight.read_parameters(path)
            path.write_text('[{"ParameterKey":"x","ParameterValue":"1"}]', encoding='utf-8-sig')
            self.assertEqual(preflight.read_parameters(path), {'x': '1'})
            path.write_bytes(b' ' * 131073)
            with self.assertRaises(ValueError):
                preflight.read_parameters(path)

    def test_cli_inventory_is_nonzero_writes_new_report_but_never_overwrites(self):
        with tempfile.TemporaryDirectory() as folder:
            output = Path(folder) / 'report.json'
            command = [sys.executable, str(preflight.ROOT / 'infrastructure/staging_preflight.py'), '--account-id', '123456789012', '--output', str(output)]
            first = subprocess.run(command, capture_output=True, text=True, timeout=5)
            self.assertEqual(first.returncode, 1)
            original = output.read_bytes()
            self.assertFalse(json.loads(original)['deployment_authorized'])
            second = subprocess.run(command, capture_output=True, text=True, timeout=5)
            self.assertEqual(second.returncode, 2)
            self.assertEqual(output.read_bytes(), original)

    def test_cli_never_echoes_sensitive_values_and_rejects_duplicate_selection(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'bad.json'
            path.write_text('[{"ParameterKey":"Password","ParameterValue":"never-print-me"}]')
            command = [sys.executable, str(preflight.ROOT / 'infrastructure/staging_preflight.py'), '--account-id', '123456789012', '--parameters', 'foundation=' + str(path)]
            result = subprocess.run(command, capture_output=True, text=True, timeout=5)
            self.assertEqual(result.returncode, 2)
            self.assertNotIn('never-print-me', result.stdout + result.stderr)
            with patch.object(sys, 'argv', ['preflight', '--account-id', '123456789012', '--parameters', 'foundation=' + str(path), '--parameters', 'foundation=' + str(path)]):
                with contextlib.redirect_stdout(io.StringIO()):
                    self.assertEqual(preflight.main(), 2)

    def test_complete_input_report_still_never_accepts_operational_evidence(self):
        # Synthetic templates isolate report state from actual cloud availability.
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            templates = root / 'infrastructure/cloudformation'
            templates.mkdir(parents=True)
            for name in preflight.TEMPLATES:
                definitions = {'ExpectedAccountId': {'Type': 'String'}}
                if name == 'foundation':
                    for key, value in {'VpcCidr': '10.0.0.0/16', 'AppSubnetACidr': '10.0.1.0/24', 'AppSubnetBCidr': '10.0.2.0/24', 'DataSubnetACidr': '10.0.3.0/24', 'DataSubnetBCidr': '10.0.4.0/24'}.items():
                        definitions[key] = {'Type': 'String', 'Default': value}
                (templates / ('staging-' + name + '.json')).write_text(json.dumps({'Parameters': definitions}))
            supplied = {name: {'ExpectedAccountId': '123456789012'} for name in preflight.TEMPLATES}
            result = preflight.review('123456789012', supplied, root)
            self.assertTrue(result['offline_inputs_complete'])
            self.assertFalse(result['deployment_authorized'])
            self.assertTrue(all(e['status'] == 'pending' for e in result['evidence']))
            definitions['Sensitive'] = {'Type': 'String', 'NoEcho': True}
            (templates / 'staging-workloads.json').write_text(json.dumps({'Parameters': definitions}))
            supplied['workloads']['Sensitive'] = 'never-print-me'
            with self.assertRaises(ValueError):
                preflight.review('123456789012', supplied, root)
