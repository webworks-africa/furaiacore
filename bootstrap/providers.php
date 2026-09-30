<?php

use App\Providers\AppServiceProvider;
use App\Providers\DomainServiceProvider;
use App\Providers\GovernanceNotificationServiceProvider;

return [
    AppServiceProvider::class,
    AppServiceProvider::class,
    DomainServiceProvider::class,
    GovernanceNotificationServiceProvider::class,
];
