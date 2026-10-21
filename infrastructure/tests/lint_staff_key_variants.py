"""Lint both sharing branches with synthetic typed inputs. Never deployment parameters."""
import json
import itertools
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
PER_VARIANT_TIMEOUT_SECONDS = 120
# Eight foundation combinations plus four workload combinations, each bounded.
VARIANT_COUNT = 12
RUNNER_TIMEOUT_SECONDS = VARIANT_COUNT * PER_VARIANT_TIMEOUT_SECONDS + 60


def main():
    account = '123456789012'
    region = 'af-south-1'
    key_id = '11111111-2222-3333-4444-555555555555'
    arn = 'arn:aws:'
    inputs = {
        'ExpectedAccountId': account,
        'AvailabilityZones': [region + 'a', region + 'b'],
        'RelayAmi': 'ami-00000000', 'DbEngineVersion': '17.1', 'RedisEngineVersion': '7.1',
        'S3PrefixListId': 'pl-00000000',
        'ReviewerHostname': 'review.validation.example.org', 'ReviewerCertificateId': key_id,
        'ImageUri': account + '.dkr.ecr.' + region + '.amazonaws.com/validation@sha256:' + 'a' * 64,
        'StaffPoolId': 'af-south-1_ValidationOnly', 'StaffKeyKmsKeyId': key_id,
        'StaffKeyReaderRoleName': 'validation-api-role',
        'StaffSessionInvokerRoleName': 'validation-api-role', 'StaffSessionEndpointId': 'vpce-00000001',
        'Cluster': arn + 'ecs:' + region + ':' + account + ':cluster/validation',
        'AppA': 'subnet-00000001', 'AppB': 'subnet-00000002',
        'Targets': arn + 'elasticloadbalancing:' + region + ':' + account + ':targetgroup/validation/0000000000000000',
        'LogGroup': '/furaia/validation', 'DbHost': 'database.example.test', 'RedisHost': 'redis.example.test',
        'KeyArn': arn + 'kms:' + region + ':' + account + ':key/' + key_id,
        'RepositoryArn': arn + 'ecr:' + region + ':' + account + ':repository/validation',
        'AppConfigApplicationId': 'validation', 'AppConfigEnvironmentId': 'validation', 'AppConfigProfileId': 'validation',
    }
    for name in ['ApiSg', 'WorkerSg', 'RefresherSg', 'MigrationSg']:
        inputs[name] = 'sg-00000001'
    for name in ['AppDbSecret', 'MigratorSecret', 'RedisSecret', 'AppKeySecret', 'FakeRailSecret', 'DbAdminSecretArn']:
        inputs[name] = arn + 'secretsmanager:' + region + ':' + account + ':secret:validation-' + name + '-123456'
    completed = 0
    with tempfile.TemporaryDirectory(prefix='furaia-lint-only-') as directory:
        for filename in ['staging-foundation.json', 'staging-workloads.json']:
            template_path = ROOT / 'infrastructure/cloudformation' / filename
            template = json.loads(template_path.read_text())
            for enabled, session_enabled, https_enabled in itertools.product([False, True], [False, True], [False, True] if filename == 'staging-foundation.json' else [False]):
                completed += 1
                print(f'Lint variant {completed}/{VARIANT_COUNT}: {filename}; keys={enabled}, session={session_enabled}, HTTPS={https_enabled}', flush=True)
                values = []
                for name, definition in template['Parameters'].items():
                    if name == 'ReviewerHttpsEnabled':
                        value = str(https_enabled).lower()
                    elif not https_enabled and name in ['ReviewerHostname', 'ReviewerCertificateId']:
                        value = ''
                    elif name in ['StaffKeysEnabled', 'StaffKeyReadsEnabled']:
                        value = str(enabled).lower()
                    elif name in ['StaffSessionInvokeEnabled', 'StaffSessionBrokerEnabled']:
                        value = str(session_enabled).lower()
                    elif not session_enabled and name in ['StaffSessionInvokerRoleName', 'StaffSessionEndpointId']:
                        value = ''
                    elif not enabled and name in ['StaffPoolId', 'StaffKeyKmsKeyId', 'StaffKeyReaderRoleName']:
                        value = ''
                    elif name in inputs:
                        value = inputs[name]
                    elif 'Default' in definition:
                        value = definition['Default']
                    else:
                        raise ValueError('Missing synthetic lint input ' + name)
                    values.append({'ParameterKey': name, 'ParameterValue': value})
                parameters = Path(directory) / 'lint-only.json'
                parameters.write_text(json.dumps(values), encoding='utf-8')
                # Positional template avoids cfn-lint's -t/parameter-files mutually exclusive CLI group.
                subprocess.run([sys.executable, '-c', 'from cfnlint.runner import main; main()',
                                '-r', region, '--parameter-files', str(parameters), '--', str(template_path)],
                               cwd=ROOT, check=True, timeout=PER_VARIANT_TIMEOUT_SECONDS)
    if completed != VARIANT_COUNT:
        raise RuntimeError('Variant inventory changed; update the bounded runner budget.')
    print('All key-sharing/session-invocation/private-HTTPS combinations lint passed with synthetic inputs. No AWS calls or deployment files created.')


if __name__ == '__main__':
    main()
