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
     * This is the single authoritative value. The AppConfig adapter
     * and the gate both read governance.appconfig.max_snapshot_age_seconds
     * below; this key is retained as the environment variable name and
     * as the value used by the local ConfigFileFlagSource.
     */
    'money_writes_max_age_seconds' => (int) env('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS', 90),

    /*
     * Local development only. Ignored when a FlagSource adapter for
     * AWS AppConfig is bound (staging and production).
     */
    'money_writes_enabled' => (bool) env('GOVERNANCE_MONEY_WRITES_ENABLED', true),

    /*
     * AWS AppConfig source for the money-writes flag.
     *
     * In local and testing, ConfigFileFlagSource is bound and these
     * values are unused. In staging and production, the refresher
     * resolves AppConfigFlagSource and these values configure it.
     * API and worker processes use RedisBackedFlagSource and do not
     * reach AppConfig.
     *
     * Timeout and retry configuration
     * -------------------------------
     * refresh_timeout_seconds bounds ONE HTTP request to the AppConfig
     * Data API. connect_timeout_seconds bounds the TCP connect for
     * that request. max_attempts bounds how many times the SDK retries
     * a single logical call.
     *
     * These three values, together with the structure of a refresh
     * (one session start, one get, plus one session start and one get
     * on a rejected token), determine the maximum total refresh
     * duration that GovernanceRefresher computes at startup. The
     * refresher refuses to start unless
     * governance.refresher.lease_ttl_seconds exceeds that maximum plus
     * governance.refresher.lease_safety_margin_seconds. Do not change
     * these values without keeping that invariant true.
     *
     * max_attempts = 1 disables SDK-level retries. The refresher's
     * own loop retries with exponential backoff. Setting max_attempts
     * above 1 multiplies the worst-case refresh duration and must be
     * accounted for in the lease TTL.
     */
    'appconfig' => [
        'application' => 'furaia',
        'environment' => (string) env('APPCONFIG_ENVIRONMENT', 'staging'),
        'region' => (string) env('AWS_REGION', 'af-south-1'),
        'profile' => 'monetary-flags',
        'flag_key' => 'furaia.money_writes_enabled',

        'min_poll_seconds' => (int) env('GOVERNANCE_REFRESHER_MIN_POLL_SECONDS', 30),
        'max_snapshot_age_seconds' => (int) env('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS', 90),

        /*
         * Per-HTTP-request timeout, in seconds. Bounds one AppConfig
         * Data API call.
         */
        'refresh_timeout_seconds' => (int) env('GOVERNANCE_APPCONFIG_REFRESH_TIMEOUT_SECONDS', 10),

        /*
         * TCP connect timeout, in seconds.
         */
        'connect_timeout_seconds' => (int) env('GOVERNANCE_APPCONFIG_CONNECT_TIMEOUT_SECONDS', 3),

        /*
         * Number of attempts the AWS SDK makes for a single logical
         * call. 1 disables SDK retries. Values above 1 multiply the
         * worst-case refresh duration.
         */
        'max_attempts' => (int) env('GOVERNANCE_APPCONFIG_MAX_ATTEMPTS', 1),

        /*
         * Bounded read timeout, in milliseconds, for the Redis
         * snapshot store as seen by API and worker processes. The
         * actual bound is the read_timeout key on the governance
         * Redis connection in config/database.php; this value is
         * documentation and a source of truth.
         */
        'read_timeout_ms' => (int) env('GOVERNANCE_REDIS_READ_TIMEOUT_MS', 100),
    ],

    /*
     * Long-lived refresher process. Runs as a supervised command:
     * php artisan governance:refresh-flag
     */
    'refresher' => [
        'snapshot_key' => 'governance:money_writes:snapshot',
        'lease_key' => 'governance:money_writes:lease',

        /*
         * Lease TTL in seconds. Must exceed the maximum total refresh
         * duration (computed by GovernanceRefresher from the appconfig
         * timeout and retry values) plus lease_safety_margin_seconds.
         * The refresher refuses to start otherwise.
         */
        'lease_ttl_seconds' => (int) env('GOVERNANCE_REFRESHER_LEASE_TTL_SECONDS', 90),

        /*
         * Safety margin in seconds added to the maximum total refresh
         * duration when checking the lease TTL. Covers SDK-internal
         * processing, network jitter between the last byte and the
         * response, and clock resolution.
         */
        'lease_safety_margin_seconds' => (int) env('GOVERNANCE_REFRESHER_LEASE_SAFETY_MARGIN_SECONDS', 10),

        'reacquire_backoff_seconds' => (int) env('GOVERNANCE_REFRESHER_REACQUIRE_BACKOFF_SECONDS', 5),
        'clock_skew_tolerance_seconds' => (int) env('GOVERNANCE_REFRESHER_CLOCK_SKEW_TOLERANCE_SECONDS', 5),
    ],
];
