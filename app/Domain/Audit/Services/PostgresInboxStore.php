<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\InboxStore;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostgresInboxStore implements InboxStore
{
    public function claim(string $consumer, string $eventId): bool
    {
        $inserted = DB::table('inbox')->insertOrIgnore([
            'id' => Uuid::v7()->toRfc4122(),
            'consumer' => $consumer,
            'event_id' => $eventId,
            'processed_at' => now(),
        ]);

        return $inserted === 1;
    }
}
