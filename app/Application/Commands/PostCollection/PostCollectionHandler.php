<?php

declare(strict_types=1);

namespace Application\Commands\PostCollection;

use Domain\Accounts\Models\Account;
use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Enums\RailDirection;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Enums\IdempotencyStatus;
use Domain\Transactions\Enums\OperationKind;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\IdempotencyClaim;
use Domain\Transactions\Models\Operation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostCollectionHandler
{
    public function __construct(
        private readonly IdempotencyStore $idempotency,
        private readonly AuditSink $audit,
        private readonly OutboxPublisher $outbox,
    ) {}

    public function handle(PostCollectionCommand $command): PostCollectionResult
    {
        return DB::transaction(function () use ($command): PostCollectionResult {
            $scope = $command->tenantId.'|'.$command->principalId.'|POST|/v1/collections';

            $claim = $this->idempotency->claim(
                scope: $scope,
                key: $command->idempotencyKey,
                fingerprint: $command->idempotencyFingerprint,
            );

            if ($claim->fingerprint !== $command->idempotencyFingerprint) {
                return new PostCollectionResult(409, [
                    'error' => [
                        'code' => 'IDEMPOTENCY_CONFLICT',
                        'message' => 'Same idempotency key used with a different payload.',
                    ],
                ]);
            }

            if ($claim->status === IdempotencyStatus::FINAL && $claim->http_status !== null) {
                /** @var array<string, mixed> $body */
                $body = $claim->response_body ?? [];

                return new PostCollectionResult(
                    httpStatus: (int) $claim->http_status,
                    body: $body,
                    replayed: true,
                );
            }

            $destination = Account::query()
                ->where('id', $command->destinationAccountId)
                ->where('legal_entity_id', $command->legalEntityId)
                ->where('currency', $command->currency)
                ->where('owner_kind', 'CUSTOMER')
                ->where('owner_id', $command->principalId)
                ->where('state', 'OPEN')
                ->first();

            if ($destination === null) {
                return $this->reject($claim, $command, 'RESOURCE_NOT_FOUND', 'Destination account not usable.');
            }

            $operation = Operation::create([
                'id' => Uuid::v7()->toRfc4122(),
                'kind' => OperationKind::COLLECTION,
                'principal_id' => $command->principalId,
                'tenant_id' => $command->tenantId,
                'legal_entity_id' => $command->legalEntityId,
                'source_account_id' => null,
                'destination_account_id' => $destination->id,
                'currency' => $command->currency,
                'amount_minor' => $command->amountMinor,
                'fee_minor' => 0,
                'state' => OperationState::RECEIVED,
                'version' => 0,
                'business_reference' => $command->businessReference,
            ]);

            $instruction = RailInstruction::create([
                'id' => Uuid::v7()->toRfc4122(),
                'operation_id' => $operation->id,
                'hold_id' => null,
                'provider' => 'fake',
                'provider_reference' => $operation->id,
                'direction' => RailDirection::IN,
                'currency' => $command->currency,
                'amount_minor' => $command->amountMinor,
                'fee_minor' => 0,
                'state' => InstructionState::PENDING,
                'version' => 0,
                'destination_payload' => ['payer_reference' => $command->payerReference],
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
                    'direction' => 'IN',
                    'currency' => $command->currency,
                    'amount_minor' => $command->amountMinor,
                    'payer_reference' => $command->payerReference,
                ],
            );

            $this->audit->append(
                eventType: 'operation.received',
                actorKind: 'CUSTOMER',
                actorId: $command->principalId,
                resourceKind: 'operation',
                resourceId: $operation->id,
                requestId: null,
                outcome: 'RECEIVED',
                redactedMetadata: [
                    'amount_minor' => $command->amountMinor,
                    'currency' => $command->currency,
                ],
            );

            $body = [
                'id' => $operation->id,
                'state' => OperationState::RECEIVED->value,
                'amount' => [
                    'currency' => $command->currency,
                    'amount_minor' => $command->amountMinor,
                ],
                'status_url' => '/v1/operations/'.$operation->id,
                'instruction_id' => $instruction->id,
                'created_at' => $operation->created_at->toIso8601String(),
            ];

            $this->idempotency->finalize($claim, 202, $body, $operation->id);

            return new PostCollectionResult(202, $body);
        });
    }

    private function reject(
        IdempotencyClaim $claim,
        PostCollectionCommand $command,
        string $code,
        string $message,
    ): PostCollectionResult {
        $body = [
            'error' => [
                'code' => $code,
                'message' => $message,
                'retryable' => false,
            ],
        ];

        $status = match ($code) {
            'RESOURCE_NOT_FOUND' => 404,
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
            redactedMetadata: ['code' => $code],
        );

        $this->idempotency->finalize($claim, $status, $body, null);

        return new PostCollectionResult($status, $body);
    }
}
