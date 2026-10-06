<?php

declare(strict_types=1);

// Cognito preparation settings; HTTP additionally requires the guarded staff_auth opt-in.
return [
    'key_distribution_enabled' => (bool) env('STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED', false),
    'key_bucket' => (string) env('STAFF_COGNITO_KEY_BUCKET', ''),
    'key_bucket_owner' => (string) env('STAFF_COGNITO_KEY_BUCKET_OWNER', ''),
    'session_transport' => (string) env('STAFF_COGNITO_SESSION_TRANSPORT', 'direct'),
    'session_broker_enabled' => (bool) env('STAFF_COGNITO_SESSION_BROKER_ENABLED', false),
    'session_broker_account' => (string) env('STAFF_COGNITO_SESSION_BROKER_ACCOUNT', ''),
    'session_broker_arn' => (string) env('STAFF_COGNITO_SESSION_BROKER_ARN', ''),
    'session_check_enabled' => (bool) env('STAFF_COGNITO_SESSION_CHECK_ENABLED', false),
    'issuer' => (string) env('STAFF_COGNITO_ISSUER', ''),
    'client_id' => (string) env('STAFF_COGNITO_CLIENT_ID', ''),
    'jwks_bundle_path' => (string) env('STAFF_COGNITO_JWKS_BUNDLE_PATH', ''),
    'jwks_max_age_seconds' => (int) env('STAFF_COGNITO_JWKS_MAX_AGE_SECONDS', 3600),
];
