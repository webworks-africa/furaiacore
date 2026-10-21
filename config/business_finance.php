<?php

declare(strict_types=1);

return [
    // Local sandbox only. Production customer/public deployment remains separate work.
    'recipient_access_enabled' => env('BF_RECIPIENT_ACCESS_ENABLED', false),
    'public_ip_limit' => 60,
    'public_token_limit' => 20,
    'public_decision_limit' => 5,
];
