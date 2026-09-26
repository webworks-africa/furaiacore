<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Audit\Models\OutboxEvent;
use Symfony\Component\Uid\Uuid;

final class PostgresOutboxPublisher implements OutboxPublisher
{
    public function enqueue(
        string $eventType,
        string $aggregateKind,
        string $aggregateId,
        int $aggregateVersion,
        array $payload,
    ): string {
        $eventId = Uuid::v7()->toRfc4122();

        OutboxEvent::create([
            'event_id' => $eventId,
            'event_type' => $eventType,
            'aggregate_kind' => $aggregateKind,
            'aggregate_id' => $aggregateId,
            'aggregate_version' => $aggregateVersion,
            'payload' => $payload,
            'status' => 'PENDING',
            'attempts' => 0,
            'available_at' => now(),
        ]);

        return $eventId;
    }
}
