<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Transactions\Services\HoldExpiryService;
use Illuminate\Console\Command;

final class HoldExpiryCommand extends Command
{
    protected $signature = 'furaia:expire-holds';

    protected $description = 'Expire ACTIVE holds past their due date unless a rail instruction blocks it.';

    public function handle(HoldExpiryService $service): int
    {
        $count = $service->expireDue();
        $this->info("Expired {$count} hold(s).");

        return self::SUCCESS;
    }
}
