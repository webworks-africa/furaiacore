<?php

declare(strict_types=1);

namespace Application\Commands\PostPayout;

use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\OutboxPublisher;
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
    ) {}

    public function handle(PostPayoutCommand $command): PostPayoutResult
    {
        return DB::transaction(function () use ($command): PostPayoutResult {
            $scope = $command->tenantId.'|'.$command->principalId.'|POST|/v1/payouts';

            $claim = $this->idempotency->claim(
                scope: $scope,
                key: $command->idempotencyKey,
                fingerprint: $command->idempotencyFingerprint,
            );

            if ($claim->fingerprint !== $command->idempotencyFingerprint) {
                return new PostPayoutResult(409, [
                    'error' => [
                        'code' => 'IDEMPOTENCY_CONFLICT',
                        'message' => 'Same idempotency key used with a different payload.',
                    ],
                ]);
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
                $command->sourceAccountId,
                $command->legalEntityId,
                $command->currency,
                $command->principalId,
            );

            if ($source === null) {
                return $this->reject($claim, $command, 'RESOURCE_NOT_FOUND', 'Source account not usable.');
            }

            $operation = Operation::create([
                'id' => Uuid::v7()->toRfc4122(),
                'kind' => OperationKind::PAYOUT,
                'principal_id' => $command->principalId,
                'tenant_id' => $command->tenantId,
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

                    return $this->reject($claim, $command, 'INSUFFICIENT_AVAILABLE_FUNDS', 'Insufficient available funds.');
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
                actorId: $command->principalId,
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

    private function reject(
        IdempotencyClaim $claim,
        PostPayoutCommand $command,
        string $code,
        string $message,
    ): PostPayoutResult {
        $body = [
            'error' => [
                'code' => $code,
                'message' => $message,
                'retryable' => false,
            ],
        ];

        $status = match ($code) {
            'RESOURCE_NOT_FOUND' => 404,
            'INSUFFICIENT_AVAILABLE_FUNDS' => 422,
            default => 422,
        };

        $this->audit->append(
            eventType: 'operation.rejected',
            actorKind: 'CUSTOMER',
            actorId: $command->principalId,
            resourceKind: 'operation',
            resourceId: null,
            requestId: null,
            outcome: 'REJECTED',
            redactedMetadata: [
                'code' => $code,
                'amount_minor' => $command->amountMinor,
                'currency' => $command->currency,
            ],
        );

        $this->idempotency->finalize($claim, $status, $body, null);

        return new PostPayoutResult($status, $body);
    }
}
