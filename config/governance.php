<?php

declare(strict_types=1);

return [
    /*
     * Flag key as it appears in the source (AWS AppConfig configuration
     * profile monetary-flags under application furaia, environment
     * staging or production).
     */
    'money_writes_flag_key' => 'furaia.money_writes_enabled',

    /*
     * Maximum age in seconds of a snapshot that may authorize new
     * money writes. Measured from the last successful upstream
     * validation, never from a local cache read.
     *
     * The AppConfig poll target is 30 seconds. The maximum is 90
     * seconds, which allows for polling delay while bounding how long
     * a stale true can authorize writes.
     *
     * This is the single authoritative value. The AppConfig adapter
     * and the gate both read governance.appconfig.max_snapshot_age_seconds
     * below; this key is retained as the environment variable name and
     * as the value used by the local ConfigFileFlagSource.
     */
    'money_writes_max_age_seconds' => (int) env('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS', 90),

    /*
     * Local development only. Ignored when a FlagSource adapter for
     * AWS AppConfig is bound (staging and production). Set to true to
     * allow money writes in local development; false to simulate the
     * flag being off.
     */
    'money_writes_enabled' => (bool) env('GOVERNANCE_MONEY_WRITES_ENABLED', true),

    /*
     * AWS AppConfig source for the money-writes flag.
     *
     * Used when the environment is staging or production. In local and
     * testing, ConfigFileFlagSource is bound instead and these values
     * are unused.
     *
     * application   AppConfig application name.
     * environment   AppConfig environment name. Must be supplied by the
     *               deployment; the default of 'staging' is a safety
     *               default, not a production value. Production must
     *               set APPCONFIG_ENVIRONMENT=production.
     * region        AWS region for the AppConfig Data API. ECS supplies
     *               AWS_REGION through the task definition; the default
     *               is af-south-1, which is the region named for RDS in
     *               C4.
     * profile       AppConfig configuration profile name.
     * flag_key      The key inside the profile JSON whose boolean value
     *               is the money-writes flag. Must match
     *               governance.money_writes_flag_key above; they are
     *               the same flag by design.
     * poll_seconds  The poll interval the adapter requests and reports
     *               as the target. The adapter does not sleep on this
     *               value; it is informational. Background polling
     *               belongs to C3.1/C4.
     * max_snapshot_age_seconds
     *               Maximum age in seconds of a snapshot that may
     *               authorize money writes. This is the authoritative
     *               value the gate reads. It is intentionally the same
     *               as governance.money_writes_max_age_seconds and is
     *               defined once, from the same environment variable,
     *               so the two can never drift.
     *
     * Credentials are not configured here. The AWS SDK resolves them
     * from its default provider chain; in ECS that is the task role.
     * No access key, secret, or role name belongs in this file.
     */
    'appconfig' => [
        'application' => 'furaia',
        'environment' => (string) env('APPCONFIG_ENVIRONMENT', 'staging'),
        'region' => (string) env('AWS_REGION', 'af-south-1'),
        'profile' => 'monetary-flags',
        'flag_key' => 'furaia.money_writes_enabled',
        'poll_seconds' => 30,
        'max_snapshot_age_seconds' => (int) env('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS', 90),
    ],
];
