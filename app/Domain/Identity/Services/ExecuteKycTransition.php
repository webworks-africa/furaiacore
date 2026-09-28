<?php

declare(strict_types=1);

namespace Domain\Identity\Services;

use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Services\MakerCheckerExecutor;
use Domain\Staff\ValueObjects\StaffPrincipal;

/**
 * Executes an APPROVED KYC_TRANSITION case. Mirrors
 * ExecuteExceptionResolution: guard failures before the effect runs
 * (case not APPROVED, payload hash mismatch, case not found) throw out
 * of MakerCheckerExecutor. Effect failures are caught by the executor,
 * recorded as a FAILED maker_checker_execution, and returned.
 */
final class ExecuteKycTransition
{
    public function __construct(
        private readonly MakerCheckerExecutor $executor,
        private readonly ApplyKycTransition $applier,
    ) {}

    public function execute(
        StaffPrincipal $principal,
        string $caseId,
        string $idempotencyKey,
    ): MakerCheckerExecution {
        $result = $this->executor->execute(
            principal: $principal,
            caseId: $caseId,
            idempotencyKey: $idempotencyKey,
            effect: fn (array $payload): array => $this->applier->apply($payload, $principal->staffUserId),
        );

        return $result['execution'];
    }
}
