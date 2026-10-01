<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Audit\Models\OutboxEvent;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Throwable;

final class PostgresOutboxWorker implements OutboxWorker
{
    public function __construct(
        private readonly OutboxConsumer $consumer,
        private readonly int $leaseSeconds = 300,
    ) {}

    public function runOnce(int $batchSize, int $maxAttempts): int
    {
        if ($batchSize < 1 || $maxAttempts < 1 || $this->leaseSeconds < 1) {
            throw new RuntimeException('Outbox batch size, max attempts and lease seconds must be positive.');
        }

        // Commit claims before invoking consumers. Expired and legacy leases
        // can be recovered; a fresh token fences every subsequent row update.
        $leases = DB::transaction(function () use ($batchSize, $maxAttempts): array {
            $rows = DB::table('outbox')
                ->where(function (Builder $query): void {
                    $query->where(function (Builder $pending): void {
                        $pending->where('status', 'PENDING')
                            ->whereRaw('available_at <= clock_timestamp()');
                    })->orWhere(function (Builder $leased): void {
                        $leased->where('status', 'LEASED')
                            ->where(function (Builder $expiry): void {
                                $expiry->whereNull('lease_expires_at')
                                    ->orWhereRaw('lease_expires_at <= clock_timestamp()');
                            });
                    });
                })
                ->orderBy('available_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($batchSize)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            $leases = [];
            foreach ($rows as $row) {
                $attempts = (int) $row->attempts;
                if ($attempts >= $maxAttempts) {
                    DB::table('outbox')->where('id', $row->id)->update([
                        'status' => 'DEAD_LETTERED',
                        'lease_token' => null,
                        'lease_expires_at' => null,
                    ]);

                    continue;
                }

                $token = Uuid::v7()->toRfc4122();
                DB::table('outbox')->where('id', $row->id)->update([
                    'status' => 'LEASED',
                    'attempts' => $attempts + 1,
                    'lease_token' => $token,
                    'lease_expires_at' => $this->expiry(),
                ]);
                $leases[] = ['id' => (string) $row->id, 'token' => $token, 'attempts' => $attempts + 1];
            }

            return $leases;
        });

        $dispatched = 0;
        foreach ($leases as $lease) {
            // Later rows in a batch may have expired while an earlier consumer
            // ran. Never dispatch or resurrect an already expired holding period.
            if ($this->owned($lease['id'], $lease['token'])->update([
                'lease_expires_at' => $this->expiry(),
            ]) !== 1) {
                continue;
            }

            /** @var OutboxEvent|null $event */
            $event = OutboxEvent::query()->find($lease['id']);
            if ($event === null) {
                continue;
            }

            try {
                $this->consumer->consume($event);
                $acknowledged = $this->owned($lease['id'], $lease['token'])->update([
                    'status' => 'PUBLISHED',
                    'published_at' => DB::raw('clock_timestamp()'),
                    'lease_token' => null,
                    'lease_expires_at' => null,
                ]);
                $dispatched += $acknowledged;
            } catch (Throwable $e) {
                $attempts = $lease['attempts'];
                $dead = $attempts >= $maxAttempts;
                // Use this holding period's attempt count, never a refreshed
                // replacement worker's count. Both transitions require ownership.
                $this->owned($lease['id'], $lease['token'])->update([
                    'status' => $dead ? 'DEAD_LETTERED' : 'PENDING',
                    'available_at' => $dead
                        ? DB::raw('clock_timestamp()')
                        : DB::raw('clock_timestamp() + '.min(60, 2 ** min($attempts, 6))." * interval '1 second'"),
                    'lease_token' => null,
                    'lease_expires_at' => null,
                ]);
                report($e);
            }
        }

        return $dispatched;
    }

    private function owned(string $id, string $token): Builder
    {
        return DB::table('outbox')->where('id', $id)
            ->where('status', 'LEASED')->where('lease_token', $token)
            ->whereRaw('lease_expires_at > clock_timestamp()');
    }

    private function expiry(): Expression
    {
        return DB::raw('clock_timestamp() + '.$this->leaseSeconds." * interval '1 second'");
    }
}
