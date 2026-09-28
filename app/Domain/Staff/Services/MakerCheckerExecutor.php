<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

/**
 * Executes the downstream action for an APPROVED case. The caller supplies
 * a closure that performs the effect. The executor guarantees:
 *
 *   - The case is APPROVED.
 *   - The payload hash matches the one frozen at propose time.
 *   - The idempotency key is unique per case. Repeating the same key
 *     returns the previous execution; a new key creates a new attempt.
 *   - Execution state is tracked separately from case state. A case may
 *     be APPROVED but unexecuted, executed once, or failed and needing a
 *     new execution attempt.
 */
final class MakerCheckerExecutor
{
    public function __construct(
        private readonly AuditSink $audit,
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

            $existing = MakerCheckerExecution::query()
                ->where('case_id', $case->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return ['execution' => $existing, 'replayed' => true];
            }

            $execution = MakerCheckerExecution::create([
                'id' => Uuid::v7()->toRfc4122(),
                'case_id' => $case->id,
                'idempotency_key' => $idempotencyKey,
                'state' => MakerCheckerExecutionState::PENDING,
                'executed_by' => $principal->staffUserId,
                'started_at' => now(),
            ]);

            try {
                $result = $effect($case->payload);

                $execution->state = MakerCheckerExecutionState::SUCCEEDED;
                $execution->result = $result;
                $execution->completed_at = now();
                $execution->save();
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

            $this->audit->append(
                eventType: 'maker_checker.execution.succeeded',
                actorKind: 'STAFF',
                actorId: $principal->staffUserId,
                resourceKind: 'maker_checker_case',
                resourceId: $case->id,
                requestId: null,
                outcome: 'SUCCEEDED',
                redactedMetadata: [
                    'idempotency_key' => $idempotencyKey,
                    'payload_sha256' => $case->payload_sha256,
                ],
            );

            return ['execution' => $execution, 'replayed' => false];
        });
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
