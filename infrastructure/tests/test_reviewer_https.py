"""Offline private HTTPS contracts and input tests. No AWS calls."""
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

from test_staff_key_wiring import ROOT, ACCOUNT, KEY_ID, resolve
sys.path.insert(0, str(ROOT / 'infrastructure'))
from prepare_reviewer_https_parameters import build_parameters, read_identity

HOST = 'review.staging.furaia.co.ke'
CERT = 'arn:aws:acm:af-south-1:' + ACCOUNT + ':certificate/' + KEY_ID
IDENTITY = {'ExpectedAccountId': ACCOUNT, 'StaffDomainPrefix': 'furaia-staff-staging',
            'StaffCallbackUrl': 'https://' + HOST + '/staff/callback',
            'StaffLogoutUrl': 'https://' + HOST + '/staff/signed-out'}


class ReviewerHttpsContracts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.template = json.loads((ROOT / 'infrastructure/cloudformation/staging-foundation.json').read_text())

    def resources(self, enabled):
        return resolve(self.template, False, {'ReviewerHttpsEnabled': str(enabled).lower(),
                       'ReviewerHostname': HOST, 'ReviewerCertificateId': KEY_ID})

    def test_disabled_preserves_existing_http_and_does_not_add_dns_tls_or_tunnel(self):
        resources, evaluate = self.resources(False)
        for name in ['ReviewerHttpsListener', 'ReviewerHttpsHostRule', 'ReviewerHttpsIngress',
                     'ReviewerHttpsEgress', 'ReviewerHttpsTunnel', 'ReviewerPrivateZone', 'ReviewerPrivateRecord']:
            self.assertNotIn(name, resources)
        self.assertEqual(80, resources['Listener']['Properties']['Port'])
        self.assertEqual('80', resources['ApiTunnel']['Properties']['Content']['properties']['portNumber'])
        self.assertEqual('fixture-ApiTunnel', evaluate(self.template['Outputs']['ApiTunnel']['Value']))
        self.assertEqual('', evaluate(self.template['Outputs']['ReviewerOrigin']['Value']))

    def test_enabled_removes_http_and_uses_explicit_tls_and_same_account_certificate(self):
        resources, evaluate = self.resources(True)
        for name in ['Listener', 'ApiTunnel', 'AlbRelayIngress', 'RelayAlbEgress']:
            self.assertNotIn(name, resources)
        listener = resources['ReviewerHttpsListener']['Properties']
        self.assertEqual(443, listener['Port'])
        self.assertEqual('HTTPS', listener['Protocol'])
        self.assertEqual('ELBSecurityPolicy-TLS13-1-2-2021-06', listener['SslPolicy'])
        self.assertEqual([{'CertificateArn': CERT}], listener['Certificates'])
        attrs = {x['Key']: x['Value'] for x in listener['ListenerAttributes']}
        self.assertEqual('max-age=31536000', attrs['routing.http.response.strict_transport_security.header_value'])
        self.assertEqual('nosniff', attrs['routing.http.response.x_content_type_options.header_value'])
        self.assertEqual('false', attrs['routing.http.response.server.enabled'])
        self.assertEqual('fixture-ReviewerHttpsTunnel', evaluate(self.template['Outputs']['ApiTunnel']['Value']))
        self.assertEqual('https://' + HOST, evaluate(self.template['Outputs']['ReviewerOrigin']['Value']))

    def test_only_exact_host_forwards_and_unmatched_requests_are_denied(self):
        resources, _ = self.resources(True)
        listener = resources['ReviewerHttpsListener']['Properties']
        self.assertEqual([{'Type': 'fixed-response', 'FixedResponseConfig': {
            'StatusCode': '403', 'ContentType': 'text/plain', 'MessageBody': 'Reviewer hostname required.'}}], listener['DefaultActions'])
        rule = resources['ReviewerHttpsHostRule']['Properties']
        self.assertEqual([{'Field': 'host-header', 'HostHeaderConfig': {'Values': [HOST]}}], rule['Conditions'])
        self.assertEqual([{'Type': 'forward', 'TargetGroupArn': 'fixture-Targets'}], rule['Actions'])

    def test_fixed_tls_document_and_policy_cannot_choose_remote_host_port_or_shell(self):
        resources, _ = self.resources(True)
        doc = resources['ReviewerHttpsTunnel']['Properties']['Content']
        self.assertEqual('Port', doc['sessionType'])
        self.assertNotIn('parameters', doc)
        self.assertEqual({'host': 'fixture-Alb.DNSName', 'portNumber': '443',
                          'localPortNumber': '443', 'type': 'LocalPortForwarding'}, doc['properties'])
        self.assertEqual({'idleSessionTimeout': '15', 'maxSessionDuration': '60'}, doc['inputs'])
        statements = resources['ReviewerPolicy']['Properties']['PolicyDocument']['Statement']
        start = statements[0]
        self.assertEqual('ssm:StartSession', start['Action'])
        self.assertEqual(['arn:aws:ec2:af-south-1:' + ACCOUNT + ':instance/fixture-Relay',
                          'arn:aws:ssm:af-south-1:' + ACCOUNT + ':document/fixture-ReviewerHttpsTunnel'], start['Resource'])
        self.assertEqual({'BoolIfExists': {'ssm:SessionDocumentAccessCheck': 'true'}}, start['Condition'])
        self.assertNotIn('ssm:SendCommand', json.dumps(statements))
        self.assertNotIn('AWS-StartPortForwarding', json.dumps(statements))
        self.assertNotIn('SSM-SessionManagerRunShell', json.dumps(statements))

    def test_private_dns_is_exact_host_and_only_current_vpc_internal_alb_alias(self):
        resources, _ = self.resources(True)
        self.assertEqual('internal', resources['Alb']['Properties']['Scheme'])
        zone = resources['ReviewerPrivateZone']['Properties']
        self.assertEqual(HOST, zone['Name'])
        self.assertEqual([{'VPCId': 'fixture-Vpc', 'VPCRegion': 'af-south-1'}], zone['VPCs'])
        record = resources['ReviewerPrivateRecord']['Properties']
        self.assertEqual('A', record['Type'])
        self.assertEqual(HOST, record['Name'])
        self.assertEqual('fixture-ReviewerPrivateZone', record['HostedZoneId'])
        self.assertEqual({'DNSName': 'fixture-Alb.DNSName', 'HostedZoneId': 'fixture-Alb.CanonicalHostedZoneID',
                          'EvaluateTargetHealth': False}, record['AliasTarget'])

    def test_network_changes_only_relay_alb_tls_and_preserve_data_isolation(self):
        resources, _ = self.resources(True)
        self.assertEqual({'GroupId': 'fixture-AlbSg', 'SourceSecurityGroupId': 'fixture-RelaySg',
                          'IpProtocol': 'tcp', 'FromPort': 443, 'ToPort': 443}, resources['ReviewerHttpsIngress']['Properties'])
        self.assertEqual({'GroupId': 'fixture-RelaySg', 'DestinationSecurityGroupId': 'fixture-AlbSg',
                          'IpProtocol': 'tcp', 'FromPort': 443, 'ToPort': 443}, resources['ReviewerHttpsEgress']['Properties'])
        for resource in resources.values():
            self.assertNotIn(resource['Type'], ['AWS::EC2::InternetGateway', 'AWS::EC2::NatGateway', 'AWS::EC2::Route'])
            if resource['Type'] == 'AWS::EC2::SecurityGroupIngress':
                self.assertNotIn('CidrIp', resource['Properties'])
                self.assertNotEqual(22, resource['Properties']['FromPort'])
        old, _ = self.resources(False)
        for name in ['Database', 'Redis', 'DatabaseSg', 'RedisSg', 'ApiAlbIngress', 'AlbApiEgress',
                     'Vpc', 'AppA', 'AppB', 'DataA', 'DataB', 'Relay', 'RelayRole']:
            self.assertEqual(old[name], resources[name])

    def test_defaults_and_rules_do_not_activate_staff_or_allow_wildcard_or_foreign_cert(self):
        params = self.template['Parameters']
        self.assertEqual('false', params['ReviewerHttpsEnabled']['Default'])
        for name in ['ReviewerHostname', 'ReviewerCertificateId']:
            self.assertEqual('', params[name]['Default'])
        self.assertEqual(2, len(self.template['Rules']['ReviewerHttpsInputs']['Assertions']))
        for bad in ['https://' + HOST, '*.furaia.co.ke', HOST + ':443', HOST + '.', 'LOCALHOST', '127.0.0.1']:
            self.assertIsNone(re.fullmatch(params['ReviewerHostname']['AllowedPattern'], bad))
        for bad in [CERT, KEY_ID + ':alias', '../' + KEY_ID, '*']:
            self.assertIsNone(re.fullmatch(params['ReviewerCertificateId']['AllowedPattern'], bad))
        workloads = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
        for name in ['ApiCount', 'WorkerCount', 'RefresherCount']:
            self.assertEqual(0, workloads['Parameters'][name]['Default'])
        api = workloads['Resources']['ApiTask']['Properties']['ContainerDefinitions'][0]
        self.assertIn({'Name': 'STAFF_AUTH_ENABLED', 'Value': 'false'}, api['Environment'])


class ReviewerHttpsParameterTests(unittest.TestCase):
    def test_exact_reviewed_inputs_emit_disabled_fragment_not_full_deployment(self):
        values = {v['ParameterKey']: v['ParameterValue'] for v in build_parameters(ACCOUNT, HOST, CERT, IDENTITY)}
        self.assertEqual({'ExpectedAccountId': ACCOUNT, 'ReviewerHttpsEnabled': 'false',
                          'ReviewerHostname': HOST, 'ReviewerCertificateId': KEY_ID}, values)

    def test_unsafe_accounts_hosts_certificates_and_redirects_fail(self):
        cases = [('bad', HOST, CERT, IDENTITY), (ACCOUNT, 'localhost', CERT, IDENTITY),
                 (ACCOUNT, 'review.example.org', CERT, IDENTITY), (ACCOUNT, 'https://' + HOST, CERT, IDENTITY),
                 (ACCOUNT, HOST + ':443', CERT, IDENTITY), (ACCOUNT, HOST, CERT.replace(ACCOUNT, '999999999999'), IDENTITY),
                 (ACCOUNT, HOST, CERT.replace('af-south-1', 'eu-west-1'), IDENTITY),
                 (ACCOUNT, HOST, CERT + ':extra', IDENTITY),
                 (ACCOUNT, HOST, CERT, dict(IDENTITY, ExpectedAccountId='999999999999')),
                 (ACCOUNT, HOST, CERT, dict(IDENTITY, StaffCallbackUrl='https://other.furaia.co.ke/callback')),
                 (ACCOUNT, HOST, CERT, dict(IDENTITY, StaffLogoutUrl=IDENTITY['StaffCallbackUrl'])),
                 (ACCOUNT, HOST, CERT, dict(IDENTITY, StaffCallbackUrl='https://' + HOST + ':8443/callback'))]
        for case in cases:
            with self.subTest(case=case):
                with self.assertRaises(ValueError):
                    build_parameters(*case)

    def test_reader_rejects_duplicates_extra_missing_malformed_and_activation_rows(self):
        rows = [{'ParameterKey': k, 'ParameterValue': v} for k, v in IDENTITY.items()]
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'identity.json'
            for bad in [rows + [rows[0]], rows[:-1], {'Parameters': rows},
                        rows + [{'ParameterKey': 'ReviewerHttpsEnabled', 'ParameterValue': 'true'}],
                        [dict(rows[0], Extra='x')] + rows[1:], [dict(rows[0], ParameterValue=123)] + rows[1:]]:
                path.write_text(json.dumps(bad))
                with self.assertRaises(ValueError):
                    read_identity(path)
            path.write_text(json.dumps(rows), encoding='utf-8-sig')
            self.assertEqual(IDENTITY, read_identity(path))

    def test_cli_exclusive_creation_and_invalid_inputs_never_create_output(self):
        with tempfile.TemporaryDirectory() as directory:
            identity = Path(directory) / 'identity.json'
            output = Path(directory) / 'https.json'
            identity.write_text(json.dumps([{'ParameterKey': k, 'ParameterValue': v} for k, v in IDENTITY.items()]))
            command = [sys.executable, str(ROOT / 'infrastructure/prepare_reviewer_https_parameters.py'),
                       '--account-id', ACCOUNT, '--hostname', HOST, '--certificate-arn', CERT,
                       '--staff-identity-parameters', str(identity), '--output', str(output)]
            invalid = command.copy()
            invalid[invalid.index('--hostname') + 1] = 'localhost'
            self.assertNotEqual(0, subprocess.run(invalid, capture_output=True, timeout=10).returncode)
            self.assertFalse(output.exists())
            result = subprocess.run(command, capture_output=True, timeout=10)
            self.assertEqual(0, result.returncode, result.stderr)
            original = output.read_bytes()
            self.assertNotEqual(0, subprocess.run(command, capture_output=True, timeout=10).returncode)
            self.assertEqual(original, output.read_bytes())


if __name__ == '__main__':
    unittest.main()
