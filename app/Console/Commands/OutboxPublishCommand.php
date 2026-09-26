<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Audit\Contracts\OutboxWorker;
use Illuminate\Console\Command;

final class OutboxPublishCommand extends Command
{
    protected $signature = 'furaia:outbox-publish
        {--batch=50 : Number of pending events to lease per run}
        {--max-attempts=8 : Attempts before dead-letter}
        {--loop : Keep running until Ctrl+C}';

    protected $description = 'Lease and dispatch pending outbox events to the configured consumer.';

    public function handle(OutboxWorker $worker): int
    {
        $batch = max(1, (int) $this->option('batch'));
        $maxAttempts = max(1, (int) $this->option('max-attempts'));

        do {
            $dispatched = $worker->runOnce($batch, $maxAttempts);

            if (! $this->option('loop')) {
                $this->info("Dispatched {$dispatched} event(s).");

                return self::SUCCESS;
            }

            if ($dispatched === 0) {
                sleep(1);
            }
        } while (true);
    }
}
