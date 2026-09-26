<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Models\AuditEvent;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostgresAuditSink implements AuditSink
{
    public function append(
        string $eventType,
        string $actorKind,
        ?string $actorId,
        string $resourceKind,
        ?string $resourceId,
        ?string $requestId,
        string $outcome,
        array $redactedMetadata,
    ): void {
        $previous = DB::table('audit_events')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->value('hash');

        $payload = json_encode([
            'event_type' => $eventType,
            'actor_kind' => $actorKind,
            'actor_id' => $actorId,
            'resource_kind' => $resourceKind,
            'resource_id' => $resourceId,
            'request_id' => $requestId,
            'outcome' => $outcome,
            'redacted_metadata' => $redactedMetadata,
        ], JSON_THROW_ON_ERROR);

        $chain = $previous === null ? $payload : $payload.'|'.$previous;
        $hash = hash('sha256', $chain);

        AuditEvent::create([
            'id' => Uuid::v7()->toRfc4122(),
            'event_type' => $eventType,
            'actor_kind' => $actorKind,
            'actor_id' => $actorId,
            'resource_kind' => $resourceKind,
            'resource_id' => $resourceId,
            'request_id' => $requestId,
            'outcome' => $outcome,
            'redacted_metadata' => $redactedMetadata,
            'previous_hash' => $previous,
            'hash' => $hash,
            'occurred_at' => now(),
        ]);
    }
}
