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
        $date = (string) ($this->option('date') ?: now()->subDay()->toDateString());
        $currency = (string) $this->option('currency');
        $le = LegalEntity::query()->firstOrFail();

        $result = $service->compute($le->id, $currency, $date);

        $this->table(
            ['Field', 'Value'],
            collect($result)->map(fn ($v, $k) => [$k, is_bool($v) ? ($v ? 'true' : 'false') : (string) $v])->values(),
        );

        return $result['reconciled'] ? self::SUCCESS : self::FAILURE;
    }
}