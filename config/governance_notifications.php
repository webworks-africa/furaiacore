<?php

declare(strict_types=1);

return [
    // Enables only the explicitly requested staging probe, not CloudWatch actions.
    'staging_probe_enabled' => (bool) env('GOVERNANCE_SNS_STAGING_PROBE_ENABLED', false),
    'topic_arn' => (string) env('GOVERNANCE_SNS_TOPIC_ARN', ''),
    'region' => (string) env('AWS_REGION', 'af-south-1'),
];
