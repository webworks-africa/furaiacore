<?php

declare(strict_types=1);

// This container receives only public signing keys and ECS workload credentials.
$env = static fn (string $name): string => (string) getenv($name);
$failures = [];
foreach (['APP_ENV' => 'staging', 'APP_DEBUG' => 'false', 'AWS_REGION' => 'af-south-1',
    'STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED' => 'true',
    'STAFF_COGNITO_JWKS_BUNDLE_PATH' => '/var/run/furaia-staff-keys/cognito-jwks.json',
    'STAFF_COGNITO_JWKS_MAX_AGE_SECONDS' => '3600'] as $name => $expected) {
    if ($env($name) !== $expected) {
        $failures[] = $name;
    }
}
$owner = $env('STAFF_COGNITO_KEY_BUCKET_OWNER');
if (preg_match('/^[0-9]{12}$/D', $owner) !== 1) {
    $failures[] = 'STAFF_COGNITO_KEY_BUCKET_OWNER';
}
if ($env('STAFF_COGNITO_KEY_BUCKET') !== 'furaia-staff-keys-'.$owner.'-af-south-1') {
    $failures[] = 'STAFF_COGNITO_KEY_BUCKET';
}
if (preg_match('#^https://cognito-idp\.af-south-1\.amazonaws\.com/af-south-1_[A-Za-z0-9]+$#D', $env('STAFF_COGNITO_ISSUER')) !== 1) {
    $failures[] = 'STAFF_COGNITO_ISSUER';
}
if ($env('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI') === '' && $env('AWS_CONTAINER_CREDENTIALS_FULL_URI') === '') {
    $failures[] = 'ECS workload credentials';
}
foreach (['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'AWS_PROFILE', 'AWS_SHARED_CREDENTIALS_FILE',
    'APP_KEY', 'DB_URL', 'DB_PASSWORD', 'REDIS_URL', 'REDIS_PASSWORD', 'RAIL_FAKE_KEY_K1'] as $name) {
    if ($env($name) !== '') {
        $failures[] = $name.' must be absent';
    }
}
$directory = '/var/run/furaia-staff-keys';
if (is_link($directory) || ! is_dir($directory) || ! is_writable($directory)
    || ! function_exists('posix_geteuid') || posix_geteuid() !== 1000
    || (fileperms($directory) & 0777) !== 0700 || fileowner($directory) !== 1000) {
    $failures[] = 'private writable key volume owned by UID 1000';
}
if ($failures !== []) {
    fwrite(STDERR, 'Staff key receiver preflight failed: '.implode(', ', $failures).PHP_EOL);
    exit(78);
}
exit(0);
