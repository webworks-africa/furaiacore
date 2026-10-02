"""Mandatory Linux container checks. Synthetic keys only; every container has no network."""
import argparse
import subprocess
import uuid

parser = argparse.ArgumentParser()
parser.add_argument('--image', required=True)
args = parser.parse_args()
ROOT = '/var/www/html/infrastructure/container/'
KEYDIR = '/var/run/furaia-staff-keys'
base = {
    'APP_ENV': 'staging', 'APP_DEBUG': 'false', 'AWS_REGION': 'af-south-1',
    'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI': '/test-only',
    'STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED': 'true',
    'STAFF_COGNITO_KEY_BUCKET_OWNER': '123456789012',
    'STAFF_COGNITO_KEY_BUCKET': 'furaia-staff-keys-123456789012-af-south-1',
    'STAFF_COGNITO_ISSUER': 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_TestPool',
    'STAFF_COGNITO_JWKS_BUNDLE_PATH': KEYDIR + '/cognito-jwks.json',
    'STAFF_COGNITO_JWKS_MAX_AGE_SECONDS': '3600',
}

def run(command, env=None, mount=None, entrypoint='php', deadline=35):
    name = 'furaia-key-container-' + uuid.uuid4().hex
    cmd = ['docker', 'run', '--rm', '--init', '--name', name, '--network=none', '--entrypoint', entrypoint]
    for key, value in (base if env is None else env).items():
        cmd += ['-e', key + '=' + value]
    if mount:
        cmd += ['--mount', mount]
    try:
        return subprocess.run(cmd + [args.image] + command, capture_output=True, text=True, timeout=deadline)
    finally:
        # A killed Docker client must not leave a worker test container running.
        subprocess.run(['docker', 'rm', '-f', name], capture_output=True, timeout=10)

def good(result):
    assert result.returncode == 0, result.stdout + result.stderr

for name in ['staff-keys-preflight.php', 'staff-keys-health.php']:
    good(run(['-l', ROOT + name]))
good(run([ROOT + 'staff-keys-preflight.php']))
# Real Laravel console boot without APP_KEY, DB, Redis or fake-rail secrets.
good(run(['/var/www/html/artisan', 'staff:refresh-cognito-keys', '--no-interaction']))
for key, value in [
    ('APP_ENV', 'production'), ('APP_DEBUG', 'true'), ('AWS_REGION', 'eu-west-1'),
    ('STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED', 'false'),
    ('STAFF_COGNITO_KEY_BUCKET_OWNER', 'not-an-account'),
    ('STAFF_COGNITO_KEY_BUCKET', 'other-bucket'),
    ('STAFF_COGNITO_ISSUER', 'https://wrong.example.test'),
    ('STAFF_COGNITO_JWKS_BUNDLE_PATH', '/tmp/keys.json'),
    ('STAFF_COGNITO_JWKS_MAX_AGE_SECONDS', '3601'),
    ('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', ''),
] + [(key, 'test-only') for key in ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN',
      'AWS_PROFILE', 'AWS_SHARED_CREDENTIALS_FILE', 'APP_KEY', 'DB_URL', 'DB_PASSWORD',
      'REDIS_URL', 'REDIS_PASSWORD', 'RAIL_FAKE_KEY_K1']]:
    result = run([ROOT + 'staff-keys-preflight.php'], {**base, key: value})
    assert result.returncode == 78, 'Preflight accepted invalid ' + key
    assert 'test-only' not in result.stderr, 'Preflight leaked a value'
assert run([ROOT + 'staff-keys-health.php']).returncode == 1

# Real public RSA fixture generated inside the image; no AWS, private key persisted or SDK fakes in production.
seed = r'''$key = openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
if ($key === false) exit(2); $details=openssl_pkey_get_details($key); if ($details === false) exit(3);
$b64=fn($v)=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
$bundle=['issuer'=>getenv('STAFF_COGNITO_ISSUER'),'fetched_at'=>time()+(int)getenv('TEST_KEY_DELTA'),
'keys'=>[['kid'=>'container-test','kty'=>'RSA','alg'=>'RS256','use'=>'sig','n'=>$b64($details['rsa']['n']),'e'=>$b64($details['rsa']['e'])]]];
if (file_put_contents(getenv('STAFF_COGNITO_JWKS_BUNDLE_PATH'),json_encode($bundle)) === false) exit(4);'''
volume = 'furaia-key-check-' + uuid.uuid4().hex
subprocess.run(['docker', 'volume', 'create', volume], check=True, capture_output=True, timeout=10)
mount = 'type=volume,source=' + volume + ',target=' + KEYDIR
try:
    # Dockerfile VOLUME initialization must preserve 0700/UID1000 on the named volume.
    good(run([ROOT + 'staff-keys-preflight.php'], mount=mount))
    good(run(['-r', seed], mount=mount))
    good(run([ROOT + 'staff-keys-health.php'], mount=mount + ',readonly'))
    denial = "$p=getenv('STAFF_COGNITO_JWKS_BUNDLE_PATH'); if (@file_put_contents($p,'overwrite') !== false) exit(1);"
    good(run(['-r', denial], mount=mount + ',readonly'))
    good(run([ROOT + 'staff-keys-health.php'], mount=mount + ',readonly'))
    good(run(['-r', seed], {**base, 'TEST_KEY_DELTA': '-3601'}, mount=mount))
    assert run([ROOT + 'staff-keys-health.php'], mount=mount + ',readonly').returncode == 1
finally:
    subprocess.run(['docker', 'volume', 'rm', volume], check=True, capture_output=True, timeout=10)

# Test-only PATH wrapper exercises the unchanged supervisor. Preflight is real PHP.
# SDK fetches are replaced here only, and production image has no fake transport selected.
helper = r'''set -euo pipefail
mkdir /tmp/key-test-bin
actual_php=$(command -v php)
export TEST_REAL_PHP="$actual_php"
"$actual_php" -r "$TEST_SEED"
cp /var/run/furaia-staff-keys/cognito-jwks.json /tmp/original-keys.json
cat > /tmp/key-test-bin/php <<'SH'
#!/bin/bash
if [[ "$1" == *staff-keys-preflight.php ]]; then exec "$TEST_REAL_PHP" "$@"; fi
printf '%s\n' "$*" > /tmp/fetch-arguments
if [[ "$TEST_MODE" == failure* ]]; then exit 1; fi
if [[ "$TEST_MODE" == success ]]; then exit 0; fi
echo $$ > /tmp/fetch-pid
exec /bin/sleep 120
SH
cat > /tmp/key-test-bin/sleep <<'SH'
#!/bin/bash
printf '%s\n' "$1" > /tmp/sleep-interval
exec /bin/sleep 120
SH
chmod 755 /tmp/key-test-bin/*
export PATH="/tmp/key-test-bin:$PATH"
/bin/bash /var/www/html/infrastructure/container/staff-keys.sh &
supervisor=$!
cleanup() { kill -TERM "$supervisor" 2>/dev/null || true; wait "$supervisor" || true; }
trap cleanup EXIT
# Every wait has an absolute bounded iteration count.
if [[ "$TEST_MODE" == terminate-fetch ]]; then
    for ((i=0;i<100;i++)); do [[ -f /tmp/fetch-pid ]] && break; /bin/sleep 0.05; done
    test -f /tmp/fetch-pid
    fetch_pid=$(cat /tmp/fetch-pid)
    cleanup
    ! kill -0 "$fetch_pid" 2>/dev/null
else
    for ((i=0;i<440;i++)); do [[ -f /tmp/sleep-interval ]] && break; /bin/sleep 0.05; done
    test -f /tmp/sleep-interval
    test "$(cat /tmp/sleep-interval)" = 60
    test "$(cat /tmp/fetch-arguments)" = 'artisan staff:refresh-cognito-keys --fetch --no-interaction'
    if [[ "$TEST_MODE" == timeout ]]; then
        ! kill -0 "$(cat /tmp/fetch-pid)" 2>/dev/null
    fi
    cmp /tmp/original-keys.json /var/run/furaia-staff-keys/cognito-jwks.json
    if [[ "$TEST_MODE" == failure-stale ]]; then
        if "$TEST_REAL_PHP" /var/www/html/infrastructure/container/staff-keys-health.php; then exit 1; fi
    else
        "$TEST_REAL_PHP" /var/www/html/infrastructure/container/staff-keys-health.php
    fi
    # Termination while sleeping also has to stop the child and finish normally.
    cleanup
fi
trap - EXIT
'''
for mode in ['success', 'failure', 'failure-stale', 'timeout', 'terminate-fetch']:
    result = run(['-c', helper], {**base, 'TEST_MODE': mode, 'TEST_SEED': seed, 'TEST_KEY_DELTA': '-3601' if mode == 'failure-stale' else '0'}, entrypoint='/bin/bash')
    good(result)
    if mode == 'success':
        assert 'refresh completed' in result.stdout
    elif mode in ['failure', 'failure-stale', 'timeout']:
        assert 'refresh failed' in result.stderr
print('Staff key container checks passed: guarded non-root receiver, read-only sharing, freshness and bounded supervision. No network enabled.')
