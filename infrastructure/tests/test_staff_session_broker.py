"""Offline broker boundaries, real SDK configuration contract and disabled infrastructure."""
import base64
import importlib.util
import io
import json
import os
from pathlib import Path
import re
import types
import unittest
from contextlib import redirect_stdout, redirect_stderr
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / 'infrastructure/lambda/staff_session_broker.py'
SPEC = importlib.util.spec_from_file_location('staff_session_broker', SOURCE)
BROKER = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(BROKER)
SUB = '11111111-2222-4333-8444-555555555555'
POOL = 'af-south-1_TestPool'
CLIENT = 'reviewedclient123'
CLAIMS = {'iss': BROKER.ENDPOINT + '/' + POOL, 'client_id': CLIENT, 'sub': SUB,
          'token_use': 'access', 'exp': 1100,
          'scope': 'furaia-staff/access aws.cognito.signin.user.admin'}


def token(claims=None, raw=None):
    # Deliberately not a signed JWT: GetUser authenticates production bearer tokens.
    payload = raw if raw is not None else json.dumps(claims or CLAIMS).encode()
    return 'e30.' + base64.urlsafe_b64encode(payload).decode().rstrip('=') + '.c2ln'


class FakeCognito:
    def __init__(self):
        self.calls = []
        self.response = {'Username': 'never-return-this', 'UserAttributes': [
            {'Name': 'email', 'Value': 'never-log-this@example.test'}, {'Name': 'sub', 'Value': SUB}]}
        self.failure = None

    def get_user(self, **args):
        self.calls.append(args)
        if self.failure:
            raise self.failure
        return self.response


class BrokerTests(unittest.TestCase):
    def setUp(self):
        self.api = FakeCognito()
        self.constructed = 0

    def factory(self):
        self.constructed += 1
        return self.api

    def check(self, event=None, clock=lambda: 1000, **args):
        return BROKER.check(event if event is not None else {'access_token': token()},
                            args.get('pool', POOL), args.get('client_id', CLIENT), self.factory, clock)

    def test_exact_bearer_is_checked_once_and_only_subject_returned(self):
        self.assertEqual({'schema': 1, 'valid': True, 'subject': SUB}, self.check())
        self.assertEqual([{'AccessToken': token()}], self.api.calls)
        self.assertEqual(1, self.constructed)

    def test_every_call_performs_fresh_check_without_cache(self):
        self.check()
        self.check()
        self.assertEqual(2, len(self.api.calls))
        self.api.failure = RuntimeError('Revoked')
        with self.assertRaises(RuntimeError):
            self.check()
        self.assertEqual(3, len(self.api.calls))

    def test_disabled_handler_is_inert_even_with_token_and_invalid_config(self):
        with patch.dict(os.environ, {}, clear=True), patch.object(BROKER, 'cognito_client', side_effect=AssertionError('No calls')):
            self.assertEqual(BROKER.DENIED, BROKER.handler({'access_token': token()}, None))

    def test_enabled_handler_real_factory_boundary_and_denial_do_not_log_sensitive_data(self):
        environment = {'SESSION_BROKER_ENABLED': 'true', 'STAFF_POOL_ID': POOL, 'STAFF_CLIENT_ID': CLIENT}
        self.api.failure = RuntimeError('SENSITIVE-BEARER-AND-RESPONSE')
        output = io.StringIO()
        with patch.dict(os.environ, environment, clear=True), patch.object(BROKER, 'cognito_client', self.factory), patch.object(BROKER.time, 'time', return_value=1000), redirect_stdout(output), redirect_stderr(output):
            self.assertEqual(BROKER.DENIED, BROKER.handler({'access_token': token()}, None))
        self.assertEqual('', output.getvalue())
        self.assertEqual(1, len(self.api.calls))

    def test_enabled_handler_returns_only_authenticated_subject(self):
        environment = {'SESSION_BROKER_ENABLED': 'true', 'STAFF_POOL_ID': POOL, 'STAFF_CLIENT_ID': CLIENT}
        with patch.dict(os.environ, environment, clear=True), patch.object(BROKER, 'cognito_client', self.factory), patch.object(BROKER.time, 'time', return_value=1000):
            self.assertEqual({'schema': 1, 'valid': True, 'subject': SUB}, BROKER.handler({'access_token': token()}, None))
        self.assertEqual([{'AccessToken': token()}], self.api.calls)

    def test_malformed_requests_and_event_selected_targets_never_construct_client(self):
        for event in [[], 'token', {}, {'access_token': token(), 'endpoint': 'https://evil.test'},
                      {'access_token': token(), 'pool': POOL}, {'access_token': None}, {'access_token': 'a' * 16385}]:
            with self.subTest(event_type=type(event).__name__), self.assertRaises(ValueError):
                self.check(event)
        self.assertEqual(0, self.constructed)

    def test_wrong_issuer_client_use_subject_scopes_and_expiry_fail_before_call(self):
        changes = [('iss', 'https://evil.test/' + POOL), ('client_id', 'anotherclient'),
                   ('token_use', 'id'), ('sub', 'not-a-sub'), ('scope', 'furaia-staff/access'),
                   ('scope', 'aws.cognito.signin.user.admin'), ('exp', 1000), ('exp', True), ('exp', 1100.0)]
        for key, value in changes:
            claims = dict(CLAIMS, **{key: value})
            with self.subTest(claim=key, value=value), self.assertRaises(ValueError):
                self.check({'access_token': token(claims)})
        self.assertEqual(0, self.constructed)

    def test_invalid_config_never_constructs_client(self):
        for args in [{'pool': 'us-east-1_Other'}, {'pool': POOL + '/path'},
                     {'client_id': ''}, {'client_id': 'evil/client'}, {'client_id': 'a' * 129}]:
            with self.subTest(args=args), self.assertRaises(ValueError):
                self.check(**args)
        self.assertEqual(0, self.constructed)

    def test_duplicate_nonfinite_oversized_and_nonobject_claims_fail(self):
        for raw in [b'{"iss":"a","iss":"b"}', b'{"exp":NaN}', b'[]',
                    b'{"padding":"' + b'a' * 8200 + b'"}', b'not-json']:
            with self.subTest(size=len(raw)), self.assertRaises(ValueError):
                self.check({'access_token': token(raw=raw)})
        self.assertEqual(0, self.constructed)

    def test_invalid_segments_and_noncanonical_encoding_fail(self):
        for bearer in ['a.b', 'a..c', token() + '.', token().replace('.c2ln', '.c2ln='), 'a.eyJ4IjoxfQ=.c']:
            with self.subTest(length=len(bearer)), self.assertRaises(ValueError):
                self.check({'access_token': bearer})
        self.assertEqual(0, self.constructed)

    def test_cognito_errors_never_become_positive(self):
        for failure in [TimeoutError(), RuntimeError('throttled'), RuntimeError('disabled/revoked')]:
            self.api.failure = failure
            with self.assertRaises(type(failure)):
                self.check()
        self.assertEqual(3, len(self.api.calls))

    def test_missing_duplicate_mismatched_or_malformed_subjects_fail(self):
        for attributes in [None, {}, [], [{'Name': 'sub', 'Value': 'other'}],
                           [{'Name': 'sub', 'Value': SUB}] * 2,
                           [{'Name': 'sub', 'Value': SUB}, {'Name': 'email', 'Value': 12}],
                           [{'Name': 'sub', 'Value': SUB}, None]]:
            self.api.response = {'UserAttributes': attributes}
            with self.subTest(attributes=attributes), self.assertRaises(ValueError):
                self.check()
        self.api.response = None
        with self.assertRaises(ValueError):
            self.check()

    def test_expiry_during_request_fails_after_successful_getuser(self):
        values = iter([1000, 1100])
        with self.assertRaises(ValueError):
            self.check(clock=lambda: next(values))
        self.assertEqual(1, len(self.api.calls))

    def test_handler_normalizes_missing_configuration_and_invalid_request(self):
        with patch.dict(os.environ, {'SESSION_BROKER_ENABLED': 'true'}, clear=True), patch.object(BROKER, 'cognito_client', side_effect=AssertionError('No calls')):
            self.assertEqual(BROKER.DENIED, BROKER.handler({}, None))

    def test_unsigned_sdk_fixed_endpoint_timeouts_no_retry_proxy_or_credentials_discovery(self):
        calls = []
        unsigned = object()
        def config(**args):
            return args
        def client(*args, **kwargs):
            calls.append((args, kwargs))
            return self.api
        modules = {'boto3': types.SimpleNamespace(client=client),
                   'botocore': types.SimpleNamespace(UNSIGNED=unsigned),
                   'botocore.config': types.SimpleNamespace(Config=config)}
        with patch.dict('sys.modules', modules):
            self.assertIs(self.api, BROKER.cognito_client())
        args, kwargs = calls[0]
        self.assertEqual(('cognito-idp',), args)
        self.assertEqual('af-south-1', kwargs['region_name'])
        self.assertEqual(BROKER.ENDPOINT, kwargs['endpoint_url'])
        self.assertEqual('', kwargs['aws_access_key_id'])
        self.assertEqual('', kwargs['aws_secret_access_key'])
        self.assertEqual({'signature_version': unsigned, 'connect_timeout': 1, 'read_timeout': 2,
                          'retries': {'total_max_attempts': 1}, 'proxies': {}}, kwargs['config'])


class BrokerInfrastructure(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.template = json.loads((ROOT / 'infrastructure/cloudformation/staging-staff-session-broker.json').read_text())

    def test_embedded_code_is_complete_reviewed_source(self):
        self.assertEqual(SOURCE.read_text(), self.template['Resources']['Broker']['Properties']['Code']['ZipFile'])

    def test_account_region_client_and_activation_inputs_are_guarded(self):
        self.assertEqual(['DedicatedAccount', 'CapeTown'], list(self.template['Rules']))
        self.assertEqual('false', self.template['Parameters']['SessionBrokerEnabled']['Default'])
        for name in ['ExpectedAccountId', 'StaffPoolId', 'StaffClientId']:
            self.assertNotIn('Default', self.template['Parameters'][name])
        pattern = self.template['Parameters']['StaffClientId']['AllowedPattern']
        self.assertIsNotNone(re.fullmatch(pattern, CLIENT))
        self.assertIsNone(re.fullmatch(pattern, 'client/path'))
        self.assertEqual({'Ref': 'SessionBrokerEnabled'}, self.template['Resources']['Broker']['Properties']['Environment']['Variables']['SESSION_BROKER_ENABLED'])

    def test_no_public_invocation_schedule_events_permissions_or_staff_activation(self):
        self.assertEqual({'BrokerLogs', 'BrokerRole', 'Broker'}, set(self.template['Resources']))
        body = json.dumps(self.template)
        for forbidden in ['AWS::Lambda::Url', 'AWS::Lambda::Permission', 'AWS::Events', 'AWS::ApiGateway', 'STAFF_AUTH_ENABLED']:
            self.assertNotIn(forbidden, body)
        self.assertNotIn('VpcConfig', self.template['Resources']['Broker']['Properties'])

    def test_role_has_only_own_log_stream_rights_and_no_cognito_data_or_invocation_rights(self):
        role = self.template['Resources']['BrokerRole']['Properties']
        self.assertNotIn('ManagedPolicyArns', role)
        policies = role['Policies']
        self.assertEqual(1, len(policies))
        statements = policies[0]['PolicyDocument']['Statement']
        self.assertEqual(1, len(statements))
        self.assertEqual(['logs:CreateLogStream', 'logs:PutLogEvents'], statements[0]['Action'])
        self.assertEqual({'Fn::Sub': 'arn:${AWS::Partition}:logs:${AWS::Region}:${AWS::AccountId}:log-group:/furaia/staging/staff-session-broker:log-stream:*'}, statements[0]['Resource'])

    def test_runtime_duration_concurrency_and_retained_logs_are_bounded(self):
        properties = self.template['Resources']['Broker']['Properties']
        self.assertEqual('python3.12', properties['Runtime'])
        self.assertEqual(5, properties['Timeout'])
        self.assertEqual(5, properties['ReservedConcurrentExecutions'])
        self.assertEqual(128, properties['MemorySize'])
        self.assertEqual('ERROR', properties['LoggingConfig']['ApplicationLogLevel'])
        logs = self.template['Resources']['BrokerLogs']
        self.assertEqual('Retain', logs['DeletionPolicy'])
        self.assertEqual(30, logs['Properties']['RetentionInDays'])


if __name__ == '__main__':
    unittest.main()
