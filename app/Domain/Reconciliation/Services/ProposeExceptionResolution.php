<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;

final class ProposeExceptionResolution
{
    public function __construct(
        private readonly MakerCheckerService $makerChecker,
        private readonly ExceptionResolutionScope $scope,
    ) {}

    public function propose(
        StaffPrincipal $principal,
        string $exceptionId,
        string $resolutionAction,
        string $resolutionNote,
        string $tenantId,
        string $legalEntityId,
        int $ttlHours = 24,
    ): MakerCheckerCase {
        return DB::transaction(function () use ($principal, $exceptionId, $resolutionAction, $resolutionNote, $tenantId, $legalEntityId, $ttlHours): MakerCheckerCase {
            /** @var ReconciliationException|null $exception */
            $exception = ReconciliationException::query()->lockForUpdate()->find($exceptionId);

            if ($exception === null) {
                throw new \RuntimeException('Exception not found.');
            }

            if ($exception->state !== 'OPEN') {
                throw new \RuntimeException('Only OPEN exceptions can be proposed for resolution.');
            }

            $operation = $this->scope->operation($exception);
            if ($tenantId !== $operation->tenant_id || $legalEntityId !== $operation->legal_entity_id) {
                throw new \RuntimeException('EXCEPTION_SCOPE_MISMATCH');
            }

            $payload = [
                'expected_operation_id' => $operation->id,
                'expected_tenant_id' => $operation->tenant_id,
                'expected_legal_entity_id' => $operation->legal_entity_id,
                'exception_id' => $exception->id,
                'expected_exception_version' => $exception->version,
                'expected_state' => $exception->state,
                'expected_severity' => $exception->severity,
                'expected_category' => $exception->category,
                'expected_evidence_sha256' => ReconciliationException::evidenceHash($exception->evidence),
                'resolution_action' => $resolutionAction,
                'resolution_note' => $resolutionNote,
            ];

            return $this->makerChecker->propose(
                principal: $principal,
                kind: 'RECONCILIATION_EXCEPTION_RESOLUTION',
                resourceKind: 'reconciliation_exception',
                resourceId: $exception->id,
                tenantId: $operation->tenant_id,
                legalEntityId: $operation->legal_entity_id,
                payload: $payload,
                ttlHours: $ttlHours,
            );
        });
    }
}
