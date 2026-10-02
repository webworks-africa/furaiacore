<?php

declare(strict_types=1);

use Infrastructure\Staff\TrustedCognitoKeys;

require __DIR__.'/../../vendor/autoload.php';

// No application boot, SDK construction, timestamp restamping or network access.
try {
    $path = (string) getenv('STAFF_COGNITO_JWKS_BUNDLE_PATH');
    $issuer = (string) getenv('STAFF_COGNITO_ISSUER');
    $age = (string) getenv('STAFF_COGNITO_JWKS_MAX_AGE_SECONDS');
    if (preg_match('#^https://cognito-idp\.af-south-1\.amazonaws\.com/af-south-1_[A-Za-z0-9]+$#D', $issuer) !== 1
        || preg_match('/^[1-9][0-9]{0,3}$/D', $age) !== 1 || (int) $age > 3600
        || is_link($path)) {
        exit(1);
    }
    (new TrustedCognitoKeys($path, $issuer, (int) $age))->load(time());
    exit(0);
} catch (Throwable) {
    // Never disclose bundle bytes, SDK errors or token material in health output.
    exit(1);
}
