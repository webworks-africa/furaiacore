"""Evaluate private broker wiring and parameter preparation offline; no AWS calls."""
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

from test_staff_key_wiring import ROOT, ACCOUNT, IMAGE, resolve

ARN = 'arn:aws:lambda:af-south-1:' + ACCOUNT + ':function:furaia-staff-session-' + ACCOUNT + '-af-south-1'
ENDPOINT = 'vpce-0123456789abcdef0'


class SessionWiringContracts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.foundation = json.loads((ROOT / 'infrastructure/cloudformation/staging-foundation.json').read_text())
        cls.workloads = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())

    def foundation_resources(self, enabled):
        return resolve(self.foundation, False, {'StaffSessionInvokeEnabled': str(enabled).lower(), 'StaffSessionInvokerRoleName': 'api-role'})[0]

    def workload_resources(self, enabled, keys=False):
        return resolve(self.workloads, keys, {'StaffSessionBrokerEnabled': str(enabled).lower(),
                       'StaffSessionEndpointId': ENDPOINT, 'ApiStaffSessionInvokePolicy': 'invoke-policy'})[0]

    def test_default_has_no_endpoint_network_rule_or_invoke_policy_and_direct_disabled_settings(self):
        foundation = self.foundation_resources(False)
        for name in ['StaffSessionEndpoint', 'StaffSessionEndpointSg', 'ApiStaffSessionEgress']:
            self.assertNotIn(name, foundation)
        workloads = self.workload_resources(False)
        self.assertNotIn('ApiStaffSessionInvokePolicy', workloads)
        self.assertNotIn('ManagedPolicyArns', workloads['ApiTaskRole']['Properties'])
        environment = {x['Name']: x['Value'] for x in workloads['ApiTask']['Properties']['ContainerDefinitions'][0]['Environment']}
        self.assertEqual('direct', environment['STAFF_COGNITO_SESSION_TRANSPORT'])
        self.assertEqual('false', environment['STAFF_COGNITO_SESSION_BROKER_ENABLED'])
        self.assertEqual('', environment['STAFF_COGNITO_SESSION_BROKER_ACCOUNT'])
        self.assertEqual('', environment['STAFF_COGNITO_SESSION_BROKER_ARN'])

    def test_endpoint_uses_only_api_security_group_tls_private_dns_and_both_app_subnets(self):
        resources = self.foundation_resources(True)
        endpoint = resources['StaffSessionEndpoint']['Properties']
        self.assertEqual('com.amazonaws.af-south-1.lambda', endpoint['ServiceName'])
        self.assertTrue(endpoint['PrivateDnsEnabled'])
        self.assertEqual('Interface', endpoint['VpcEndpointType'])
        self.assertEqual(['fixture-AppA', 'fixture-AppB'], endpoint['SubnetIds'])
        self.assertEqual(['fixture-StaffSessionEndpointSg'], endpoint['SecurityGroupIds'])
        sg = resources['StaffSessionEndpointSg']['Properties']
        self.assertEqual([{'IpProtocol': 'tcp', 'FromPort': 443, 'ToPort': 443,
                           'SourceSecurityGroupId': 'fixture-ApiSg'}], sg['SecurityGroupIngress'])
        self.assertEqual('127.0.0.1/32', sg['SecurityGroupEgress'][0]['CidrIp'])
        self.assertEqual({'GroupId': 'fixture-ApiSg', 'IpProtocol': 'tcp', 'FromPort': 443, 'ToPort': 443,
                          'DestinationSecurityGroupId': 'fixture-StaffSessionEndpointSg'}, resources['ApiStaffSessionEgress']['Properties'])

    def test_endpoint_policy_pins_api_role_exact_function_and_latest_without_other_actions(self):
        statements = self.foundation_resources(True)['StaffSessionEndpoint']['Properties']['PolicyDocument']['Statement']
        self.assertEqual([{'Effect': 'Allow', 'Principal': '*', 'Action': ['lambda:InvokeFunction'],
                           'Resource': [ARN, ARN + ':$LATEST'],
                           'Condition': {'ArnEquals': {'aws:PrincipalArn': 'arn:aws:iam::' + ACCOUNT + ':role/api-role'}}}], statements)

    def test_invoke_role_policy_pins_endpoint_and_function_and_keeps_key_sharing_independent(self):
        for keys in [False, True]:
            with self.subTest(keys=keys):
                resources = self.workload_resources(True, keys)
                statements = resources['ApiStaffSessionInvokePolicy']['Properties']['PolicyDocument']['Statement']
                self.assertEqual([{'Effect': 'Allow', 'Action': ['lambda:InvokeFunction'], 'Resource': [ARN, ARN + ':$LATEST'],
                                   'Condition': {'StringEquals': {'aws:SourceVpce': ENDPOINT}}}], statements)
                expected = ['fixture-policy-arn', 'invoke-policy'] if keys else ['invoke-policy']
                self.assertEqual(expected, resources['ApiTaskRole']['Properties']['ManagedPolicyArns'])
                api = resources['ApiTask']['Properties']['ContainerDefinitions'][0]
                environment = {x['Name']: x['Value'] for x in api['Environment']}
                self.assertEqual('broker', environment['STAFF_COGNITO_SESSION_TRANSPORT'])
                self.assertEqual(ARN, environment['STAFF_COGNITO_SESSION_BROKER_ARN'])
                self.assertEqual(ACCOUNT, environment['STAFF_COGNITO_SESSION_BROKER_ACCOUNT'])
                self.assertEqual('true', environment['STAFF_COGNITO_SESSION_BROKER_ENABLED'])
                self.assertEqual('false', environment['STAFF_COGNITO_SESSION_CHECK_ENABLED'])
                self.assertEqual('false', environment['STAFF_AUTH_ENABLED'])
                self.assertEqual('90', environment['GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS'])

    def test_other_roles_tasks_network_routes_and_service_counts_do_not_change(self):
        before, after = self.workload_resources(False, True), self.workload_resources(True, True)
        for name in before:
            if name not in ['ApiTaskRole', 'ApiTask']:
                self.assertEqual(before[name], after[name], name)
        for name in ['ApiService', 'WorkerService', 'RefresherService']:
            self.assertEqual(0, after[name]['Properties']['DesiredCount'])
        foundation_before, foundation_after = self.foundation_resources(False), self.foundation_resources(True)
        for name in foundation_before:
            self.assertEqual(foundation_before[name], foundation_after[name], name)
        self.assertEqual('false', self.foundation['Parameters']['StaffSessionInvokeEnabled']['Default'])
        self.assertEqual('false', self.workloads['Parameters']['StaffSessionBrokerEnabled']['Default'])

    def test_enablement_rules_and_deployment_input_patterns_fail_closed(self):
        for template, flag, field in [(self.foundation, 'StaffSessionInvokeEnabled', 'StaffSessionInvokerRoleName'),
                                      (self.workloads, 'StaffSessionBrokerEnabled', 'StaffSessionEndpointId')]:
            _, evaluate = resolve(template, False, {flag: 'true', field: ''})
            rule = template['Rules']['StaffSessionInputs']
            self.assertTrue(evaluate(rule['RuleCondition']))
            self.assertFalse(evaluate(rule['Assertions'][0]['Assert']))
            _, evaluate = resolve(template, False, {flag: 'false', field: ''})
            self.assertFalse(evaluate(rule['RuleCondition']))
        role_pattern = self.foundation['Parameters']['StaffSessionInvokerRoleName']['AllowedPattern']
        for role in ['*', 'role/path', 'x' * 65]:
            self.assertIsNone(re.fullmatch(role_pattern, role))
        endpoint_pattern = self.workloads['Parameters']['StaffSessionEndpointId']['AllowedPattern']
        for value in ['https://evil.test', 'vpce-*', 'vpce-bad/path']:
            self.assertIsNone(re.fullmatch(endpoint_pattern, value))


class SessionParameterTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='furaia-session-params-')
        self.directory = Path(self.temporary.name)
        template = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
        self.foundation_values = [{'OutputKey': name, 'OutputValue': 'fixture-' + name}
                                  for name, definition in template['Parameters'].items()
                                  if 'Default' not in definition and name not in ['ExpectedAccountId', 'ImageUri']]
        self.foundation_values += [{'OutputKey': 'StaffSessionEndpointId', 'OutputValue': ENDPOINT},
                                   {'OutputKey': 'StaffSessionBrokerEnabled', 'OutputValue': 'true'},
                                   {'OutputKey': 'ApiCount', 'OutputValue': '4'}]
        self.foundation = self.directory / 'foundation.json'
        self.broker = self.directory / 'broker.json'
        self.output = self.directory / 'parameters.json'
        self.foundation.write_text(json.dumps(self.foundation_values))
        self.broker.write_text(json.dumps([{'OutputKey': 'SessionBrokerArn', 'OutputValue': ARN}]))

    def tearDown(self):
        self.temporary.cleanup()

    def run_cli(self, broker=True):
        args = [sys.executable, str(ROOT / 'infrastructure/prepare_workload_parameters.py'),
                '--foundation-outputs', str(self.foundation), '--account-id', ACCOUNT,
                '--image-uri', IMAGE, '--output', str(self.output)]
        if broker:
            args += ['--staff-session-outputs', str(self.broker)]
        return subprocess.run(args, capture_output=True, text=True, timeout=5)

    def test_reviewed_outputs_fill_endpoint_but_cannot_activate_or_overwrite(self):
        self.assertEqual(0, self.run_cli().returncode)
        values = {x['ParameterKey']: x['ParameterValue'] for x in json.loads(self.output.read_text())}
        self.assertEqual(ENDPOINT, values['StaffSessionEndpointId'])
        for name in ['StaffSessionBrokerEnabled', 'StaffKeysEnabled']:
            self.assertEqual('false', values[name])
        for name in ['ApiCount', 'WorkerCount', 'RefresherCount']:
            self.assertEqual('0', values[name])
        self.assertEqual('pending', values['RuntimeAcceptance'])
        old = self.output.read_bytes()
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertEqual(old, self.output.read_bytes())

    def test_foundation_only_keeps_session_inputs_empty_and_disabled(self):
        self.assertEqual(0, self.run_cli(broker=False).returncode)
        values = {x['ParameterKey']: x['ParameterValue'] for x in json.loads(self.output.read_text())}
        self.assertEqual('', values['StaffSessionEndpointId'])
        self.assertEqual('false', values['StaffSessionBrokerEnabled'])

    def test_wrong_owner_region_function_qualifier_and_duplicate_broker_outputs_never_create_file(self):
        for arn in [ARN.replace(ACCOUNT, '999999999999'), ARN.replace('af-south-1', 'eu-west-1'),
                    ARN.replace('furaia-staff-session-', 'another-'), ARN + ':alias']:
            self.broker.write_text(json.dumps([{'OutputKey': 'SessionBrokerArn', 'OutputValue': arn}]))
            self.assertNotEqual(0, self.run_cli().returncode)
            self.assertFalse(self.output.exists())
        values = [{'OutputKey': 'SessionBrokerArn', 'OutputValue': ARN}] * 2
        self.broker.write_text(json.dumps(values))
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())

    def test_missing_or_malformed_endpoint_cannot_create_parameters(self):
        values = list(self.foundation_values)
        for endpoint in ['', 'wrong', 'vpce-*', 'vpce-../path']:
            modified = [{**entry, 'OutputValue': endpoint} if entry['OutputKey'] == 'StaffSessionEndpointId' else entry for entry in values]
            self.foundation.write_text(json.dumps(modified))
            self.assertNotEqual(0, self.run_cli().returncode)
            self.assertFalse(self.output.exists())
        self.foundation.write_text(json.dumps([entry for entry in values if entry['OutputKey'] != 'StaffSessionEndpointId']))
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())

    def test_wrapped_broker_export_cannot_change_account_region_or_stack_count(self):
        for stack_id in ['arn:aws:cloudformation:eu-west-1:' + ACCOUNT + ':stack/broker/id',
                         'arn:aws:cloudformation:af-south-1:999999999999:stack/broker/id']:
            self.broker.write_text(json.dumps({'Stacks': [{'StackId': stack_id, 'Outputs': [{'OutputKey': 'SessionBrokerArn', 'OutputValue': ARN}]}]}))
            self.assertNotEqual(0, self.run_cli().returncode)
            self.assertFalse(self.output.exists())
        self.broker.write_text(json.dumps({'Stacks': []}))
        self.assertNotEqual(0, self.run_cli().returncode)
        self.assertFalse(self.output.exists())


if __name__ == '__main__':
    unittest.main()
