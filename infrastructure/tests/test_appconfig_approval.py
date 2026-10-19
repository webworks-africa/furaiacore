"""Offline workflow, permissions and immutable-candidate contracts. No AWS calls."""
from datetime import datetime, timedelta, timezone
import hashlib
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import types
import unittest
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'infrastructure'))
from automation import appconfig_approval as flow
from prepare_appconfig_approval_parameters import build_parameters
from prepare_appconfig_change import proposal

RAW = b'{"furaia.money_writes_enabled":false}'
SHA = hashlib.sha256(RAW).hexdigest()
ACCOUNT = '123456789012'
ROLE = 'arn:aws:iam::' + ACCOUNT + ':role/aws-reserved/sso.amazonaws.com/af-south-1/AWSReservedSSO_'
AUTHOR = ROLE + 'Author_0123456789abcdef'
CHECKER = ROLE + 'Checker_fedcba9876543210'
IDS = {'AppConfigApplicationId': 'app1234', 'AppConfigEnvironmentId': 'env1234', 'AppConfigProfileId': 'prf1234'}
EVENT = {'enabled': 'true', 'phase': 'inspect', 'application': 'app1234', 'environment': 'env1234', 'profile': 'prf1234',
         'strategy': 'str1234', 'version': '1', 'sha256': SHA, 'approval': 'pending', 'executionId': '11111111-1111-4111-8111-111111111111', 'documentName': 'furaia-flag-approve-false-123456789012-af-south-1', 'documentVersion': '1'}


class Api:
    def __init__(self, raw=RAW):
        self.raw = raw
        self.calls = []
        self.fields = {'ApplicationId': 'app1234', 'ConfigurationProfileId': 'prf1234', 'VersionNumber': 1, 'ContentType': 'application/json'}
        self.failure = None
        self.stream = None
        self.execution = {'Mode': 'Auto', 'AutomationExecutionId': EVENT['executionId'], 'DocumentName': EVENT['documentName'], 'DocumentVersion': '1', 'StepExecutions': [{'StepName': 'independentApproval', 'StepStatus': 'Success', 'ExecutionEndTime': datetime.now(timezone.utc)}]}

    def get_automation_execution(self, **kwargs):
        self.calls.append(('execution', kwargs))
        return {'AutomationExecution': self.execution}

    def add_tags_to_resource(self, **kwargs):
        self.calls.append(('tag', kwargs))

    def get_hosted_configuration_version(self, **kwargs):
        self.calls.append(('get', kwargs))
        if self.failure:
            raise self.failure
        self.stream = io.BytesIO(self.raw)
        return dict(self.fields, Content=self.stream)

    def start_deployment(self, **kwargs):
        self.calls.append(('start', kwargs))
        if self.failure:
            raise self.failure
        return {'DeploymentNumber': 7}


class Workflow(unittest.TestCase):
    def test_disabled_incomplete_or_invalid_event_never_constructs_sdk_or_reaches_approval(self):
        for change in [{'enabled': 'false'}, {'enabled': True}, {'version': 'latest'}, {'version': '01'}, {'version': 1},
                       {'sha256': 'invalid'}, {'application': '../app'}, {'phase': 'other'}, {'executionId': '*'},
                       {'phase': 'deploy', 'approval': 'pending'}, {'phase': 'deploy', 'approval': True}]:
            factory = Mock()
            with self.subTest(change=change), self.assertRaisesRegex(ValueError, 'failed closed'):
                flow.run(dict(EVENT, **change), factory)
            factory.assert_not_called()
        with self.assertRaises(ValueError):
            flow.run(dict(EVENT, Approvers=['attacker']), Mock())
        with self.assertRaises(ValueError):
            flow.handler({'enabled': 'false'}, None)

    def test_inspect_hashes_exact_bytes_tags_only_own_execution_and_does_not_publish(self):
        api = Api(); factory = Mock(return_value=api)
        self.assertEqual({'version': 1, 'sha256': SHA, 'money_writes_enabled': False}, flow.run(EVENT, factory))
        self.assertEqual([('execution', {'AutomationExecutionId': EVENT['executionId']}), ('tag', {'ResourceType': 'Automation', 'ResourceId': EVENT['executionId'], 'Tags': [{'Key': 'FuraiaAppConfigApproval', 'Value': 'false-v1'}]}),
                          ('get', {'ApplicationId': 'app1234', 'ConfigurationProfileId': 'prf1234', 'VersionNumber': 1})], api.calls)
        self.assertTrue(api.stream.closed)
        self.assertEqual(['ssm', 'appconfig'], [call.args[0] for call in factory.call_args_list])

    def test_approved_submission_reloads_exact_version_and_returns_submission_not_completion(self):
        api = Api(); event = dict(EVENT, phase='deploy', approval='Approved')
        self.assertEqual({'deployment_number': 7, 'status': 'submitted', 'sha256': SHA, 'version': 1}, flow.run(event, lambda _: api))
        self.assertEqual(['execution', 'get', 'start'], [call[0] for call in api.calls])
        self.assertEqual({'ApplicationId': 'app1234', 'EnvironmentId': 'env1234', 'DeploymentStrategyId': 'str1234', 'ConfigurationProfileId': 'prf1234',
                          'ConfigurationVersion': '1', 'Description': 'Furaia reviewed false-only staging configuration'}, api.calls[2][1])

    def test_changed_bytes_between_inspection_and_approval_never_publish(self):
        api = Api(); flow.run(EVENT, lambda _: api); api.raw = RAW + b'\n'
        with self.assertRaises(ValueError):
            flow.run(dict(EVENT, phase='deploy', approval='Approved'), lambda _: api)
        self.assertNotIn('start', [call[0] for call in api.calls])

    def test_interactive_nested_retargeted_or_mismatched_execution_never_reads_or_publishes_candidate(self):
        for change in [{'Mode': 'Interactive'}, {'Mode': None}, {'AutomationExecutionId': 'other'}, {'DocumentVersion': '2'}, {'DocumentName': 'other'},
                       {'ParentAutomationExecutionId': 'parent'}, {'TargetLocations': [{'Accounts': ['other']}]}, {'TargetMaps': [{'x': ['y']}]}, {'StepExecutionsTruncated': True},
                       {'StepExecutions': [{'OverriddenParameters': {'CandidateSha256': ['forged']}}]}]:
            api = Api(); api.execution.update(change)
            with self.subTest(change=change), self.assertRaises(ValueError):
                flow.run(dict(EVENT, phase='deploy', approval='Approved'), lambda _: api)
            self.assertEqual(['execution'], [call[0] for call in api.calls])

    def test_approval_input_alone_is_insufficient_without_fresh_successful_service_step(self):
        for changes in [{'StepStatus': 'Waiting'}, {'StepStatus': 'Failed'}, {'ExecutionEndTime': None},
                        {'ExecutionEndTime': datetime.now(timezone.utc) - timedelta(seconds=61)},
                        {'ExecutionEndTime': datetime.now(timezone.utc) + timedelta(seconds=60)},
                        {'ExecutionEndTime': datetime.now()}]:
            api = Api(); api.execution['StepExecutions'][0].update(changes)
            with self.subTest(changes=changes), self.assertRaises(ValueError):
                flow.run(dict(EVENT, phase='deploy', approval='Approved'), lambda _: api)
            self.assertNotIn('get', [call[0] for call in api.calls])
        api = Api(); api.execution['StepExecutions'] = []
        with self.assertRaises(ValueError):
            flow.run(dict(EVENT, phase='deploy', approval='Approved'), lambda _: api)

    def test_true_nonboolean_nested_extra_duplicate_nonfinite_or_oversized_content_denies(self):
        bad = [b'', b'[]', b'null', b'{', b'\xff', b'x' * 1025,
               b'{"furaia.money_writes_enabled":true}', b'{"furaia.money_writes_enabled":0}',
               b'{"furaia.money_writes_enabled":"false"}', b'{"furaia.money_writes_enabled":{}}',
               b'{"furaia.money_writes_enabled":false,"other":false}', b'{"furaia.money_writes_enabled":NaN}',
               b'{"furaia.money_writes_enabled":false,"furaia.money_writes_enabled":false}',
               b'{"furaia.money_writes_enabled":false,"furaia.money_writes_\\u0065nabled":false}']
        for raw in bad:
            api = Api(raw)
            with self.subTest(raw=raw), self.assertRaises(ValueError):
                flow.run(dict(EVENT, phase='deploy', approval='Approved', sha256=hashlib.sha256(raw).hexdigest()), lambda _: api)
            self.assertNotIn('start', [c[0] for c in api.calls])
            self.assertTrue(api.stream.closed)

    def test_wrong_metadata_version_and_content_type_cannot_publish(self):
        for field, value in [('ApplicationId', 'another'), ('ConfigurationProfileId', 'another'), ('VersionNumber', '1'), ('VersionNumber', 2), ('ContentType', 'text/plain')]:
            api = Api(); api.fields[field] = value
            with self.subTest(field=field, value=value), self.assertRaises(ValueError):
                flow.run(dict(EVENT, phase='deploy', approval='Approved'), lambda _: api)
            self.assertNotIn('start', [c[0] for c in api.calls])

    def test_read_or_ambiguous_start_failure_is_generic_without_retry_or_success(self):
        for during_start in [False, True]:
            api = Api()
            if during_start:
                def failing_start(**kwargs):
                    api.calls.append(('start', kwargs)); raise RuntimeError('SECRET SDK BODY')
                api.start_deployment = failing_start
            else:
                api.failure = RuntimeError('SECRET SDK BODY')
            with self.assertRaisesRegex(ValueError, '^AppConfig approval failed closed') as error:
                flow.run(dict(EVENT, phase='deploy', approval='Approved'), lambda _: api)
            self.assertNotIn('SECRET', str(error.exception))
            self.assertEqual(1, len([c for c in api.calls if c[0] == 'get']))
            self.assertEqual(int(during_start), len([c for c in api.calls if c[0] == 'start']))

    def test_real_handler_factory_uses_only_fixed_endpoints_timeouts_workload_credentials_and_no_retry(self):
        api = Api(); client = Mock(return_value=api); config = Mock(return_value='bounded')
        boto = types.ModuleType('boto3'); boto.client = client
        botocore = types.ModuleType('botocore'); botocore.__path__ = []
        module = types.ModuleType('botocore.config'); module.Config = config
        with patch.dict(sys.modules, {'boto3': boto, 'botocore': botocore, 'botocore.config': module}):
            self.assertEqual(SHA, flow.handler(EVENT, None)['sha256'])
        self.assertEqual(['ssm', 'appconfig'], [call.args[0] for call in client.call_args_list])
        for call in client.call_args_list:
            service = call.args[0]
            self.assertEqual({'region_name': 'af-south-1', 'endpoint_url': 'https://' + service + '.af-south-1.amazonaws.com', 'config': 'bounded'}, call.kwargs)
        for call in config.call_args_list:
            self.assertEqual({'connect_timeout': 2, 'read_timeout': 5, 'retries': {'total_max_attempts': 1, 'mode': 'standard'}, 'proxies': {}}, call.kwargs)


class InfrastructureContracts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.template = json.loads((ROOT / 'infrastructure/cloudformation/staging-appconfig-approval.json').read_text())

    def statements(self, role, enabled):
        if role == 'ExecutionRole':
            rows = self.template['Resources'][role]['Properties']['Policies'][0]['PolicyDocument']['Statement']
        else:
            rows = self.template['Resources'][role + 'Permissions']['Properties']['PolicyDocument']['Statement']
        return [r['Fn::If'][1 if enabled else 2] if 'Fn::If' in r else r for r in rows]

    def allows(self, role, action, enabled=True):
        import fnmatch
        rows = self.statements(role, enabled)
        matches = lambda row: any(fnmatch.fnmatchcase(action, pat) for pat in ([row['Action']] if isinstance(row['Action'], str) else row['Action']))
        return any(r['Effect'] == 'Allow' and matches(r) for r in rows) and not any(r['Effect'] == 'Deny' and matches(r) for r in rows)

    def test_default_disabled_roles_cannot_create_deploy_start_or_approve(self):
        self.assertEqual('false', self.template['Parameters']['ExecutionEnabled']['Default'])
        for gate in ['IdentitySeparationAcceptance', 'OperatorPermissionsAcceptance']:
            self.assertEqual('pending', self.template['Parameters'][gate]['Default'])
        self.assertIn('ActivationEvidence', self.template['Rules'])
        self.assertEqual(3, len(self.template['Conditions']['Enabled']['Fn::And']))
        for role, actions in [('AuthorRole', ['appconfig:CreateHostedConfigurationVersion', 'appconfig:StartDeployment', 'ssm:StartAutomationExecution']),
                              ('CheckerRole', ['ssm:SendAutomationSignal']), ('ExecutionRole', ['appconfig:GetHostedConfigurationVersion', 'appconfig:StartDeployment', 'ssm:AddTagsToResource'])]:
            for action in actions:
                self.assertFalse(self.allows(role, action, False), (role, action))

    def test_authors_cannot_self_approve_or_deploy_and_checkers_cannot_author_or_start(self):
        self.assertTrue(self.allows('AuthorRole', 'appconfig:CreateHostedConfigurationVersion'))
        self.assertTrue(self.allows('AuthorRole', 'ssm:StartAutomationExecution'))
        self.assertFalse(self.allows('AuthorRole', 'ssm:SendAutomationSignal'))
        self.assertFalse(self.allows('AuthorRole', 'appconfig:StartDeployment'))
        self.assertTrue(self.allows('CheckerRole', 'ssm:SendAutomationSignal'))
        for action in ['ssm:StartAutomationExecution', 'appconfig:CreateHostedConfigurationVersion', 'appconfig:StartDeployment']:
            self.assertFalse(self.allows('CheckerRole', action))
        # These are local policy contracts, not an AWS IAM simulator or proof of two distinct humans.

    def test_only_executor_can_submit_and_no_role_can_mutate_runbook_or_delete_candidate(self):
        self.assertTrue(self.allows('ExecutionRole', 'appconfig:StartDeployment'))
        for role in ['AuthorRole', 'CheckerRole', 'ExecutionRole']:
            for action in ['ssm:UpdateDocument', 'ssm:UpdateDocumentDefaultVersion', 'appconfig:DeleteHostedConfigurationVersion', 'appconfig:UpdateConfigurationProfile']:
                self.assertFalse(self.allows(role, action))

    def test_runbook_has_fixed_approval_between_identical_bounded_read_and_deploy_sources(self):
        doc = self.template['Resources']['ApprovalDocument']['Properties']['Content']
        self.assertEqual({'Fn::GetAtt': ['ExecutionRole', 'Arn']}, doc['assumeRole'])
        self.assertEqual({'ConfigurationVersion', 'CandidateSha256', 'ChangeId'}, set(doc['parameters']))
        inspect, approve, deploy = doc['mainSteps']
        self.assertEqual(['inspectCandidate', 'independentApproval', 'submitDeployment'], [r['name'] for r in doc['mainSteps']])
        self.assertEqual('aws:approve', approve['action'])
        self.assertEqual({'Fn::GetAtt': ['CheckerRole', 'Arn']}, approve['inputs']['Approvers'][0])
        self.assertEqual(1, approve['inputs']['MinRequiredApprovals'])
        self.assertNotIn('NotificationArn', approve['inputs'])
        self.assertEqual(900, approve['timeoutSeconds'])
        self.assertEqual('{{ independentApproval.ApprovalStatus }}', deploy['inputs']['InputPayload']['approval'])
        source = (ROOT / 'infrastructure/automation/appconfig_approval.py').read_text()
        for step in [inspect, deploy]:
            self.assertEqual(source, step['inputs']['Script'])
            self.assertEqual(30, step['timeoutSeconds']); self.assertEqual(1, step['maxAttempts']); self.assertEqual('Abort', step['onFailure'])
            payload = step['inputs']['InputPayload']
            self.assertEqual('{{ automation:EXECUTION_ID }}', payload['executionId'])
            self.assertEqual({'Fn::If': ['Enabled', 'true', 'false']}, payload['enabled'])
            for key, ref in [('application', 'AppConfigApplicationId'), ('environment', 'AppConfigEnvironmentId'), ('profile', 'AppConfigProfileId'), ('strategy', 'Strategy')]:
                self.assertEqual({'Ref': ref}, payload[key])

    def test_trust_is_separate_identity_center_roles_in_current_account_not_requester_input(self):
        for role, field in [('AuthorRole', 'AuthorSsoRolePath'), ('CheckerRole', 'CheckerSsoRolePath')]:
            trust = self.template['Resources'][role]['Properties']['AssumeRolePolicyDocument']['Statement'][0]
            self.assertEqual({'Fn::Sub': 'arn:${AWS::Partition}:iam::${AWS::AccountId}:root'}, trust['Principal']['AWS'])
            self.assertEqual({'Fn::Sub': 'arn:${AWS::Partition}:iam::${AWS::AccountId}:role/${' + field + '}'}, trust['Condition']['ArnEquals']['aws:PrincipalArn'])
        self.assertIn('SeparateIdentityRoles', self.template['Rules'])
        trust = self.template['Resources']['ExecutionRole']['Properties']['AssumeRolePolicyDocument']['Statement'][0]
        self.assertEqual({'Service': 'ssm.amazonaws.com'}, trust['Principal'])
        self.assertEqual({'Ref': 'AWS::AccountId'}, trust['Condition']['StringEquals']['aws:SourceAccount'])

    def test_reads_and_approval_are_tag_scoped_and_only_script_may_tag_executions(self):
        for role in ['AuthorRole', 'CheckerRole']:
            self.assertFalse(self.allows(role, 'ssm:AddTagsToResource'))
            rows = self.statements(role, True)
            for action in ['ssm:GetAutomationExecution'] + (['ssm:SendAutomationSignal'] if role == 'CheckerRole' else []):
                row = next(r for r in rows if r['Effect'] == 'Allow' and r['Action'] == action)
                self.assertEqual('false-v1', row['Condition']['StringEquals']['aws:ResourceTag/FuraiaAppConfigApproval'])
        start = next(r for r in self.statements('AuthorRole', True) if r['Effect'] == 'Allow' and r['Action'] == 'ssm:StartAutomationExecution')
        self.assertEqual({'Ref': 'ReviewedDocumentVersion'}, start['Condition']['StringEquals']['ssm:DocumentVersion'])
        self.assertEqual('true', start['Condition']['Null']['aws:TagKeys'])
        self.assertEqual(3, len(start['Resource']))

    def test_no_deployment_notifications_workloads_or_parent_sso_assignments_are_created(self):
        resources = self.template['Resources']
        self.assertNotIn('AWS::AppConfig::Deployment', [r['Type'] for r in resources.values()])
        self.assertTrue(all(r['Type'] in ['AWS::IAM::Role', 'AWS::IAM::ManagedPolicy', 'AWS::IAM::Policy', 'AWS::AppConfig::DeploymentStrategy', 'AWS::SSM::Document'] for r in resources.values()))
        for name in ['AuthorAccess', 'CheckerAccess']:
            self.assertNotIn('Roles', resources[name]['Properties'])
        self.assertNotIn('sns:', json.dumps(resources))


class ParametersAndProposals(unittest.TestCase):
    def test_reviewed_inputs_emit_disabled_only_and_ignore_injected_enablement(self):
        values = {r['ParameterKey']: r['ParameterValue'] for r in build_parameters(ACCOUNT, dict(IDS, ExecutionEnabled='true', IdentitySeparationAcceptance='verified', OperatorPermissionsAcceptance='verified'), AUTHOR, CHECKER)}
        self.assertEqual('false', values['ExecutionEnabled']); self.assertEqual('1', values['ReviewedDocumentVersion'])
        self.assertEqual('pending', values['IdentitySeparationAcceptance']); self.assertEqual('pending', values['OperatorPermissionsAcceptance'])
        self.assertEqual('aws-reserved/sso.amazonaws.com/af-south-1/AWSReservedSSO_Author_0123456789abcdef', values['AuthorSsoRolePath'])

    def test_foreign_root_wildcard_same_role_invalid_account_or_ids_reject(self):
        cases = [('bad', IDS, AUTHOR, CHECKER), (ACCOUNT, IDS, AUTHOR, AUTHOR), (ACCOUNT, IDS, AUTHOR.replace(ACCOUNT, '999999999999'), CHECKER),
                 (ACCOUNT, IDS, 'arn:aws:iam::' + ACCOUNT + ':root', CHECKER), (ACCOUNT, IDS, AUTHOR + '*', CHECKER),
                 (ACCOUNT, dict(IDS, AppConfigApplicationId='bad/other'), AUTHOR, CHECKER)]
        for case in cases:
            with self.assertRaises(ValueError): build_parameters(*case)

    def test_exact_bytes_version_and_nonsecret_ticket_are_bound_offline(self):
        result = proposal(RAW, '1', 'CHANGE-42')
        self.assertEqual({'ConfigurationVersion': ['1'], 'CandidateSha256': [SHA], 'ChangeId': ['CHANGE-42']}, result)
        self.assertNotEqual(result['CandidateSha256'], proposal(RAW + b'\n', '1', 'CHANGE-42')['CandidateSha256'])
        for version, change in [('latest', 'CHANGE-42'), ('01', 'CHANGE-42'), ('1', 'text with spaces'), ('1', 'x' * 65)]:
            with self.assertRaises(ValueError): proposal(RAW, version, change)

    def test_parameter_cli_checks_export_ownership_and_writes_disabled_file_only_once(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory); foundation = path / 'foundation.json'; output = path / 'parameters.json'
            rows = [{'OutputKey': k, 'OutputValue': v} for k, v in IDS.items()]
            wrapped = {'Stacks': [{'StackId': 'arn:aws:cloudformation:af-south-1:' + ACCOUNT + ':stack/furaia/uuid', 'Outputs': rows}]}
            foundation.write_text(json.dumps(wrapped))
            command = [sys.executable, str(ROOT / 'infrastructure/prepare_appconfig_approval_parameters.py'), '--foundation-outputs', str(foundation), '--account-id', ACCOUNT,
                       '--author-role-arn', AUTHOR, '--checker-role-arn', CHECKER, '--output', str(output)]
            result = subprocess.run(command, capture_output=True, timeout=10)
            self.assertEqual(0, result.returncode, result.stderr)
            original = output.read_bytes()
            self.assertIn({'ParameterKey': 'ExecutionEnabled', 'ParameterValue': 'false'}, json.loads(original))
            self.assertNotEqual(0, subprocess.run(command, capture_output=True, timeout=10).returncode)
            self.assertEqual(original, output.read_bytes()); output.unlink()
            for bad in [dict(wrapped, Stacks=[dict(wrapped['Stacks'][0], StackId='arn:aws:cloudformation:eu-west-1:' + ACCOUNT + ':stack/furaia/uuid')]),
                        dict(wrapped, Stacks=[dict(wrapped['Stacks'][0], Outputs=rows + [rows[0]])])]:
                foundation.write_text(json.dumps(bad))
                self.assertNotEqual(0, subprocess.run(command, capture_output=True, timeout=10).returncode)
                self.assertFalse(output.exists())

    def test_cli_refuses_overwrite_and_invalid_content_never_creates_output(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory); candidate = path / 'candidate.json'; output = path / 'proposal.json'; candidate.write_bytes(RAW)
            command = [sys.executable, str(ROOT / 'infrastructure/prepare_appconfig_change.py'), '--candidate-file', str(candidate), '--configuration-version', '1', '--change-id', 'CHANGE-42', '--output', str(output)]
            self.assertEqual(0, subprocess.run(command, capture_output=True, timeout=10).returncode)
            original = output.read_bytes()
            self.assertNotEqual(0, subprocess.run(command, capture_output=True, timeout=10).returncode)
            self.assertEqual(original, output.read_bytes()); output.unlink(); candidate.write_bytes(b'{"furaia.money_writes_enabled":true}')
            self.assertNotEqual(0, subprocess.run(command, capture_output=True, timeout=10).returncode)
            self.assertFalse(output.exists())


if __name__ == '__main__':
    unittest.main()
