"""Evaluate enabled/disabled key wiring and least-privilege contracts offline."""
import copy
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
ACCOUNT = '123456789012'
KEY_ID = '11111111-2222-3333-4444-555555555555'
IMAGE = ACCOUNT + '.dkr.ecr.af-south-1.amazonaws.com/furaia@sha256:' + 'a' * 64


def resolve(template, enabled, overrides=None):
    """Evaluate the intrinsics used by this batch, including AWS::NoValue pruning."""
    parameters = {k: v.get('Default', 'fixture-' + k) for k, v in template['Parameters'].items()}
    parameters.update({'ExpectedAccountId': ACCOUNT, 'AWS::AccountId': ACCOUNT,
                       'AWS::Region': 'af-south-1', 'AWS::Partition': 'aws',
                       'StaffKeysEnabled': str(enabled).lower(), 'StaffKeyReadsEnabled': str(enabled).lower(),
                       'StaffPoolId': 'af-south-1_TestPool', 'StaffKeyKmsKeyId': KEY_ID,
                       'StaffKeyReaderRoleName': 'fixture-api-role', 'ImageUri': IMAGE,
                       'ApiTaskRole': 'fixture-api-role', 'ApiStaffKeyReadPolicy': 'fixture-policy-arn'})
    parameters.update(overrides or {})
    absent = object()

    def evaluate(value):
        if isinstance(value, list):
            result = [evaluate(v) for v in value]
            return [v for v in result if v is not absent]
        if not isinstance(value, dict):
            return value
        if list(value) == ['Ref']:
            return absent if value['Ref'] == 'AWS::NoValue' else parameters.get(value['Ref'], 'fixture-' + value['Ref'])
        if list(value) == ['Fn::Equals']:
            a, b = evaluate(value['Fn::Equals'])
            return a == b
        if list(value) == ['Fn::Not']:
            return not evaluate(value['Fn::Not'][0])
        if list(value) == ['Fn::If']:
            name, yes, no = value['Fn::If']
            return evaluate(yes if evaluate(template['Conditions'][name]) else no)
        if list(value) == ['Fn::Sub']:
            return re.sub(r'\$\{([^}]+)\}', lambda m: str(parameters.get(m[1], 'fixture-' + m[1])), value['Fn::Sub'])
        if list(value) == ['Fn::GetAtt']:
            return 'fixture-' + '.'.join(value['Fn::GetAtt'])
        result = {}
        for key, entry in value.items():
            evaluated = evaluate(entry)
            if evaluated is not absent:
                result[key] = evaluated
        return result

    resources = {}
    for name, value in template['Resources'].items():
        if 'Condition' not in value or evaluate(template['Conditions'][value['Condition']]):
            resources[name] = evaluate(value)
    return resources, evaluate


class StaffKeyWiringContracts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.workloads = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
        cls.foundation = json.loads((ROOT / 'infrastructure/cloudformation/staging-foundation.json').read_text())

    def test_disabled_has_no_receiver_volume_dependency_or_reader_grant(self):
        resources, _ = resolve(self.workloads, False)
        task = resources['ApiTask']['Properties']
        self.assertEqual(1, len(task['ContainerDefinitions']))
        self.assertNotIn('Volumes', task)
        self.assertNotIn('MountPoints', task['ContainerDefinitions'][0])
        self.assertNotIn('DependsOn', task['ContainerDefinitions'][0])
        self.assertNotIn('ApiStaffKeyReadPolicy', resources)
        self.assertNotIn('ManagedPolicyArns', resources['ApiTaskRole']['Properties'])
        self.assertEqual('false', self.workloads['Parameters']['StaffKeysEnabled']['Default'])
        self.assertEqual('false', self.foundation['Parameters']['StaffKeyReadsEnabled']['Default'])
        foundation, _ = resolve(self.foundation, False)
        statements = foundation['S3Endpoint']['Properties']['PolicyDocument']['Statement']
        self.assertEqual(1, len(statements))
        self.assertIn('starport-layer-bucket', statements[0]['Resource'])

    def test_enabled_api_waits_for_essential_healthy_receiver_and_has_only_readonly_mount(self):
        resources, _ = resolve(self.workloads, True)
        task = resources['ApiTask']['Properties']
        self.assertEqual([{'Name': 'staff-keys'}], task['Volumes'])
        api, receiver = task['ContainerDefinitions']
        self.assertEqual(2, len(task['ContainerDefinitions']))
        self.assertEqual([{'ContainerName': 'staff-key-receiver', 'Condition': 'HEALTHY'}], api['DependsOn'])
        self.assertEqual(120, receiver['StartTimeout'])
        self.assertEqual([{'SourceVolume': 'staff-keys', 'ContainerPath': '/var/run/furaia-staff-keys', 'ReadOnly': True}], api['MountPoints'])
        self.assertEqual(False, receiver['MountPoints'][0]['ReadOnly'])
        self.assertEqual(api['MountPoints'][0]['SourceVolume'], receiver['MountPoints'][0]['SourceVolume'])
        self.assertEqual(api['MountPoints'][0]['ContainerPath'], receiver['MountPoints'][0]['ContainerPath'])
        self.assertTrue(receiver['Essential'])
        self.assertEqual('1000:1000', receiver['User'])
        self.assertEqual(['staff-keys'], receiver['Command'])
        self.assertEqual(30, receiver['StopTimeout'])
        self.assertTrue(receiver['LinuxParameters']['InitProcessEnabled'])
        self.assertEqual(['CMD', 'php', '/var/www/html/infrastructure/container/staff-keys-health.php'], receiver['HealthCheck']['Command'])
        self.assertEqual(60, receiver['HealthCheck']['StartPeriod'])
        self.assertEqual(30, receiver['HealthCheck']['Interval'])
        self.assertEqual('staff-keys', receiver['LogConfiguration']['Options']['awslogs-stream-prefix'])
        self.assertEqual('blocking', receiver['LogConfiguration']['Options']['mode'])
        self.assertNotIn('PortMappings', receiver)
        self.assertNotIn('Secrets', receiver)
        self.assertEqual(api['Image'], receiver['Image'])

    def test_enabled_preflight_inputs_are_exact_and_http_session_gate_stay_disabled(self):
        resources, _ = resolve(self.workloads, True)
        api, receiver = resources['ApiTask']['Properties']['ContainerDefinitions']
        api_env = {x['Name']: x['Value'] for x in api['Environment']}
        env = {x['Name']: x['Value'] for x in receiver['Environment']}
        self.assertEqual('staging', env['APP_ENV'])
        self.assertEqual('false', env['APP_DEBUG'])
        self.assertEqual('af-south-1', env['AWS_REGION'])
        self.assertEqual(ACCOUNT, env['STAFF_COGNITO_KEY_BUCKET_OWNER'])
        self.assertEqual('furaia-staff-keys-' + ACCOUNT + '-af-south-1', env['STAFF_COGNITO_KEY_BUCKET'])
        self.assertEqual('true', env['STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED'])
        self.assertEqual('false', api_env['STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED'])
        for container_env in [env, api_env]:
            self.assertEqual('false', container_env['STAFF_AUTH_ENABLED'])
            self.assertEqual('false', container_env['STAFF_COGNITO_SESSION_CHECK_ENABLED'])
            self.assertEqual('3600', container_env['STAFF_COGNITO_JWKS_MAX_AGE_SECONDS'])
            self.assertEqual('https://cognito-idp.af-south-1.amazonaws.com/af-south-1_TestPool', container_env['STAFF_COGNITO_ISSUER'])
            self.assertEqual('/var/run/furaia-staff-keys/cognito-jwks.json', container_env['STAFF_COGNITO_JWKS_BUNDLE_PATH'])
        self.assertFalse({'APP_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD', 'RAIL_FAKE_KEY_K1', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'DB_URL', 'REDIS_URL'} & set(env))
        self.assertEqual('90', api_env['GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS'])

    def test_shared_task_role_grants_only_exact_get_and_s3_context_decrypt(self):
        resources, _ = resolve(self.workloads, True)
        self.assertEqual(['fixture-policy-arn'], resources['ApiTaskRole']['Properties']['ManagedPolicyArns'])
        policy = resources['ApiStaffKeyReadPolicy']['Properties']
        self.assertNotIn('Roles', policy)
        statements = policy['PolicyDocument']['Statement']
        self.assertEqual(2, len(statements))
        object_arn = 'arn:aws:s3:::furaia-staff-keys-' + ACCOUNT + '-af-south-1/staff/cognito-jwks.json'
        self.assertEqual({'Effect': 'Allow', 'Action': ['s3:GetObject'], 'Resource': object_arn}, statements[0])
        self.assertEqual(['kms:Decrypt'], statements[1]['Action'])
        self.assertEqual('arn:aws:kms:af-south-1:' + ACCOUNT + ':key/' + KEY_ID, statements[1]['Resource'])
        self.assertEqual({'StringEquals': {'kms:ViaService': 's3.af-south-1.amazonaws.com', 'kms:EncryptionContext:aws:s3:arn': object_arn}}, statements[1]['Condition'])
        self.assertNotIn('*', json.dumps(statements))
        self.assertNotIn('PutObject', json.dumps(statements))
        self.assertEqual({'Fn::GetAtt': ['ApiTaskRole', 'Arn']}, self.workloads['Resources']['ApiTask']['Properties']['TaskRoleArn'])

    def test_endpoint_allows_exact_role_and_object_and_preserves_ecr_downloads(self):
        resources, _ = resolve(self.foundation, True)
        statements = resources['S3Endpoint']['Properties']['PolicyDocument']['Statement']
        self.assertEqual(2, len(statements))
        self.assertIn('starport-layer-bucket', statements[0]['Resource'])
        self.assertEqual(['s3:GetObject'], statements[1]['Action'])
        self.assertEqual('*', statements[1]['Principal'])
        self.assertEqual('arn:aws:s3:::furaia-staff-keys-' + ACCOUNT + '-af-south-1/staff/cognito-jwks.json', statements[1]['Resource'])
        self.assertEqual({'ArnEquals': {'aws:PrincipalArn': 'arn:aws:iam::' + ACCOUNT + ':role/fixture-api-role'}}, statements[1]['Condition'])
        self.assertEqual(['AppARoutes', 'AppBRoutes'], [x['Ref'] for x in self.foundation['Resources']['S3Endpoint']['Properties']['RouteTableIds']])

    def test_other_workloads_execution_roles_counts_and_routes_do_not_gain_key_access(self):
        disabled, _ = resolve(self.workloads, False)
        enabled, _ = resolve(self.workloads, True)
        for name in ['Worker', 'Refresher', 'Migration', 'Bootstrap']:
            for suffix in ['Task', 'TaskRole', 'ExecutionRole']:
                self.assertEqual(disabled[name + suffix], enabled[name + suffix])
        for name in ['Api', 'Worker', 'Refresher']:
            self.assertEqual(0, self.workloads['Parameters'][name + 'Count']['Default'])
            self.assertEqual('DISABLED', enabled[name + 'Service']['Properties']['NetworkConfiguration']['AwsvpcConfiguration']['AssignPublicIp'])
        self.assertEqual(disabled['ApiExecutionRole'], enabled['ApiExecutionRole'])
        self.assertNotIn('sns:Publish', json.dumps(enabled))
        self.assertNotIn('s3:PutObject', json.dumps(enabled))
        self.assertFalse(any(r['Type'] in ['AWS::EC2::InternetGateway', 'AWS::EC2::NatGateway', 'AWS::EC2::Route'] for r in self.foundation['Resources'].values()))

    def test_required_inputs_have_guarded_patterns_and_enablement_rules(self):
        self.assertEqual('', self.workloads['Parameters']['StaffPoolId']['Default'])
        self.assertEqual('', self.workloads['Parameters']['StaffKeyKmsKeyId']['Default'])
        self.assertEqual('', self.foundation['Parameters']['StaffKeyReaderRoleName']['Default'])
        patterns = self.workloads['Parameters']
        for good in ['', 'af-south-1_TestPool']:
            self.assertIsNotNone(re.fullmatch(patterns['StaffPoolId']['AllowedPattern'], good))
        for bad in ['eu-west-1_Pool', 'af-south-1_bad/path', 'af-south-1_*']:
            self.assertIsNone(re.fullmatch(patterns['StaffPoolId']['AllowedPattern'], bad))
        self.assertIsNotNone(re.fullmatch(patterns['StaffKeyKmsKeyId']['AllowedPattern'], KEY_ID))
        self.assertIsNone(re.fullmatch(patterns['StaffKeyKmsKeyId']['AllowedPattern'], 'alias/key'))
        assertions = self.workloads['Rules']['StaffKeyInputs']['Assertions']
        self.assertEqual({'StaffPoolId', 'StaffKeyKmsKeyId'}, {x['Assert']['Fn::Not'][0]['Fn::Equals'][0]['Ref'] for x in assertions})
        self.assertIn('StaffKeyReaderInput', self.foundation['Rules'])
        _, evaluate = resolve(self.workloads, True)
        for assertion in assertions:
            self.assertTrue(evaluate(assertion['Assert']))
        for name in ['StaffPoolId', 'StaffKeyKmsKeyId']:
            _, missing = resolve(self.workloads, True, {name: ''})
            self.assertFalse(all(missing(x['Assert']) for x in assertions))
            self.assertTrue(missing(self.workloads['Rules']['StaffKeyInputs']['RuleCondition']))
        _, disabled = resolve(self.workloads, False, {'StaffPoolId': '', 'StaffKeyKmsKeyId': ''})
        self.assertFalse(disabled(self.workloads['Rules']['StaffKeyInputs']['RuleCondition']))
        _, missing_role = resolve(self.foundation, True, {'StaffKeyReaderRoleName': ''})
        self.assertFalse(missing_role(self.foundation['Rules']['StaffKeyReaderInput']['Assertions'][0]['Assert']))
        role_pattern = self.foundation['Parameters']['StaffKeyReaderRoleName']['AllowedPattern']
        for invalid in ['role/with-path', '*', 'a' * 65, 'arn:aws:iam::999999999999:role/other']:
            self.assertIsNone(re.fullmatch(role_pattern, invalid))


class WorkloadKeyParameterTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.root = Path(self.directory.name)
        template = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
        self.foundation_values = [{'OutputKey': k, 'OutputValue': 'fixture-' + k}
                                  for k, v in template['Parameters'].items()
                                  if 'Default' not in v and k not in ['ExpectedAccountId', 'ImageUri']]
        self.foundation = self.root / 'foundation.json'
        self.foundation.write_text(json.dumps(self.foundation_values))
        bucket = 'furaia-staff-keys-' + ACCOUNT + '-af-south-1'
        self.publisher_values = {
            'KeyBucketName': bucket, 'KeyObjectArn': 'arn:aws:s3:::' + bucket + '/staff/cognito-jwks.json',
            'KeyEncryptionArn': 'arn:aws:kms:af-south-1:' + ACCOUNT + ':key/' + KEY_ID,
            'StaffIssuer': 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_TestPool',
        }
        self.publisher = self.root / 'publisher.json'
        self.output = self.root / 'parameters.json'
        self.write_publisher()

    def write_publisher(self):
        self.publisher.write_text(json.dumps([{'OutputKey': k, 'OutputValue': v} for k, v in self.publisher_values.items()]))

    def run_cli(self, publisher=True, account=ACCOUNT, image=IMAGE):
        command = [sys.executable, str(ROOT / 'infrastructure/prepare_workload_parameters.py'),
                   '--foundation-outputs', str(self.foundation), '--account-id', account,
                   '--image-uri', image, '--output', str(self.output)]
        if publisher:
            command += ['--staff-key-outputs', str(self.publisher)]
        return subprocess.run(command, text=True, capture_output=True, timeout=5)

    def test_prepares_exact_publisher_inputs_but_never_activates_and_refuses_overwrite(self):
        self.assertEqual(0, self.run_cli().returncode)
        values = {x['ParameterKey']: x['ParameterValue'] for x in json.loads(self.output.read_text())}
        self.assertEqual('af-south-1_TestPool', values['StaffPoolId'])
        self.assertEqual(KEY_ID, values['StaffKeyKmsKeyId'])
        self.assertEqual('false', values['StaffKeysEnabled'])
        self.assertEqual('pending', values['RuntimeAcceptance'])
        for name in ['ApiCount', 'WorkerCount', 'RefresherCount']:
            self.assertEqual('0', values[name])
        old = self.output.read_bytes()
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertEqual(old, self.output.read_bytes())

    def test_foundation_only_remains_compatible_with_empty_disabled_key_inputs(self):
        self.assertEqual(0, self.run_cli(publisher=False).returncode)
        values = {x['ParameterKey']: x['ParameterValue'] for x in json.loads(self.output.read_text())}
        self.assertEqual('', values['StaffPoolId'])
        self.assertEqual('', values['StaffKeyKmsKeyId'])
        self.assertEqual('false', values['StaffKeysEnabled'])

    def test_foundation_export_cannot_inject_activation_or_override_reviewed_publisher_inputs(self):
        extra = {'StaffKeysEnabled': 'true', 'ApiCount': '4', 'WorkerCount': '4', 'RefresherCount': '4',
                 'RuntimeAcceptance': 'verified', 'StaffPoolId': 'af-south-1_Wrong', 'StaffKeyKmsKeyId': 'other'}
        self.foundation.write_text(json.dumps(self.foundation_values + [{'OutputKey': k, 'OutputValue': v} for k, v in extra.items()]))
        self.assertEqual(0, self.run_cli().returncode)
        values = {x['ParameterKey']: x['ParameterValue'] for x in json.loads(self.output.read_text())}
        self.assertEqual('false', values['StaffKeysEnabled'])
        self.assertEqual('pending', values['RuntimeAcceptance'])
        self.assertEqual('0', values['ApiCount'])
        self.assertEqual('af-south-1_TestPool', values['StaffPoolId'])
        self.assertEqual(KEY_ID, values['StaffKeyKmsKeyId'])

    def test_wrong_owner_region_issuer_key_or_object_never_creates_parameters(self):
        cases = [
            ('KeyBucketName', 'other-bucket'), ('KeyObjectArn', self.publisher_values['KeyObjectArn'] + '/other'),
            ('KeyEncryptionArn', self.publisher_values['KeyEncryptionArn'].replace(ACCOUNT, '999999999999')),
            ('KeyEncryptionArn', self.publisher_values['KeyEncryptionArn'].replace('af-south-1', 'eu-west-1')),
            ('KeyEncryptionArn', 'arn:aws:kms:af-south-1:' + ACCOUNT + ':alias/key'),
            ('StaffIssuer', 'https://wrong.example.test/af-south-1_TestPool'),
        ]
        original = copy.deepcopy(self.publisher_values)
        for name, value in cases:
            with self.subTest(name=name, value=value):
                self.publisher_values = {**original, name: value}
                self.write_publisher()
                self.assertNotEqual(0, self.run_cli().returncode)
                self.assertFalse(self.output.exists())

    def test_wrapped_exports_match_account_region_and_have_exactly_one_stack(self):
        wrapped = {'Stacks': [{'StackId': 'arn:aws:cloudformation:af-south-1:' + ACCOUNT + ':stack/foundation/id', 'Outputs': self.foundation_values}]}
        self.foundation.write_text(json.dumps(wrapped))
        self.assertEqual(0, self.run_cli().returncode)
        self.output.unlink()
        wrapped['Stacks'][0]['StackId'] = 'arn:aws:cloudformation:eu-west-1:' + ACCOUNT + ':stack/foundation/id'
        self.foundation.write_text(json.dumps(wrapped))
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())
        self.foundation.write_text(json.dumps({'Stacks': []}))
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())

    def test_duplicate_malformed_account_or_image_inputs_are_rejected(self):
        self.foundation.write_text(json.dumps(self.foundation_values + [self.foundation_values[0]]))
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())
        self.foundation.write_text(json.dumps(self.foundation_values))
        for account, image in [('123', IMAGE), (ACCOUNT, IMAGE.replace(ACCOUNT, '999999999999')), (ACCOUNT, IMAGE.replace('af-south-1', 'eu-west-1'))]:
            self.assertNotEqual(0, self.run_cli(account=account, image=image).returncode)
            self.assertFalse(self.output.exists())
        self.publisher.write_text('{')
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())


if __name__ == '__main__':
    unittest.main()
