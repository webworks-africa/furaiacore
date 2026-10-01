<?php

declare(strict_types=1);

return [
    // Must exceed the bounded consumer duration. Delivery remains at-least-once.
    'lease_seconds' => (int) env('OUTBOX_LEASE_SECONDS', 300),
];
