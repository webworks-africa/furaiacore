<?php

declare(strict_types=1);

return [
    /*
     * When false, SandboxAuthMiddleware is not registered and every
     * customer route fails closed because there is no authenticated
     * principal. Do not set this true outside isolated test or developer
     * environments.
     */
    'enabled' => (bool) env('SANDBOX_AUTH_ENABLED', false),

    'portal_enabled' => (bool) env('SANDBOX_PORTAL_ENABLED', false),
    'portal_origin' => env('SANDBOX_PORTAL_ORIGIN'),

    /*
     * Token lifetime. Default is 24 hours. A short maximum is enforced in
     * the issuing service so a caller cannot mint a longer-lived token.
     */
    'default_ttl_hours' => (int) env('SANDBOX_AUTH_DEFAULT_TTL_HOURS', 24),
    'max_ttl_hours' => (int) env('SANDBOX_AUTH_MAX_TTL_HOURS', 72),

    /*
     * Refuse to enable sandbox auth in production. Any value other than
     * 'production' allows the flag to take effect.
     */
    'production_environment_name' => 'production',
];
