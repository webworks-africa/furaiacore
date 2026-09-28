<?php

declare(strict_types=1);

namespace Application\Commands\PostPayout;

use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Errors\IdempotencyConflictException;
use Domain\Errors\InsufficientFundsException;
use Domain\Errors\ResourceNotFoundException;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Exceptions\MoneyWritesDisabledException;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Enums\RailDirection;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Enums\IdempotencyStatus;
use Domain\Transactions\Enums\OperationKind;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\IdempotencyClaim;
use Domain\Transactions\Models\Operation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostPayoutHandler
{
    public function __construct(
        private readonly BalanceGateway $balances,
        private readonly IdempotencyStore $idempotency,
        private readonly AuditSink $audit,
        private readonly OutboxPublisher $outbox,
        private readonly MoneyWritesGate $gate,
    ) {}

    public function handle(PostPayoutCommand $command): PostPayoutResult
    {
        return DB::transaction(function () use ($command): PostPayoutResult {
            $scope = $command->principal->tenantId.'|'.$command->principal->subjectId.'|POST|/v1/payouts';

            // Step 1: FINAL replay before the gate.
            $existing = IdempotencyClaim::query()
                ->where('scope', $scope)
                ->where('key', $command->idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null
                && $existing->status === IdempotencyStatus::FINAL
                && $existing->http_status !== null
            ) {
                if ($existing->fingerprint !== $command->idempotencyFingerprint) {
                    throw new IdempotencyConflictException(
                        'Same idempotency key used with a different payload.'
                    );
                }

                /** @var array<string, mixed> $body */
                $body = $existing->response_body ?? [];

                return new PostPayoutResult(
                    httpStatus: (int) $existing->http_status,
                    body: $body,
                    replayed: true,
                );
            }

            // Step 2: gate.
            $this->assertMoneyWritesAllowed();

            // Step 3: claim and execute.
            $claim = $this->idempotency->claim(
                scope: $scope,
                key: $command->idempotencyKey,
                fingerprint: $command->idempotencyFingerprint,
            );

            if ($claim->fingerprint !== $command->idempotencyFingerprint) {
                throw new IdempotencyConflictException(
                    'Same idempotency key used with a different payload.'
                );
            }

            if ($claim->status === IdempotencyStatus::FINAL && $claim->http_status !== null) {
                /** @var array<string, mixed> $body */
                $body = $claim->response_body ?? [];

                return new PostPayoutResult(
                    httpStatus: (int) $claim->http_status,
                    body: $body,
                    replayed: true,
                );
            }

            $source = $this->balances->resolveSpendable(
                accountId: $command->sourceAccountId,
                legalEntityId: $command->legalEntityId,
                currency: $command->currency,
                ownerId: $command->principal->subjectId,
                tenantId: $command->principal->tenantId,
            );

            if ($source === null) {
                throw new ResourceNotFoundException('Source account not usable.');
            }

            $operation = Operation::create([
                'id' => Uuid::v7()->toRfc4122(),
                'kind' => OperationKind::PAYOUT,
                'principal_id' => $command->principal->subjectId,
                'tenant_id' => $command->principal->tenantId,
                'legal_entity_id' => $command->legalEntityId,
                'source_account_id' => $source->id,
                'destination_account_id' => null,
                'currency' => $command->currency,
                'amount_minor' => $command->amountMinor,
                'fee_minor' => 0,
                'state' => OperationState::RECEIVED,
                'version' => 0,
                'business_reference' => $command->businessReference,
            ]);

            $expiry = (new \DateTimeImmutable('now'))
                ->add(new \DateInterval('PT'.(int) config('rail.hold_default_expiry_minutes', 30).'M'));

            try {
                $hold = $this->balances->reserve(
                    accountId: $source->id,
                    operationId: $operation->id,
                    currency: $command->currency,
                    amountMinor: $command->amountMinor,
                    expiresAt: $expiry,
                );
            } catch (\RuntimeException $e) {
                if ($e->getMessage() === 'INSUFFICIENT_AVAILABLE_FUNDS') {
                    $operation->state = OperationState::REJECTED;
                    $operation->version = $operation->version + 1;
                    $operation->save();

                    throw new InsufficientFundsException('Insufficient available funds.');
                }

                throw $e;
            }

            $operation->state = OperationState::RESERVED;
            $operation->version = $operation->version + 1;
            $operation->save();

            $instruction = RailInstruction::create([
                'id' => Uuid::v7()->toRfc4122(),
                'operation_id' => $operation->id,
                'hold_id' => $hold->id,
                'provider' => 'fake',
                'provider_reference' => $operation->id,
                'direction' => RailDirection::OUT,
                'currency' => $command->currency,
                'amount_minor' => $command->amountMinor,
                'fee_minor' => 0,
                'state' => InstructionState::PENDING,
                'version' => 0,
                'destination_payload' => $command->destination,
                'last_provider_state' => null,
                'submitted_at' => null,
            ]);

            $this->outbox->enqueue(
                eventType: 'rail.submit',
                aggregateKind: 'rail_instruction',
                aggregateId: $instruction->id,
                aggregateVersion: $instruction->version,
                payload: [
                    'instruction_id' => $instruction->id,
                    'operation_id' => $operation->id,
                    'provider_reference' => $instruction->provider_reference,
                    'direction' => 'OUT',
                    'currency' => $command->currency,
                    'amount_minor' => $command->amountMinor,
                    'destination' => $command->destination,
                ],
            );

            $this->audit->append(
                eventType: 'operation.reserved',
                actorKind: 'CUSTOMER',
                actorId: $command->principal->subjectId,
                resourceKind: 'operation',
                resourceId: $operation->id,
                requestId: null,
                outcome: 'RESERVED',
                redactedMetadata: [
                    'amount_minor' => $command->amountMinor,
                    'currency' => $command->currency,
                    'hold_id' => $hold->id,
                ],
            );

            $body = [
                'id' => $operation->id,
                'state' => OperationState::RESERVED->value,
                'amount' => [
                    'currency' => $command->currency,
                    'amount_minor' => $command->amountMinor,
                ],
                'status_url' => '/v1/operations/'.$operation->id,
                'instruction_id' => $instruction->id,
                'created_at' => $operation->created_at->toIso8601String(),
            ];

            $this->idempotency->finalize($claim, 202, $body, $operation->id);

            return new PostPayoutResult(202, $body);
        });
    }

    private function assertMoneyWritesAllowed(): void
    {
        $decision = $this->gate->check();

        if ($decision->allowed) {
            return;
        }

        if ($decision->code === 'MONEY_WRITES_DISABLED') {
            throw new MoneyWritesDisabledException;
        }

        throw new MoneyWritesGateUnavailableException;
    }
}
