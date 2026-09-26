<?php

declare(strict_types=1);

namespace Domain\Audit\Contracts;

interface OutboxPublisher
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(
        string $eventType,
        string $aggregateKind,
        string $aggregateId,
        int $aggregateVersion,
        array $payload,
    ): string;
}
