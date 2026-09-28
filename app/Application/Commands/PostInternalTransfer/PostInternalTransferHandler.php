<?php

declare(strict_types=1);

namespace Application\Commands\PostInternalTransfer;

use Domain\Accounts\Enums\Side;
use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Errors\IdempotencyConflictException;
use Domain\Errors\InsufficientFundsException;
use Domain\Errors\ResourceNotFoundException;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Exceptions\MoneyWritesDisabledException;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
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
        private readonly MoneyWritesGate $gate,
    ) {}

    public function handle(PostInternalTransferCommand $command): PostInternalTransferResult
    {
        return DB::transaction(function () use ($command): PostInternalTransferResult {
            $scope = $command->principal->tenantId.'|'.$command->principal->subjectId.'|POST|/v1/transfers/internal';

            // Step 1: resolve an existing FINAL claim before consulting
            // the gate. An exact replay of a previously committed request
            // returns the stored response even while money writes are
            // disabled. A FINAL claim with a different fingerprint is a
            // conflict regardless of the gate state.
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

                return new PostInternalTransferResult(
                    httpStatus: (int) $existing->http_status,
                    body: $body,
                    replayed: true,
                );
            }

            // Step 2: gate check. A denial throws; the transaction rolls
            // back, so no claim is created and no key is consumed. A
            // retry with the same key after the gate returns to true
            // proceeds normally.
            $this->assertMoneyWritesAllowed();

            // Step 3: claim and execute as before. claim() remains
            // responsible for resolving any concurrent claim race.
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

                return new PostInternalTransferResult(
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

            $destination = $this->balances->resolveCounterparty(
                accountId: $command->destinationAccountId,
                legalEntityId: $command->legalEntityId,
                currency: $command->currency,
                tenantId: $command->principal->tenantId,
            );

            if ($destination === null) {
                throw new ResourceNotFoundException('Destination account not usable.');
            }

            $operation = Operation::create([
                'id' => Uuid::v7()->toRfc4122(),
                'kind' => OperationKind::INTERNAL_TRANSFER,
                'principal_id' => $command->principal->subjectId,
                'tenant_id' => $command->principal->tenantId,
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

                throw new InsufficientFundsException('Insufficient available funds.');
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
                actorId: $command->principal->subjectId,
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
