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
        DB::transaction(function () use (
            $eventType, $actorKind, $actorId, $resourceKind,
            $resourceId, $requestId, $outcome, $redactedMetadata,
        ): void {
            // Database-scoped transaction lock also covers an empty chain. It is
            // retained until the outer business transaction commits or rolls back.
            DB::select('SELECT pg_advisory_xact_lock(1179992641, 1096107081)');
            $head = DB::table('audit_events')->orderByDesc('chain_position')->first();
            $previous = $head === null ? null : (string) $head->hash;
            $position = $head === null ? 1 : (int) $head->chain_position + 1;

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
                'chain_position' => $position,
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
        });
    }
}
