<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Staff\Exceptions\ExceptionResolutionConflict;
use Illuminate\Support\Facades\DB;

final class ResolveReconciliationException
{
    public function __construct(
        private readonly AuditSink $audit,
    ) {}

    /**
     * Apply a resolution to a reconciliation exception. The payload is the
     * frozen snapshot captured at propose time.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload, string $resolverId): array
    {
        $exceptionId = (string) ($payload['exception_id'] ?? '');

        if ($exceptionId === '') {
            throw new \RuntimeException('Missing exception_id.');
        }

        return DB::transaction(function () use ($exceptionId, $payload, $resolverId): array {
            /** @var ReconciliationException|null $exception */
            $exception = ReconciliationException::query()
                ->lockForUpdate()
                ->find($exceptionId);

            if ($exception === null) {
                throw new \RuntimeException('Exception not found.');
            }

            $expectedState = (string) ($payload['expected_state'] ?? '');
            if ($exception->state !== $expectedState) {
                throw ExceptionResolutionConflict::stateChanged($exception->state);
            }

            $expectedVersion = (int) ($payload['expected_exception_version'] ?? -1);
            if ($exception->version !== $expectedVersion) {
                throw ExceptionResolutionConflict::versionChanged($expectedVersion, $exception->version);
            }

            $expectedSeverity = (string) ($payload['expected_severity'] ?? '');
            if ($exception->severity !== $expectedSeverity) {
                throw ExceptionResolutionConflict::financialsChanged();
            }

            $expectedCategory = (string) ($payload['expected_category'] ?? '');
            if ($exception->category !== $expectedCategory) {
                throw ExceptionResolutionConflict::financialsChanged();
            }

            $expectedEvidenceHash = (string) ($payload['expected_evidence_sha256'] ?? '');
            $currentEvidenceHash = ReconciliationException::evidenceHash($exception->evidence);
            if ($expectedEvidenceHash !== $currentEvidenceHash) {
                throw ExceptionResolutionConflict::evidenceChanged();
            }

            $resolutionAction = (string) ($payload['resolution_action'] ?? '');
            $resolutionNote = (string) ($payload['resolution_note'] ?? '');

            if ($resolutionAction === '' || $resolutionNote === '') {
                throw new \RuntimeException('resolution_action and resolution_note are required.');
            }

            $evidence = $exception->evidence;
            $evidence['resolutions'] = $evidence['resolutions'] ?? [];
            $evidence['resolutions'][] = [
                'at' => now()->toIso8601String(),
                'by' => $resolverId,
                'by_kind' => 'STAFF',
                'action' => $resolutionAction,
                'note' => $resolutionNote,
            ];

            $affected = DB::table('reconciliation_exceptions')
                ->where('id', $exception->id)
                ->where('state', 'OPEN')
                ->where('version', $expectedVersion)
                ->update([
                    'state' => 'RESOLVED',
                    'version' => DB::raw('version + 1'),
                    'resolved_by' => $resolverId,
                    'resolved_by_kind' => 'STAFF',
                    'resolution_note' => $resolutionNote,
                    'evidence_sha256' => $currentEvidenceHash,
                    'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                    'closed_at' => now(),
                ]);

            if ($affected !== 1) {
                $current = ReconciliationException::query()->find($exception->id);
                $state = $current !== null ? $current->state : 'MISSING';

                throw ExceptionResolutionConflict::stateChanged($state);
            }

            $this->audit->append(
                eventType: 'reconciliation_exception.resolved',
                actorKind: 'STAFF',
                actorId: $resolverId,
                resourceKind: 'reconciliation_exception',
                resourceId: $exception->id,
                requestId: null,
                outcome: 'RESOLVED',
                redactedMetadata: [
                    'action' => $resolutionAction,
                    'note' => $resolutionNote,
                    'previous_version' => $expectedVersion,
                    'evidence_sha256' => $currentEvidenceHash,
                ],
            );

            return [
                'exception_id' => $exception->id,
                'previous_version' => $expectedVersion,
                'new_version' => $expectedVersion + 1,
                'resolved_at' => now()->toIso8601String(),
            ];
        });
    }
}
