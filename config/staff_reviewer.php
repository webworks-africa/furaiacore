<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('STAFF_REVIEWER_ENABLED', false),
    'origin' => (string) env('STAFF_REVIEWER_ORIGIN', ''),
    'cognito_origin' => (string) env('STAFF_REVIEWER_COGNITO_ORIGIN', ''),
];
