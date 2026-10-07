"""Offline reviewer configuration/logging/CI contracts; no AWS calls."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

from test_staff_key_wiring import ROOT, ACCOUNT, KEY_ID
from test_reviewer_https import HOST, CERT, IDENTITY
sys.path.insert(0, str(ROOT / 'infrastructure'))
from prepare_reviewer_https_parameters import build_parameters


class ReviewerClientContracts(unittest.TestCase):
    def test_apache_logs_path_only_without_query_bearer_cookie_or_referrer(self):
        text = (ROOT / 'infrastructure/container/apache.conf').read_text()
        self.assertIn('LogFormat "%a %t %m %U %>s %b" furaia_safe', text)
        self.assertIn('CustomLog /proc/self/fd/1 furaia_safe', text)
        for forbidden in ['%r', '%q', '%{Authorization}', '%{Cookie}', '%{Referer}', 'CustomLog /proc/self/fd/1 combined']:
            self.assertNotIn(forbidden, text)

    def test_only_api_gets_disabled_reviewer_inputs_without_new_iam_or_activation(self):
        template = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
        params = template['Parameters']
        self.assertEqual('', params['ReviewerOrigin']['Default'])
        self.assertEqual('', params['StaffLoginBaseUrl']['Default'])
        for name in ['ApiCount', 'WorkerCount', 'RefresherCount']:
            self.assertEqual(0, params[name]['Default'])
        api = template['Resources']['ApiTask']['Properties']['ContainerDefinitions'][0]
        env = {row['Name']: row['Value'] for row in api['Environment']}
        self.assertEqual('false', env['STAFF_REVIEWER_ENABLED'])
        self.assertEqual('false', env['STAFF_AUTH_ENABLED'])
        self.assertEqual({'Ref': 'ReviewerOrigin'}, env['STAFF_REVIEWER_ORIGIN'])
        self.assertEqual({'Ref': 'StaffLoginBaseUrl'}, env['STAFF_REVIEWER_COGNITO_ORIGIN'])
        self.assertEqual('90', env['GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS'])
        for name, resource in template['Resources'].items():
            if resource['Type'] == 'AWS::ECS::TaskDefinition' and name != 'ApiTask':
                self.assertNotIn('STAFF_REVIEWER_ENABLED', json.dumps(resource))

    def test_canonical_callback_and_logout_are_required_for_client(self):
        self.assertTrue(build_parameters(ACCOUNT, HOST, CERT, IDENTITY))
        for patch in [{'StaffCallbackUrl': 'https://' + HOST + '/other'},
                      {'StaffLogoutUrl': 'https://' + HOST + '/other'},
                      {'StaffCallbackUrl': 'https://' + HOST + ':443/staff/callback'}]:
            with self.assertRaises(ValueError):
                build_parameters(ACCOUNT, HOST, CERT, dict(IDENTITY, **patch))

    def test_ci_runs_node_tests_on_all_pushes_and_keeps_real_redis_mandatory(self):
        workflow = (ROOT / '.github/workflows/ci.yml').read_text()
        self.assertIn('  push:\n', workflow)
        self.assertIn('actions/setup-node@v4', workflow)
        self.assertIn("node-version: '24'", workflow)
        self.assertIn('node --test tests/Reviewer/*.test.mjs', workflow)
        self.assertIn('redis:7-alpine', workflow)
        self.assertIn('php vendor/bin/phpunit --fail-on-skipped', workflow)
        self.assertIn('FAIL_ON_SKIPPED_IN_CI: 1', workflow)


class ReviewerClientParameterTests(unittest.TestCase):
    def run_helper(self, origin='', identity=None, with_keys=True):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            template = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
            outputs = [{'OutputKey': name, 'OutputValue': 'fixture-' + name} for name, definition in template['Parameters'].items() if 'Default' not in definition and name not in ['ExpectedAccountId', 'ImageUri']]
            outputs += [{'OutputKey': 'ReviewerOrigin', 'OutputValue': origin}, {'OutputKey': 'StaffLoginBaseUrl', 'OutputValue': 'https://evil.co.za'}, {'OutputKey': 'StaffClientId', 'OutputValue': 'injectedclient'}]
            foundation = directory / 'foundation.json'; foundation.write_text(json.dumps(outputs))
            output = directory / 'parameters.json'
            command = [sys.executable, str(ROOT / 'infrastructure/prepare_workload_parameters.py'), '--foundation-outputs', str(foundation), '--account-id', ACCOUNT, '--image-uri', ACCOUNT + '.dkr.ecr.af-south-1.amazonaws.com/furaia@sha256:' + 'a' * 64, '--output', str(output)]
            if with_keys:
                bucket = 'furaia-staff-keys-' + ACCOUNT + '-af-south-1'
                keys = {'KeyBucketName': bucket, 'KeyObjectArn': 'arn:aws:s3:::' + bucket + '/staff/cognito-jwks.json', 'StaffIssuer': 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_Pool', 'KeyEncryptionArn': 'arn:aws:kms:af-south-1:' + ACCOUNT + ':key/' + KEY_ID}
                path = directory / 'keys.json'; path.write_text(json.dumps([{'OutputKey': k, 'OutputValue': v} for k, v in keys.items()]))
                command += ['--staff-key-outputs', str(path)]
            if identity is not None:
                path = directory / 'identity.json'; path.write_text(json.dumps([{'OutputKey': k, 'OutputValue': v} for k, v in identity.items()]))
                command += ['--staff-identity-outputs', str(path)]
            result = subprocess.run(command, capture_output=True, timeout=10)
            data = json.loads(output.read_text()) if output.exists() else None
            return result, ({row['ParameterKey']: row['ParameterValue'] for row in data} if data else None)

    def identity(self):
        return {'StaffIssuer': 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_Pool', 'StaffLoginBaseUrl': 'https://furaia-staff.auth.af-south-1.amazoncognito.com', 'StaffClientId': 'client123'}

    def test_reviewed_identity_and_foundation_inputs_fill_exact_config_without_activation(self):
        identity = self.identity()
        result, values = self.run_helper('https://' + HOST, identity)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual('https://' + HOST, values['ReviewerOrigin'])
        self.assertEqual(identity['StaffLoginBaseUrl'], values['StaffLoginBaseUrl'])
        self.assertEqual(identity['StaffClientId'], values['StaffClientId'])
        for name in ['ApiCount', 'WorkerCount', 'RefresherCount']:
            self.assertEqual('0', values[name])
        self.assertEqual('false', values['StaffKeysEnabled'])
        self.assertEqual('false', values['StaffSessionBrokerEnabled'])

    def test_foundation_cannot_inject_identity_client_or_login_origin(self):
        result, values = self.run_helper()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual('', values['StaffLoginBaseUrl'])
        self.assertEqual('', values['StaffClientId'])

    def test_invalid_origin_identity_pool_client_domain_or_missing_keys_create_no_file(self):
        cases = [('http://' + HOST, self.identity(), True), ('https://' + HOST + ':443', self.identity(), True),
                 ('', dict(self.identity(), StaffIssuer='https://evil.co.za'), True),
                 ('', dict(self.identity(), StaffClientId='bad client'), True),
                 ('', dict(self.identity(), StaffLoginBaseUrl='https://evil.co.za'), True),
                 ('', self.identity(), False)]
        for origin, identity, keys in cases:
            result, values = self.run_helper(origin, identity, keys)
            self.assertNotEqual(0, result.returncode)
            self.assertIsNone(values)


if __name__ == '__main__':
    unittest.main()
