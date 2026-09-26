<?php

declare(strict_types=1);

return [
    'driver' => env('RAIL_DRIVER', 'fake'),

    // Fake rail HMAC keys. Replace per environment. NEVER reuse in production.
    'fake_keys' => [
        'fake-k1' => env('RAIL_FAKE_KEY_K1', 'fake-secret-k1'),
        'fake-k2' => env('RAIL_FAKE_KEY_K2', 'fake-secret-k2'),
    ],

    'max_skew_seconds' => 300,

    'hold_default_expiry_minutes' => (int) env('RAIL_HOLD_EXPIRY_MINUTES', 30),
];
