"""Offline IaC security contracts. No boto/AWS credentials or network calls."""
import json
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[2]

class StagingContracts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.foundation = json.loads((ROOT / 'infrastructure/cloudformation/staging-foundation.json').read_text())
        cls.workloads = json.loads((ROOT / 'infrastructure/cloudformation/staging-workloads.json').read_text())

    def test_isolated_subnets_have_no_internet_routes(self):
        resources = self.foundation['Resources']
        self.assertFalse(any(r['Type'] in ['AWS::EC2::InternetGateway', 'AWS::EC2::NatGateway', 'AWS::EC2::Route'] for r in resources.values()))
        for r in resources.values():
            if r['Type'] == 'AWS::EC2::Subnet':
                self.assertFalse(r['Properties']['MapPublicIpOnLaunch'])

    def test_database_is_private_encrypted_and_protected(self):
        p = self.foundation['Resources']['Database']['Properties']
        self.assertFalse(p['PubliclyAccessible'])
        for key in ['StorageEncrypted', 'DeletionProtection', 'MultiAZ', 'ManageMasterUserPassword']:
            self.assertTrue(p[key])
        self.assertGreaterEqual(p['BackupRetentionPeriod'], 7)
        self.assertEqual('1', self.foundation['Resources']['DbParameters']['Properties']['Parameters']['rds.force_ssl'])

    def test_redis_is_tls_authenticated_and_has_failover(self):
        p = self.foundation['Resources']['Redis']['Properties']
        for key in ['AtRestEncryptionEnabled', 'TransitEncryptionEnabled', 'AutomaticFailoverEnabled', 'MultiAZEnabled']:
            self.assertTrue(p[key])
        self.assertEqual(2, p['NumCacheClusters'])
        self.assertIn('resolve:secretsmanager', p['AuthToken']['Fn::Sub'])
        self.assertEqual('noeviction', self.foundation['Resources']['RedisParameters']['Properties']['Properties']['maxmemory-policy'])

    def test_access_is_fixed_api_tunnel_without_shell_or_data_access(self):
        resources = self.foundation['Resources']
        self.assertEqual('internal', resources['Alb']['Properties']['Scheme'])
        doc = resources['ApiTunnel']['Properties']['Content']
        self.assertEqual('Port', doc['sessionType'])
        self.assertEqual({'Fn::GetAtt': ['Alb', 'DNSName']}, doc['properties']['host'])
        self.assertEqual('80', doc['properties']['portNumber'])
        self.assertEqual({'localPortNumber'}, set(doc['parameters']))
        statements = resources['ReviewerPolicy']['Properties']['PolicyDocument']['Statement']
        self.assertEqual('ssm:StartSession', statements[0]['Action'])
        self.assertNotIn('ssm:SendCommand', json.dumps(statements))
        ingress = [r['Properties'] for r in resources.values() if r['Type'] == 'AWS::EC2::SecurityGroupIngress']
        self.assertFalse(any(x['FromPort'] == 22 for x in ingress))
        self.assertFalse(any('CidrIp' in x for x in ingress))
        for name in ['Database', 'Redis']:
            self.assertFalse(any(x['GroupId'] == {'Ref': name + 'Sg'} and x['SourceSecurityGroupId'] == {'Ref': 'RelaySg'} for x in ingress))

    def test_accounts_regions_and_activation_are_guarded(self):
        for template in [self.foundation, self.workloads]:
            self.assertIn('DedicatedAccount', template['Rules'])
            self.assertIn('CapeTown', template['Rules'])
        for name in ['ApiCount', 'WorkerCount', 'RefresherCount']:
            self.assertEqual(0, self.workloads['Parameters'][name]['Default'])
        self.assertIn('RuntimeAcceptance', self.workloads['Rules'])

    def test_roles_are_separate_and_only_refresher_reads_appconfig(self):
        resources = self.workloads['Resources']
        for name in ['Api', 'Worker', 'Refresher', 'Migration', 'Bootstrap']:
            p = resources[name + 'Task']['Properties']
            self.assertEqual({'Fn::GetAtt': [name + 'ExecutionRole', 'Arn']}, p['ExecutionRoleArn'])
            self.assertEqual({'Fn::GetAtt': [name + 'TaskRole', 'Arn']}, p['TaskRoleArn'])
            if name != 'Refresher':
                self.assertNotIn('Policies', resources[name + 'TaskRole']['Properties'])
        self.assertIn('appconfig:GetLatestConfiguration', json.dumps(resources['RefresherTaskRole']))
        self.assertNotIn('sns:Publish', json.dumps(resources))

    def test_execution_secrets_do_not_leak_admin_or_migrator_to_api(self):
        resources = self.workloads['Resources']
        for name in ['Api', 'Worker', 'Refresher', 'Migration']:
            secret_statement = next(s for s in resources[name + 'ExecutionRole']['Properties']['Policies'][0]['PolicyDocument']['Statement'] if s['Action'] == 'secretsmanager:GetSecretValue')
            names = [x['Ref'] for x in secret_statement['Resource']]
            self.assertNotIn('DbAdminSecretArn', names)
            if name != 'Migration':
                self.assertNotIn('MigratorSecret', names)
            if name == 'Refresher':
                self.assertNotIn('AppDbSecret', names)
                self.assertNotIn('FakeRailSecret', names)

    def test_private_tasks_have_no_static_keys_and_keep_freshness_bound(self):
        resources = self.workloads['Resources']
        for name in ['Api', 'Worker', 'Refresher']:
            p = resources[name + 'Service']['Properties']
            self.assertEqual('DISABLED', p['NetworkConfiguration']['AwsvpcConfiguration']['AssignPublicIp'])
            self.assertFalse(p['EnableExecuteCommand'])
            c = resources[name + 'Task']['Properties']['ContainerDefinitions'][0]
            env = {v['Name']: v['Value'] for v in c['Environment']}
            self.assertEqual('90', env['GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS'])
            self.assertEqual('tls', env['REDIS_SCHEME'])
            self.assertEqual('verify-full', env['DB_SSLMODE'])
            self.assertEqual('false', env['GOVERNANCE_SNS_STAGING_PROBE_ENABLED'])
            self.assertEqual('Monolog\\Formatter\\JsonFormatter', env['LOG_STDERR_FORMATTER'])
            self.assertFalse({'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'DB_URL', 'REDIS_URL'} & set(env))
            self.assertEqual('1000:1000', c['User'])
            self.assertIn('HealthCheck', c)
            self.assertEqual('blocking', c['LogConfiguration']['Options']['mode'])

    def test_refresher_is_long_lived_and_worker_is_actual_outbox(self):
        resources = self.workloads['Resources']
        self.assertEqual(['refresher'], resources['RefresherTask']['Properties']['ContainerDefinitions'][0]['Command'])
        script = (ROOT / 'infrastructure/container/entrypoint.sh').read_text()
        self.assertIn('php artisan governance:refresh-flag &', script)
        self.assertNotIn('governance:refresh-flag --once', script)
        self.assertIn('furaia:outbox-publish', script)
        self.assertNotIn('queue:work', script)
        self.assertIn('timeout --signal=TERM --kill-after=5s 60s', script)

if __name__ == '__main__':
    unittest.main()
