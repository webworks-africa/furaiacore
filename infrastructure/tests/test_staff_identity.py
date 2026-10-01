"""Offline identity security and deployment-input contracts. No AWS calls."""
import importlib.util
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / 'infrastructure/prepare_staff_identity_parameters.py'
SPEC = importlib.util.spec_from_file_location('staff_parameters', SCRIPT)
PARAMETERS = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(PARAMETERS)


class StaffIdentityContracts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.template = json.loads((ROOT / 'infrastructure/cloudformation/staging-staff-identity.json').read_text())
        cls.resources = cls.template['Resources']
        cls.pool = cls.resources['StaffUserPool']['Properties']
        cls.client = cls.resources['StaffClient']['Properties']

    def test_account_and_region_cannot_be_silently_retargeted(self):
        rules = self.template['Rules']
        self.assertEqual(
            [{'Ref': 'ExpectedAccountId'}, {'Ref': 'AWS::AccountId'}],
            rules['DedicatedAccount']['Assertions'][0]['Assert']['Fn::Equals'],
        )
        self.assertEqual(
            [{'Ref': 'AWS::Region'}, 'af-south-1'],
            rules['CapeTown']['Assertions'][0]['Assert']['Fn::Equals'],
        )
        self.assertNotIn('Default', self.template['Parameters']['ExpectedAccountId'])

    def test_staff_pool_has_no_self_signup_or_self_service_recovery(self):
        self.assertTrue(self.pool['AdminCreateUserConfig']['AllowAdminCreateUserOnly'])
        self.assertEqual([{'Name': 'admin_only', 'Priority': 1}], self.pool['AccountRecoverySetting']['RecoveryMechanisms'])
        self.assertEqual('ACTIVE', self.pool['DeletionProtection'])
        self.assertEqual('Retain', self.resources['StaffUserPool']['DeletionPolicy'])
        self.assertEqual('Retain', self.resources['StaffUserPool']['UpdateReplacePolicy'])

    def test_verified_passkeys_and_bootstrap_both_require_mfa(self):
        self.assertEqual('ESSENTIALS', self.pool['UserPoolTier'])
        self.assertEqual('ON', self.pool['MfaConfiguration'])
        self.assertEqual('required', self.pool['WebAuthnUserVerification'])
        self.assertEqual('MULTI_FACTOR_WITH_USER_VERIFICATION', self.pool['WebAuthnFactorConfiguration'])
        self.assertEqual(['SOFTWARE_TOKEN_MFA'], self.pool['EnabledMfas'])
        factors = self.pool['Policies']['SignInPolicy']['AllowedFirstAuthFactors']
        self.assertEqual({'PASSWORD', 'WEB_AUTHN'}, set(factors))
        self.assertEqual(1, self.pool['Policies']['PasswordPolicy']['TemporaryPasswordValidityDays'])
        self.assertGreaterEqual(self.pool['Policies']['PasswordPolicy']['MinimumLength'], 16)

    def test_passkey_relying_party_matches_managed_login_domain(self):
        self.assertEqual('${StaffDomainPrefix}.auth.${AWS::Region}.amazoncognito.com', self.pool['WebAuthnRelyingPartyID']['Fn::Sub'])
        domain = self.resources['StaffDomain']['Properties']
        self.assertEqual({'Ref': 'StaffDomainPrefix'}, domain['Domain'])
        self.assertEqual(2, domain['ManagedLoginVersion'])
        branding = self.resources['StaffLoginBranding']
        self.assertEqual('StaffDomain', branding['DependsOn'])
        self.assertEqual({'Ref': 'StaffClient'}, branding['Properties']['ClientId'])
        self.assertTrue(branding['Properties']['UseCognitoProvidedValues'])

    def test_oauth_has_no_implicit_client_credentials_or_client_secret(self):
        self.assertTrue(self.client['AllowedOAuthFlowsUserPoolClient'])
        self.assertEqual(['code'], self.client['AllowedOAuthFlows'])
        self.assertFalse(self.client['GenerateSecret'])
        self.assertEqual(['ALLOW_USER_AUTH'], self.client['ExplicitAuthFlows'])
        self.assertEqual(['COGNITO'], self.client['SupportedIdentityProviders'])
        self.assertEqual('ENABLED', self.client['PreventUserExistenceErrors'])

    def test_short_sessions_and_rotating_refresh_tokens(self):
        self.assertTrue(self.client['EnableTokenRevocation'])
        self.assertLessEqual(self.client['AccessTokenValidity'], 15)
        self.assertEqual('minutes', self.client['TokenValidityUnits']['AccessToken'])
        self.assertLessEqual(self.client['IdTokenValidity'], 15)
        self.assertEqual('minutes', self.client['TokenValidityUnits']['IdToken'])
        self.assertEqual(8, self.client['RefreshTokenValidity'])
        self.assertEqual('hours', self.client['TokenValidityUnits']['RefreshToken'])
        self.assertEqual({'Feature': 'ENABLED', 'RetryGracePeriodSeconds': 0}, self.client['RefreshTokenRotation'])

    def test_token_attributes_and_scope_do_not_supply_business_permissions(self):
        self.assertEqual(['email'], self.client['WriteAttributes'])
        self.assertEqual(['email', 'email_verified', 'sub'], self.client['ReadAttributes'])
        self.assertEqual({'openid', 'email', 'furaia-staff/access', 'aws.cognito.signin.user.admin'}, set(self.client['AllowedOAuthScopes']))
        types = {resource['Type'] for resource in self.resources.values()}
        self.assertFalse(types & {'AWS::Cognito::IdentityPool', 'AWS::Cognito::UserPoolGroup', 'AWS::Cognito::UserPoolUser', 'AWS::IAM::Role', 'AWS::IAM::Policy', 'AWS::Lambda::Function'})
        self.assertNotIn('LambdaConfig', self.pool)
        self.assertNotIn('SmsConfiguration', self.pool)

    def test_exact_redirect_inputs_have_no_placeholder_defaults(self):
        self.assertEqual([{'Ref': 'StaffCallbackUrl'}], self.client['CallbackURLs'])
        self.assertEqual([{'Ref': 'StaffLogoutUrl'}], self.client['LogoutURLs'])
        for name in ['StaffDomainPrefix', 'StaffCallbackUrl', 'StaffLogoutUrl']:
            self.assertNotIn('Default', self.template['Parameters'][name])
        for name in ['StaffCallbackUrl', 'StaffLogoutUrl']:
            pattern = self.template['Parameters'][name]['AllowedPattern']
            self.assertIsNotNone(re.fullmatch(pattern, 'https://review.staging.example.org/auth/callback'))
            for value in ['http://review.example.org/', 'https://localhost/', 'https://127.0.0.1/', 'https://review.example.org/*', 'https://review.example.org/?next=x', 'https://review.example.org/#fragment']:
                with self.subTest(name=name, value=value):
                    self.assertIsNone(re.fullmatch(pattern, value))

    def test_staff_application_activation_remains_disabled(self):
        workloads = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())
        for name in ['Api', 'Worker', 'Refresher', 'Migration', 'Bootstrap']:
            env = {item['Name']: item['Value'] for item in workloads['Resources'][name + 'Task']['Properties']['ContainerDefinitions'][0]['Environment']}
            self.assertEqual('false', env['STAFF_AUTH_ENABLED'])
        self.assertEqual('disabled-pending-C4.2b', self.template['Outputs']['ApplicationStaffAuthentication']['Value'])


class StaffParameterTests(unittest.TestCase):
    def build(self, **overrides):
        values = dict(account_id='123456789012', domain_prefix='furaia-staging-review', callback_url='https://review.staging.example.org/auth/callback', logout_url='https://review.staging.example.org/signed-out')
        values.update(overrides)
        return PARAMETERS.build_parameters(**values)

    def test_preserves_exact_reviewed_inputs_and_parameter_names(self):
        values = {item['ParameterKey']: item['ParameterValue'] for item in self.build()}
        self.assertEqual('123456789012', values['ExpectedAccountId'])
        self.assertEqual('furaia-staging-review', values['StaffDomainPrefix'])
        self.assertEqual('https://review.staging.example.org/auth/callback', values['StaffCallbackUrl'])
        template = json.loads((ROOT / 'infrastructure/cloudformation/staging-staff-identity.json').read_text())
        self.assertEqual(set(template['Parameters']), set(values))

    def test_rejects_invalid_account_ids(self):
        for value in ['123', ' 123456789012', '1234567890123', 123456789012, '12345678901x']:
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.build(account_id=value)

    def test_rejects_invalid_or_reserved_domain_prefixes(self):
        for value in ['', 'ab', '-furaia', 'furaia-', 'Furaia', 'x' * 64, 'furaia.cognito', 'furaia-amazon', 'aws-furaia', 'furaia-cognito']:
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.build(domain_prefix=value)

    def test_rejects_unsafe_or_unusable_redirect_urls(self):
        for value in ['http://review.example.org/', 'https://localhost/', 'https://127.0.0.1/', 'https://[::1]/', 'https://user:password@review.example.org/', 'https://review.example.org/#token', 'https://review.example.org/?return=evil', 'https://review.example.org/*', 'https://review..example.org/', 'https://-review.example.org/', 'https://review.example.org:65536/', 'https://review.example.org:8443/', 'https://review.example.org/%zz', 'https://review.example.org/\n', None]:
            for key in ['callback_url', 'logout_url']:
                with self.subTest(value=value, key=key), self.assertRaises(ValueError):
                    self.build(**{key: value})

    def test_cli_writes_json_once_and_refuses_to_replace_reviewed_file(self):
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / 'parameters.json'
            command = [sys.executable, str(SCRIPT), '--account-id', '123456789012', '--domain-prefix', 'furaia-staging-review', '--callback-url', 'https://review.staging.example.org/auth/callback', '--logout-url', 'https://review.staging.example.org/signed-out', '--output', str(output)]
            first = subprocess.run(command, capture_output=True, text=True, timeout=5)
            self.assertEqual(0, first.returncode, first.stderr)
            self.assertEqual(self.build(), json.loads(output.read_text()))
            before = output.read_bytes()
            second = subprocess.run(command, capture_output=True, text=True, timeout=5)
            self.assertNotEqual(0, second.returncode)
            self.assertEqual(before, output.read_bytes())

    def test_cli_invalid_input_cannot_create_deployment_file(self):
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / 'parameters.json'
            command = [sys.executable, str(SCRIPT), '--account-id', 'invalid', '--domain-prefix', 'furaia-staging-review', '--callback-url', 'https://review.staging.example.org/auth/callback', '--logout-url', 'https://review.staging.example.org/signed-out', '--output', str(output)]
            result = subprocess.run(command, capture_output=True, text=True, timeout=5)
            self.assertNotEqual(0, result.returncode)
            self.assertFalse(output.exists())


if __name__ == '__main__':
    unittest.main()
