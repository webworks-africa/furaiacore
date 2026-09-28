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
     * money writes. Measured from the last successful upstream refresh,
     * never from a local cache read.
     *
     * The AppConfig poll target is 30 seconds. The maximum is 90
     * seconds, which allows for polling delay while bounding how long
     * a stale true can authorize writes.
     */
    'money_writes_max_age_seconds' => (int) env('GOVERNANCE_MONEY_WRITES_MAX_AGE_SECONDS', 90),

    /*
     * Local development only. Ignored when a FlagSource adapter for
     * AWS AppConfig is bound (staging and production). Set to true to
     * allow money writes in local development; false to simulate the
     * flag being off.
     */
    'money_writes_enabled' => (bool) env('GOVERNANCE_MONEY_WRITES_ENABLED', true),
];
