<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Identity\Models\LegalEntity;
use Domain\Reconciliation\Services\ReconciliationRunner;
use Illuminate\Console\Command;

final class ReconcileRunCommand extends Command
{
    protected $signature = 'furaia:reconcile-run
        {--date= : YYYY-MM-DD, defaults to yesterday}
        {--currency=KES}
        {--legal-entity= : UUID, defaults to the first legal entity}';

    protected $description = 'Pull and ingest a provider statement through the reconciliation engine.';

    public function handle(ReconciliationRunner $runner): int
    {
        $date = (string) ($this->option('date') ?: now()->subDay()->toDateString());
        $currency = (string) $this->option('currency');

        if ($this->option('legal-entity') !== null) {
            $le = LegalEntity::query()->find((string) $this->option('legal-entity'));
        } else {
            $le = LegalEntity::query()->first();
        }

        if ($le === null) {
            $this->error('No legal entity found.');

            return self::FAILURE;
        }

        $result = $runner->run($le->id, $currency, new \DateTimeImmutable($date));
        $run = $result['run'];

        $this->table(['Field', 'Value'], [
            ['outcome', $result['outcome']],
            ['run_id', $run->id],
            ['state', $run->state],
            ['ingested', (string) $run->ingested_count],
            ['matched', (string) $run->matched_count],
            ['exceptions', (string) $run->exception_count],
            ['exception_value_minor', (string) $run->total_exceptions_value_minor],
            ['threshold_decision', (string) $run->threshold_decision],
            ['alert_state', $run->alert_state],
        ]);

        return self::SUCCESS;
    }
}
