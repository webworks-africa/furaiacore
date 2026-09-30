<?php

declare(strict_types=1);

// Container-only, no Laravel boot, no network calls and no secret output.
$mode = $argv[1] ?? '';
if (! in_array($mode, ['api', 'worker', 'refresher', 'migrate'], true)) {
    fwrite(STDERR, "Unknown workload\n");
    exit(78);
}

$required = ['APP_KEY', 'AWS_REGION'];

if ($mode === 'refresher') {
    $required = array_merge($required, ['REDIS_HOST', 'REDIS_PASSWORD']);
} else {
    $required = array_merge($required, ['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);

    if ($mode !== 'migrate') {
        $required = array_merge($required, ['REDIS_HOST', 'REDIS_PASSWORD', 'RAIL_FAKE_KEY_K1']);
    }
}

$failures = [];

foreach ($required as $name) {
    if (getenv($name) === false || getenv($name) === '') {
        $failures[] = 'Missing '.$name;
    }
}

$expectedUser = $mode === 'migrate' ? 'furaia_migrator' : 'furaia_app';

if ($mode !== 'refresher' && getenv('DB_USERNAME') !== $expectedUser) {
    $failures[] = 'Database role does not match workload';
}

if (getenv('APP_ENV') !== 'staging' || getenv('APP_DEBUG') !== 'false'
    || getenv('AWS_REGION') !== 'af-south-1') {
    $failures[] = 'Staging environment boundary is invalid';
}

foreach (['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'DB_URL', 'REDIS_URL'] as $name) {
    if (getenv($name) !== false && getenv($name) !== '') {
        $failures[] = 'Forbidden override '.$name;
    }
}

if ($mode !== 'refresher' && getenv('DB_SSLMODE') !== 'verify-full') {
    $failures[] = 'PostgreSQL TLS verification is required';
}

if ($mode !== 'migrate' && getenv('REDIS_SCHEME') !== 'tls') {
    $failures[] = 'Redis TLS is required';
}

if (getenv('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS') !== '90'
    || getenv('APPCONFIG_ENVIRONMENT') !== 'staging') {
    $failures[] = 'Governance staging or freshness boundary is invalid';
}

if ($mode !== 'migrate' && ! getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI')
    && ! getenv('AWS_CONTAINER_CREDENTIALS_FULL_URI')) {
    $failures[] = 'ECS workload credentials are required';
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures).PHP_EOL);
    exit(78);
}
