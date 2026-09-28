<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;

final class ProposeExceptionResolution
{
    public function __construct(
        private readonly MakerCheckerService $makerChecker,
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
        /** @var ReconciliationException|null $exception */
        $exception = ReconciliationException::query()->find($exceptionId);

        if ($exception === null) {
            throw new \RuntimeException('Exception not found.');
        }

        if ($exception->state !== 'OPEN') {
            throw new \RuntimeException('Only OPEN exceptions can be proposed for resolution.');
        }

        $payload = [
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
            tenantId: $tenantId,
            legalEntityId: $legalEntityId,
            payload: $payload,
            ttlHours: $ttlHours,
        );
    }
}
