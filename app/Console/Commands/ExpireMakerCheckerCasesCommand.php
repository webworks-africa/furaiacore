<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Staff\Services\MakerCheckerService;
use Illuminate\Console\Command;

final class ExpireMakerCheckerCasesCommand extends Command
{
    protected $signature = 'furaia:expire-maker-checker-cases';

    protected $description = 'Expire maker-checker cases past their due date.';

    public function handle(MakerCheckerService $service): int
    {
        $count = $service->expireDueCases();
        $this->info("Expired {$count} case(s).");

        return self::SUCCESS;
    }
}
