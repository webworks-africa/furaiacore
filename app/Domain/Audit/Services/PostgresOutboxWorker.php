<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Audit\Models\OutboxEvent;
use Illuminate\Support\Facades\DB;

final class PostgresOutboxWorker implements OutboxWorker
{
    public function __construct(
        private readonly OutboxConsumer $consumer,
    ) {}

    public function runOnce(int $batchSize, int $maxAttempts): int
    {
        $dispatched = 0;

        // Lease a batch inside a short transaction so other workers skip
        // these rows. Committed before dispatch, so a crash mid-dispatch
        // leaves them LEASED and they become eligible again on the next run.
        $leases = DB::transaction(function () use ($batchSize): array {
            $rows = DB::table('outbox')
                ->where('status', 'PENDING')
                ->where('available_at', '<=', now())
                ->orderBy('available_at')
                ->orderBy('created_at')
                ->limit($batchSize)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return [];
            }

            $ids = $rows->pluck('id')->all();

            DB::table('outbox')
                ->whereIn('id', $ids)
                ->update([
                    'status' => 'LEASED',
                    'attempts' => DB::raw('attempts + 1'),
                ]);

            /** @var list<array{id: string}> $result */
            $result = array_map(fn ($row) => ['id' => (string) $row->id], $rows->all());

            return $result;
        });

        foreach ($leases as $lease) {
            /** @var OutboxEvent|null $event */
            $event = OutboxEvent::query()->find($lease['id']);

            if ($event === null) {
                continue;
            }

            try {
                $this->consumer->consume($event);

                DB::table('outbox')
                    ->where('id', $event->id)
                    ->where('status', 'LEASED')
                    ->update([
                        'status' => 'PUBLISHED',
                        'published_at' => now(),
                    ]);

                $dispatched++;
            } catch (\Throwable $e) {
                $event->refresh();
                $attempts = (int) $event->attempts;

                if ($attempts >= $maxAttempts) {
                    DB::table('outbox')
                        ->where('id', $event->id)
                        ->update([
                            'status' => 'DEAD_LETTERED',
                            'available_at' => now(),
                        ]);
                } else {
                    DB::table('outbox')
                        ->where('id', $event->id)
                        ->update([
                            'status' => 'PENDING',
                            'available_at' => now()->addSeconds(min(60, 2 ** $attempts)),
                        ]);
                }

                report($e);
            }
        }

        return $dispatched;
    }
}
