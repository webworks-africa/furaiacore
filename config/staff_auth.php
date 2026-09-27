<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('STAFF_AUTH_ENABLED', false),
    'default_ttl_hours' => (int) env('STAFF_AUTH_DEFAULT_TTL_HOURS', 8),
    'max_ttl_hours' => (int) env('STAFF_AUTH_MAX_TTL_HOURS', 24),
];
