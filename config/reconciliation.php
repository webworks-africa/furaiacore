<?php

declare(strict_types=1);

return [
    'warn_threshold_minor' => (int) env('RECON_WARN_THRESHOLD_MINOR', 10_000),
    'breach_threshold_minor' => (int) env('RECON_BREACH_THRESHOLD_MINOR', 100_000),
];
