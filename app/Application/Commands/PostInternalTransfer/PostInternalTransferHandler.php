<?php

declare(strict_types=1);

namespace Application\Commands\PostInternalTransfer;

use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Ledger\Exceptions\JournalPostException;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Enums\IdempotencyStatus;
use Domain\Transactions\Enums\OperationKind;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\IdempotencyClaim;
use Domain\Transactions\Models\Operation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostInternalTransferHandler
{
    public function __construct(
        private readonly PostingGateway $posting,
        private readonly IdempotencyStore $idempotency,
        private readonly BalanceGateway $balances,
        private readonly AuditSink $audit,
        private readonly OutboxPublisher $outbox,
    ) {}

    public function handle(PostInternalTransferCommand $command): PostInternalTransferResult
    {
        return DB::transaction(function () use ($command): PostInternalTransferResult {
            $scope = $command->tenantId.'|'.$command->principalId.'|POST|/v1/transfers/internal';

            $claim = $this->idempotency->claim(
                scope: $scope,
                key: $command->idempotencyKey,
                fingerprint: $command->idempotencyFingerprint,
            );

            if ($claim->fingerprint !== $command->idempotencyFingerprint) {
                return new PostInternalTransferResult(409, [
                    'error' => [
                        'code' => 'IDEMPOTENCY_CONFLICT',
                        'message' => 'Same idempotency key used with a different payload.',
                    ],
                ]);
            }

            if ($claim->status === IdempotencyStatus::FINAL && $claim->http_status !== null) {
                /** @var array<string, mixed> $body */
                $body = $claim->response_body ?? [];

                return new PostInternalTransferResult(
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

            $destination = Account::query()
                ->where('id', $command->destinationAccountId)
                ->where('legal_entity_id', $command->legalEntityId)
                ->where('currency', $command->currency)
                ->where('state', 'OPEN')
                ->first();

            if ($destination === null) {
                return $this->reject($claim, $command, 'RESOURCE_NOT_FOUND', 'Destination account not usable.');
            }

            $operation = Operation::create([
                'id' => Uuid::v7()->toRfc4122(),
                'kind' => OperationKind::INTERNAL_TRANSFER,
                'principal_id' => $command->principalId,
                'tenant_id' => $command->tenantId,
                'legal_entity_id' => $command->legalEntityId,
                'source_account_id' => $source->id,
                'destination_account_id' => $destination->id,
                'currency' => $command->currency,
                'amount_minor' => $command->amountMinor,
                'fee_minor' => 0,
                'state' => OperationState::RECEIVED,
                'version' => 0,
                'business_reference' => $command->businessReference,
            ]);

            $draft = new JournalDraft(
                eventId: Uuid::v7()->toRfc4122(),
                legalEntityId: $command->legalEntityId,
                currency: $command->currency,
                postingKind: 'PT-01',
                reasonCode: 'INTERNAL_TRANSFER',
                occurredAt: new \DateTimeImmutable('now'),
                lines: [
                    new JournalDraftLine($source->id, Side::DEBIT, $command->amountMinor, 1),
                    new JournalDraftLine($destination->id, Side::CREDIT, $command->amountMinor, 2),
                ],
            );

            try {
                $journal = $this->posting->post($draft);
            } catch (JournalPostException $e) {
                $operation->state = OperationState::REJECTED;
                $operation->version = $operation->version + 1;
                $operation->save();

                return $this->reject(
                    $claim,
                    $command,
                    'INSUFFICIENT_AVAILABLE_FUNDS',
                    $e->getMessage(),
                    $operation->id,
                );
            }

            DB::table('journals')
                ->where('id', $journal->id)
                ->update(['operation_id' => $operation->id]);

            $operation->state = OperationState::SUCCEEDED;
            $operation->version = $operation->version + 1;
            $operation->save();

            $this->outbox->enqueue(
                eventType: 'operation.succeeded',
                aggregateKind: 'operation',
                aggregateId: $operation->id,
                aggregateVersion: $operation->version,
                payload: [
                    'operation_id' => $operation->id,
                    'kind' => $operation->kind->value,
                    'state' => $operation->state->value,
                    'journal_id' => $journal->id,
                    'amount_minor' => $command->amountMinor,
                    'currency' => $command->currency,
                ],
            );

            $this->audit->append(
                eventType: 'operation.succeeded',
                actorKind: 'CUSTOMER',
                actorId: $command->principalId,
                resourceKind: 'operation',
                resourceId: $operation->id,
                requestId: null,
                outcome: 'SUCCESS',
                redactedMetadata: [
                    'journal_id' => $journal->id,
                    'amount_minor' => $command->amountMinor,
                    'currency' => $command->currency,
                ],
            );

            $response = [
                'id' => $operation->id,
                'kind' => $operation->kind->value,
                'state' => $operation->state->value,
                'journal_id' => $journal->id,
                'amount' => [
                    'currency' => $command->currency,
                    'amount_minor' => $command->amountMinor,
                ],
                'created_at' => $operation->created_at->toIso8601String(),
            ];

            $this->idempotency->finalize($claim, 201, $response, $operation->id);

            return new PostInternalTransferResult(201, $response);
        });
    }

    private function reject(
        IdempotencyClaim $claim,
        PostInternalTransferCommand $command,
        string $code,
        string $message,
        ?string $operationId = null,
    ): PostInternalTransferResult {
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
            resourceId: $operationId,
            requestId: null,
            outcome: 'REJECTED',
            redactedMetadata: [
                'code' => $code,
                'amount_minor' => $command->amountMinor,
                'currency' => $command->currency,
            ],
        );

        $this->idempotency->finalize($claim, $status, $body, $operationId);

        return new PostInternalTransferResult($status, $body);
    }
}
