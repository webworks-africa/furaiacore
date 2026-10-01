<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\DTO\SeparationContext;
use Domain\Staff\Enums\MakerCheckerDecision;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class MakerCheckerService
{
    public function __construct(
        private readonly StaffAuthorizationService $authorization,
        private readonly AuditSink $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function propose(
        StaffPrincipal $principal,
        string $kind,
        string $resourceKind,
        ?string $resourceId,
        string $tenantId,
        string $legalEntityId,
        array $payload,
        int $ttlHours,
    ): MakerCheckerCase {
        return DB::transaction(function () use ($principal, $kind, $resourceKind, $resourceId, $tenantId, $legalEntityId, $payload, $ttlHours): MakerCheckerCase {
            $decision = $this->authorization->authorize(
                principal: $principal,
                resource: new ResourceRef(
                    resourceKind: $resourceKind,
                    resourceId: $resourceId,
                    tenantId: $tenantId,
                    legalEntityId: $legalEntityId,
                ),
                action: StaffAction::PROPOSE,
            );

            if (! $decision->allowed) {
                throw new \RuntimeException('Authorization denied: '.$decision->reason);
            }

            $canonical = $this->canonicalJson($payload);
            $hash = hash('sha256', $canonical);

            return MakerCheckerCase::create([
                'id' => Uuid::v7()->toRfc4122(),
                'kind' => $kind,
                'resource_kind' => $resourceKind,
                'resource_id' => $resourceId,
                'tenant_id' => $tenantId,
                'legal_entity_id' => $legalEntityId,
                'payload' => $payload,
                'payload_sha256' => $hash,
                'state' => MakerCheckerState::PROPOSED,
                'proposed_by' => $principal->staffUserId,
                'version' => 0,
                'expires_at' => now()->addHours($ttlHours),
            ]);
        });
    }

    public function approve(
        StaffPrincipal $principal,
        string $caseId,
        string $reason,
        int $expectedVersion,
    ): MakerCheckerCase {
        $this->authorizeDecision($principal, $caseId, StaffAction::APPROVE, $reason);

        return $this->transition(
            principal: $principal,
            caseId: $caseId,
            expectedVersion: $expectedVersion,
            newState: MakerCheckerState::APPROVED,
            decision: MakerCheckerDecision::APPROVED,
            reason: $reason,
        );
    }

    public function reject(
        StaffPrincipal $principal,
        string $caseId,
        string $reason,
        int $expectedVersion,
    ): MakerCheckerCase {
        $this->authorizeDecision($principal, $caseId, StaffAction::REJECT, $reason);

        return $this->transition(
            principal: $principal,
            caseId: $caseId,
            expectedVersion: $expectedVersion,
            newState: MakerCheckerState::REJECTED,
            decision: MakerCheckerDecision::REJECTED,
            reason: $reason,
        );
    }

    public function cancel(
        StaffPrincipal $principal,
        string $caseId,
        string $reason,
        int $expectedVersion,
    ): MakerCheckerCase {
        // Only the proposer may cancel.
        $case = MakerCheckerCase::query()->find($caseId);

        if ($case === null || $case->proposed_by !== $principal->staffUserId) {
            throw new \RuntimeException('Only the proposer may cancel this case.');
        }

        return $this->transition(
            principal: $principal,
            caseId: $caseId,
            expectedVersion: $expectedVersion,
            newState: MakerCheckerState::CANCELLED,
            decision: MakerCheckerDecision::CANCELLED,
            reason: $reason,
        );
    }

    public function expireDueCases(int $batchSize = 100): int
    {
        $expired = 0;

        $rows = MakerCheckerCase::query()
            ->where('state', MakerCheckerState::PROPOSED->value)
            ->where('expires_at', '<=', now())
            ->limit($batchSize)
            ->get();

        foreach ($rows as $case) {
            $affected = DB::table('maker_checker_cases')
                ->where('id', $case->id)
                ->where('state', MakerCheckerState::PROPOSED->value)
                ->where('version', $case->version)
                ->update([
                    'state' => MakerCheckerState::EXPIRED->value,
                    'version' => DB::raw('version + 1'),
                    'updated_at' => now(),
                ]);

            if ($affected === 1) {
                $expired++;
                $this->audit->append(
                    eventType: 'maker_checker.case.expired',
                    actorKind: 'SYSTEM',
                    actorId: null,
                    resourceKind: 'maker_checker_case',
                    resourceId: $case->id,
                    requestId: null,
                    outcome: 'EXPIRED',
                    redactedMetadata: ['kind' => $case->kind],
                );
            }
        }

        return $expired;
    }

    private function authorizeDecision(
        StaffPrincipal $principal,
        string $caseId,
        StaffAction $action,
        string $reason,
    ): void {
        /** @var MakerCheckerCase|null $case */
        $case = MakerCheckerCase::query()->find($caseId);

        if ($case === null) {
            throw new \RuntimeException('Case not found.');
        }

        $resource = new ResourceRef(
            resourceKind: $case->resource_kind,
            resourceId: $case->resource_id,
            tenantId: $case->tenant_id,
            legalEntityId: $case->legal_entity_id,
        );

        $separation = new SeparationContext(
            proposerId: $case->proposed_by,
            priorActorIds: $case->decided_by !== null ? [$case->decided_by] : [],
        );

        $decision = $this->authorization->authorize(
            principal: $principal,
            resource: $resource,
            action: $action,
            separation: $separation,
        );

        if (! $decision->allowed) {
            throw new \RuntimeException('Authorization denied: '.$decision->reason);
        }

        if (trim($reason) === '') {
            throw new \RuntimeException('Decision reason is required.');
        }
    }

    private function transition(
        StaffPrincipal $principal,
        string $caseId,
        int $expectedVersion,
        MakerCheckerState $newState,
        MakerCheckerDecision $decision,
        string $reason,
    ): MakerCheckerCase {
        return DB::transaction(function () use (
            $principal,
            $caseId,
            $expectedVersion,
            $newState,
            $decision,
            $reason,
        ): MakerCheckerCase {
            $affected = DB::table('maker_checker_cases')
                ->where('id', $caseId)
                ->where('state', MakerCheckerState::PROPOSED->value)
                ->where('version', $expectedVersion)
                ->update([
                    'state' => $newState->value,
                    'decided_by' => $principal->staffUserId,
                    'decision' => $decision->value,
                    'decision_reason' => $reason,
                    'decided_at' => now(),
                    'version' => DB::raw('version + 1'),
                    'updated_at' => now(),
                ]);

            if ($affected !== 1) {
                // Either not PROPOSED or a concurrent decision happened.
                $current = MakerCheckerCase::query()->find($caseId);
                $currentState = $current?->state->value ?? 'MISSING';

                if ($currentState !== MakerCheckerState::PROPOSED->value) {
                    throw CaseStateConflictException::notProposed($currentState);
                }

                throw CaseStateConflictException::concurrentDecision();
            }

            $case = MakerCheckerCase::query()->findOrFail($caseId);

            $this->audit->append(
                eventType: 'maker_checker.case.'.$newState->value,
                actorKind: 'STAFF',
                actorId: $principal->staffUserId,
                resourceKind: 'maker_checker_case',
                resourceId: $case->id,
                requestId: null,
                outcome: $newState->value,
                redactedMetadata: [
                    'kind' => $case->kind,
                    'reason' => $reason,
                    'payload_sha256' => $case->payload_sha256,
                ],
            );

            return $case;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalJson(array $payload): string
    {
        return json_encode(
            $this->ksortRecursive($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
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
