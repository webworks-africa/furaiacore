<?php

use App\Providers\AppServiceProvider;
use App\Providers\DomainServiceProvider;
use App\Providers\GovernanceNotificationServiceProvider;
use App\Providers\StaffKeyDistributionServiceProvider;

return [
    AppServiceProvider::class,
    AppServiceProvider::class,
    DomainServiceProvider::class,
    GovernanceNotificationServiceProvider::class,
    StaffKeyDistributionServiceProvider::class,
];
