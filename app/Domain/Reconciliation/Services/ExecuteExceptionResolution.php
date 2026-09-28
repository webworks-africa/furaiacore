<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Services\MakerCheckerExecutor;
use Domain\Staff\ValueObjects\StaffPrincipal;

final class ExecuteExceptionResolution
{
    public function __construct(
        private readonly MakerCheckerExecutor $executor,
        private readonly ResolveReconciliationException $resolver,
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
            effect: fn (array $payload): array => $this->resolver->apply($payload, $principal->staffUserId),
        );

        return $result['execution'];
    }
}
