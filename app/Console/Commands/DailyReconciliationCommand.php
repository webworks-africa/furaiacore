<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Identity\Models\LegalEntity;
use Domain\Reconciliation\Contracts\DailyReconciliationService;
use Illuminate\Console\Command;

final class DailyReconciliationCommand extends Command
{
    protected $signature = 'furaia:reconcile-daily {--date= : YYYY-MM-DD, defaults to yesterday} {--currency=KES}';

    protected $description = 'Compute the daily reconciliation equation and safeguarding tie-out.';

    public function handle(DailyReconciliationService $service): int
    {
        $le = LegalEntity::query()->first();

        if ($le === null) {
            $this->error('No legal entity found. Run `php artisan db:seed --force` first.');

            return self::FAILURE;
        }

        $date = (string) ($this->option('date') ?: now()->subDay()->toDateString());
        $currency = (string) $this->option('currency');

        $result = $service->compute($le->id, $currency, $date);

        $rows = [];
        foreach ($result as $k => $v) {
            $rows[] = [$k, is_bool($v) ? ($v ? 'true' : 'false') : (string) $v];
        }
        $this->table(['Field', 'Value'], $rows);

        return $result['reconciled'] ? self::SUCCESS : self::FAILURE;
    }
}
