<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Governance\Exceptions\MoneyWritesDisabledException;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\DTO\SeparationContext;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

/**
 * Executes the downstream action for an APPROVED case.
 *
 * Guarantees:
 *  - The case is APPROVED.
 *  - The payload hash matches the frozen value from propose time.
 *  - The idempotency key is unique per case. Repeating the same key
 *    returns the previous execution; a new key creates a new attempt.
 *  - Execution state is tracked separately from case state.
 *  - Current staff status, scoped permission and proposer separation are
 *    checked before effects and terminal replay. Unsupported cases fail closed.
 *
 * Effect failures fall into three categories:
 *
 *  1. Transient money-writes block. The effect throws
 *     MoneyWritesDisabledException or MoneyWritesGateUnavailableException.
 *     The executor records the attempt as BLOCKED and returns. The
 *     execution idempotency key is NOT consumed: a later retry with the
 *     same key, once the gate allows, will run the effect. The case
 *     stays APPROVED.
 *
 *  2. Any other effect failure. The executor records the attempt as
 *     FAILED with the exception message and returns. This is terminal
 *     for the attempt; a new case is required to retry.
 *
 *  3. Effect success. The executor records SUCCEEDED with the effect's
 *     return value.
 *
 * Guard failures that occur before the effect runs (case not APPROVED,
 * payload hash mismatch, case not found) throw to the caller as
 * CaseStateConflictException or RuntimeException.
 */
final class MakerCheckerExecutor
{
    public function __construct(
        private readonly AuditSink $audit,
        private readonly StaffAuthorizationService $authorization,
    ) {}

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $effect
     * @return array{execution: MakerCheckerExecution, replayed: bool}
     */
    public function execute(
        StaffPrincipal $principal,
        string $caseId,
        string $idempotencyKey,
        callable $effect,
    ): array {
        return DB::transaction(function () use ($principal, $caseId, $idempotencyKey, $effect): array {
            /** @var MakerCheckerCase|null $case */
            $case = MakerCheckerCase::query()->lockForUpdate()->find($caseId);

            if ($case === null) {
                throw new \RuntimeException('Case not found.');
            }

            if ($case->state !== MakerCheckerState::APPROVED) {
                throw CaseStateConflictException::notProposed($case->state->value);
            }

            $recomputedHash = hash('sha256', json_encode(
                $this->ksortRecursive($case->payload),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ));

            if ($recomputedHash !== $case->payload_sha256) {
                throw CaseStateConflictException::payloadChanged();
            }

            // Recheck current authority before running effects or returning a replay.
            // The checker may execute; the proposer may not.
            $this->authorizeExecution($principal, $case);

            $existing = MakerCheckerExecution::query()
                ->where('case_id', $case->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                // Only return the previous execution as a replay if it
                // reached a state that is meaningful as a response:
                // SUCCEEDED or FAILED. A BLOCKED or PENDING row means
                // the previous attempt did not run to completion, so we
                // proceed and update that same row rather than creating
                // a new one. This keeps "same key, same row" invariant.
                if ($existing->state === MakerCheckerExecutionState::SUCCEEDED
                    || $existing->state === MakerCheckerExecutionState::FAILED
                ) {
                    return ['execution' => $existing, 'replayed' => true];
                }

                return $this->runEffect($principal, $case, $existing, $effect, false);
            }

            $execution = MakerCheckerExecution::create([
                'id' => Uuid::v7()->toRfc4122(),
                'case_id' => $case->id,
                'idempotency_key' => $idempotencyKey,
                'state' => MakerCheckerExecutionState::PENDING,
                'executed_by' => $principal->staffUserId,
                'started_at' => now(),
            ]);

            return $this->runEffect($principal, $case, $execution, $effect, true);
        });
    }

    private function authorizeExecution(StaffPrincipal $principal, MakerCheckerCase $case): void
    {
        $action = match ([$case->kind, $case->resource_kind]) {
            ['KYC_TRANSITION', 'kyc_transition'],
            ['MANUAL_ADJUSTMENT', 'adjustment_template'],
            ['ADJUSTMENT', 'adjustment'] => StaffAction::APPROVE,
            ['RECONCILIATION_EXCEPTION_RESOLUTION', 'reconciliation_exception'] => StaffAction::RESOLVE,
            default => throw new \RuntimeException('Authorization denied: UNSUPPORTED_EXECUTION_CASE'),
        };

        $decision = $this->authorization->authorize(
            principal: $principal,
            resource: new ResourceRef(
                resourceKind: $case->resource_kind,
                resourceId: $case->resource_id,
                tenantId: $case->tenant_id,
                legalEntityId: $case->legal_entity_id,
            ),
            action: $action,
            // Approval and execution may share the checker. A third person is
            // not required; passing decided_by as a prior actor would forbid it.
            separation: new SeparationContext(proposerId: $case->proposed_by),
        );

        if (! $decision->allowed) {
            throw new \RuntimeException('Authorization denied: '.$decision->reason);
        }
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $effect
     * @return array{execution: MakerCheckerExecution, replayed: bool}
     */
    private function runEffect(
        StaffPrincipal $principal,
        MakerCheckerCase $case,
        MakerCheckerExecution $execution,
        callable $effect,
        bool $firstAttempt,
    ): array {
        $execution->state = MakerCheckerExecutionState::PENDING;
        $execution->failure_reason = null;
        $execution->started_at = now();
        $execution->save();

        try {
            $result = $effect($case->payload);

            $execution->state = MakerCheckerExecutionState::SUCCEEDED;
            $execution->result = $result;
            $execution->failure_reason = null;
            $execution->completed_at = now();
            $execution->save();

            $this->audit->append(
                eventType: 'maker_checker.execution.succeeded',
                actorKind: 'STAFF',
                actorId: $principal->staffUserId,
                resourceKind: 'maker_checker_case',
                resourceId: $case->id,
                requestId: null,
                outcome: 'SUCCEEDED',
                redactedMetadata: [
                    'idempotency_key' => $execution->idempotency_key,
                    'payload_sha256' => $case->payload_sha256,
                ],
            );

            return ['execution' => $execution, 'replayed' => false];
        } catch (MoneyWritesDisabledException $e) {
            return $this->recordBlocked($principal, $case, $execution, $e->getMessage(), 'MONEY_WRITES_DISABLED');
        } catch (MoneyWritesGateUnavailableException $e) {
            return $this->recordBlocked($principal, $case, $execution, $e->getMessage(), 'MONEY_WRITES_GATE_UNAVAILABLE');
        } catch (\Throwable $e) {
            $execution->state = MakerCheckerExecutionState::FAILED;
            $execution->failure_reason = $e->getMessage();
            $execution->completed_at = now();
            $execution->save();

            $this->audit->append(
                eventType: 'maker_checker.execution.failed',
                actorKind: 'STAFF',
                actorId: $principal->staffUserId,
                resourceKind: 'maker_checker_case',
                resourceId: $case->id,
                requestId: null,
                outcome: 'FAILED',
                redactedMetadata: ['error' => $e->getMessage()],
            );

            return ['execution' => $execution, 'replayed' => false];
        }
    }

    /**
     * Record a retryable money-writes block. The execution key is not
     * consumed. A later retry with the same key updates this same row
     * and, if the gate now allows, runs the effect.
     *
     * @return array{execution: MakerCheckerExecution, replayed: bool}
     */
    private function recordBlocked(
        StaffPrincipal $principal,
        MakerCheckerCase $case,
        MakerCheckerExecution $execution,
        string $reason,
        string $code,
    ): array {
        $execution->state = MakerCheckerExecutionState::BLOCKED;
        $execution->failure_reason = $code;
        $execution->completed_at = null;
        $execution->save();

        $this->audit->append(
            eventType: 'maker_checker.execution.blocked',
            actorKind: 'STAFF',
            actorId: $principal->staffUserId,
            resourceKind: 'maker_checker_case',
            resourceId: $case->id,
            requestId: null,
            outcome: 'BLOCKED',
            redactedMetadata: [
                'code' => $code,
                'reason' => $reason,
                'idempotency_key' => $execution->idempotency_key,
            ],
        );

        return ['execution' => $execution, 'replayed' => false];
    }

    /**
     * @param  array<string, mixed>  $array
     * @return array<string, mixed>
     */
    private function ksortRecursive(array $array): array
    {
        ksort($array);
        foreach ($array as $k => $v) {
            if (is_array($v)) {
                $array[$k] = $this->ksortRecursive($v);
            }
        }

        return $array;
    }
}
