<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Rail\Models\RailInstruction;
use Domain\Reconciliation\Models\ExternalObservation;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Transactions\Models\Operation;

final class ExceptionResolutionScope
{
    // Called inside the proposal/execution transaction after locking the exception.
    public function operation(ReconciliationException $exception): Operation
    {
        if ($exception->operation_id === null) {
            throw new \RuntimeException('EXCEPTION_SCOPE_UNAVAILABLE');
        }

        $operation = Operation::query()->where('id', $exception->operation_id)->lockForUpdate()->first();
        if ($operation === null) {
            throw new \RuntimeException('EXCEPTION_SCOPE_UNAVAILABLE');
        }

        if ($exception->instruction_id !== null) {
            $instruction = RailInstruction::query()->where('id', $exception->instruction_id)->lockForUpdate()->first();
            if ($instruction === null || $instruction->operation_id !== $operation->id) {
                throw new \RuntimeException('EXCEPTION_SCOPE_LINK_MISMATCH');
            }
        }

        if ($exception->category === 'DUPLICATE_OBSERVATION' && $exception->observation_id !== null) {
            $observation = ExternalObservation::query()->where('id', $exception->observation_id)->first();
            if ($observation === null) {
                throw new \RuntimeException('EXCEPTION_SCOPE_UNAVAILABLE');
            }
            $otherOperation = RailInstruction::query()
                ->where('provider', $observation->provider)
                ->where('provider_reference', $observation->provider_reference)
                ->where('currency', $observation->currency)
                ->where('amount_minor', $observation->amount_minor)
                ->where('direction', $observation->direction)
                ->where('operation_id', '<>', $operation->id)
                ->exists();
            if ($otherOperation) {
                throw new \RuntimeException('EXCEPTION_SCOPE_AMBIGUOUS');
            }
        }

        return $operation;
    }
}
