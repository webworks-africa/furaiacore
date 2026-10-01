<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Services\MakerCheckerExecutor;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;

final class ExecuteExceptionResolution
{
    public function __construct(
        private readonly MakerCheckerExecutor $executor,
        private readonly ResolveReconciliationException $resolver,
        private readonly ExceptionResolutionScope $scope,
    ) {}

    public function execute(
        StaffPrincipal $principal,
        string $caseId,
        string $idempotencyKey,
    ): MakerCheckerExecution {
        return DB::transaction(function () use ($principal, $caseId, $idempotencyKey): MakerCheckerExecution {
            $case = MakerCheckerCase::query()->where('id', $caseId)->lockForUpdate()->first();
            if ($case === null) {
                throw new \RuntimeException('Case not found.');
            }
            if ($case->kind !== 'RECONCILIATION_EXCEPTION_RESOLUTION'
                || $case->resource_kind !== 'reconciliation_exception'
                || $case->resource_id === null
                || ($case->payload['exception_id'] ?? null) !== $case->resource_id
            ) {
                throw new \RuntimeException('EXCEPTION_CASE_RESOURCE_MISMATCH');
            }
            $exception = ReconciliationException::query()->where('id', $case->resource_id)->lockForUpdate()->first();
            if ($exception === null) {
                throw new \RuntimeException('Exception not found.');
            }
            $operation = $this->scope->operation($exception);
            if ($case->tenant_id !== $operation->tenant_id
                || $case->legal_entity_id !== $operation->legal_entity_id
                || ($case->payload['expected_operation_id'] ?? null) !== $operation->id
                || ($case->payload['expected_tenant_id'] ?? null) !== $operation->tenant_id
                || ($case->payload['expected_legal_entity_id'] ?? null) !== $operation->legal_entity_id
            ) {
                throw new \RuntimeException('EXCEPTION_SCOPE_CHANGED');
            }

            $result = $this->executor->execute(
                principal: $principal,
                caseId: $caseId,
                idempotencyKey: $idempotencyKey,
                effect: fn (array $payload): array => $this->resolver->apply($payload, $principal->staffUserId),
            );

            return $result['execution'];
        });
    }
}
