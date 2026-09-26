<?php

declare(strict_types=1);

namespace Domain\Audit\Contracts;

interface AuditSink
{
    /**
     * @param  array<string, mixed>  $redactedMetadata
     */
    public function append(
        string $eventType,
        string $actorKind,
        ?string $actorId,
        string $resourceKind,
        ?string $resourceId,
        ?string $requestId,
        string $outcome,
        array $redactedMetadata,
    ): void;
}
