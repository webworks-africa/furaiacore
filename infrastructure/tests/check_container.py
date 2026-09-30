"""Bounded container smoke checks. Never boots AWS clients or calls a service."""
import argparse
import subprocess

parser = argparse.ArgumentParser()
parser.add_argument('--image', required=True)
args = parser.parse_args()

def run(command, environment=None):
    cmd = ['docker', 'run', '--rm', '--init', '--network=none', '--entrypoint', 'php']
    for key, value in (environment or {}).items():
        cmd.extend(['-e', key + '=' + value])
    cmd += [args.image] + command
    return subprocess.run(cmd, capture_output=True, text=True, timeout=30)

for path in ['preflight.php', 'health.php', 'bootstrap-db.php']:
    result = run(['-l', '/var/www/html/infrastructure/container/' + path])
    assert result.returncode == 0, result.stdout + result.stderr
result = run(['-r', "foreach (['pdo_pgsql','redis','pcntl','posix','bcmath','mbstring'] as $e) { if (!extension_loaded($e)) exit(1); } if (posix_geteuid() !== 1000) exit(2);"])
assert result.returncode == 0, 'Extensions or non-root identity missing'
base = {'APP_ENV':'staging','APP_DEBUG':'false','APP_KEY':'a'*32,'AWS_REGION':'af-south-1','DB_HOST':'db.example.test','DB_DATABASE':'furaia','DB_USERNAME':'furaia_app','DB_PASSWORD':'test-only','REDIS_HOST':'redis.example.test','REDIS_PASSWORD':'test-only','RAIL_FAKE_KEY_K1':'test-only','DB_SSLMODE':'verify-full','REDIS_SCHEME':'tls','GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS':'90','APPCONFIG_ENVIRONMENT':'staging','AWS_CONTAINER_CREDENTIALS_RELATIVE_URI':'/test-only'}
script = '/var/www/html/infrastructure/container/preflight.php'
assert run([script,'api'],base).returncode == 0
assert run([script,'unknown'],base).returncode == 78
for key, value in [('APP_ENV','production'),('APP_DEBUG','true'),('DB_USERNAME','furaia_migrator'),('DB_SSLMODE','prefer'),('REDIS_SCHEME','tcp'),('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS','91'),('AWS_ACCESS_KEY_ID','test-only'),('DB_URL','pgsql://test'),('REDIS_URL','redis://test'),('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI','')]:
    env = {**base, key:value}
    result = run([script,'api'],env)
    assert result.returncode == 78, 'Preflight accepted invalid ' + key
for mode in ['worker','refresher']:
    assert run([script,mode],base).returncode == 0
    assert run(['/var/www/html/infrastructure/container/health.php',mode]).returncode == 1
assert run([script,'migrate'],{**base,'DB_USERNAME':'furaia_migrator'}).returncode == 0
print('Container checks passed: PHP syntax, extensions, UID, preflight boundaries and missing-heartbeat rejection. No network enabled.')

for delta, expected in [(0, 0), (-241, 1), (30, 1)]:
    code = "file_put_contents('/var/www/html/storage/worker.heartbeat', (string)(time() + " + str(delta) + ")); $argv=['health','worker']; require '/var/www/html/infrastructure/container/health.php';"
    assert run(['-r', code]).returncode == expected
code = "file_put_contents('/var/www/html/storage/refresher.pid', (string)getmypid()); $argv=['health','refresher']; require '/var/www/html/infrastructure/container/health.php';"
assert run(['-r',code]).returncode == 0
print('Current, stale and future worker heartbeat checks and live refresher PID check passed.')
