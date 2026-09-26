<?php

declare(strict_types=1);

namespace Domain\Rail\Services;

use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Rail\Contracts\RailAdapter;
use Domain\Rail\DTO\RawCallback;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Models\ProviderEvent;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Models\Operation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class RailCallbackIngestor
{
    public function __construct(
        private readonly RailAdapter $rail,
        private readonly BalanceGateway $balances,
        private readonly PostingGateway $posting,
    ) {}

    public function ingest(string $provider, RawCallback $callback): ProviderEvent
    {
        $normalized = $this->rail->verifyAndNormalize($callback);
        $kid = $callback->headers['X-Fake-Signature-Kid'] ?? 'unknown';

        return DB::transaction(function () use ($normalized, $kid): ProviderEvent {
            $existing = ProviderEvent::query()
                ->where('provider', $normalized->provider)
                ->where('provider_event_id', $normalized->providerEventId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $event = ProviderEvent::create([
                'id' => Uuid::v7()->toRfc4122(),
                'provider' => $normalized->provider,
                'provider_event_id' => $normalized->providerEventId,
                'provider_reference' => $normalized->providerReference,
                'event_type' => $normalized->eventType,
                'raw_body' => $normalized->payload,
                'raw_body_sha256' => $normalized->rawBodySha256,
                'signature_kid' => $kid,
                'provider_occurred_at' => $normalized->occurredAt,
                'received_at' => now(),
            ]);

            $this->applyTransition($normalized->providerReference, $normalized->eventType);

            return $event;
        });
    }

    private function applyTransition(string $providerReference, string $eventType): void
    {
        /** @var RailInstruction|null $instruction */
        $instruction = RailInstruction::query()
            ->where('provider', 'fake')
            ->where('provider_reference', $providerReference)
            ->lockForUpdate()
            ->first();

        if ($instruction === null) {
            throw new \RuntimeException('Unknown provider reference: '.$providerReference);
        }

        $instruction->last_provider_state = $eventType;

        switch ($eventType) {
            case 'payout.succeeded':
                if ($instruction->state === InstructionState::CONFIRMED_SUCCESS) {
                    return;
                }
                if ($instruction->state === InstructionState::CONFIRMED_FAILURE) {
                    $instruction->state = InstructionState::EXCEPTION;
                    $instruction->version++;
                    $instruction->save();

                    return;
                }
                $this->postSettlement($instruction);
                $instruction->state = InstructionState::CONFIRMED_SUCCESS;
                $instruction->version++;
                $instruction->save();

                return;

            case 'payout.failed':
                if ($instruction->state === InstructionState::CONFIRMED_FAILURE) {
                    return;
                }
                if ($instruction->state === InstructionState::CONFIRMED_SUCCESS) {
                    $instruction->state = InstructionState::EXCEPTION;
                    $instruction->version++;
                    $instruction->save();

                    return;
                }
                $this->releaseHold($instruction);
                $instruction->state = InstructionState::CONFIRMED_FAILURE;
                $instruction->version++;
                $instruction->save();

                return;

            case 'payout.unknown':
                $instruction->state = InstructionState::UNKNOWN;
                $instruction->version++;
                $instruction->save();

                return;
        }

        throw new \RuntimeException('Unrecognised event type: '.$eventType);
    }

    private function postSettlement(RailInstruction $instruction): void
    {
        $operation = Operation::query()->findOrFail($instruction->operation_id);

        $payoutClearing = Account::query()
            ->where('code', '2100')
            ->where('legal_entity_id', $operation->legal_entity_id)
            ->firstOrFail();

        $safeguarding = Account::query()
            ->where('code', '1000')
            ->where('legal_entity_id', $operation->legal_entity_id)
            ->firstOrFail();

        // PT-06: payout clearing liability -> safeguarding cash
        $this->posting->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $operation->legal_entity_id,
            currency: $operation->currency,
            postingKind: 'PT-06',
            reasonCode: 'PAYOUT_SETTLED',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($payoutClearing->id, Side::DEBIT, $instruction->amount_minor, 1),
                new JournalDraftLine($safeguarding->id, Side::CREDIT, $instruction->amount_minor, 2),
            ],
        ));

        if ($instruction->hold_id !== null) {
            $hold = Hold::query()->findOrFail($instruction->hold_id);
            $this->balances->capture($hold);
        }

        $operation->state = OperationState::SUCCEEDED;
        $operation->version = $operation->version + 1;
        $operation->save();
    }

    private function releaseHold(RailInstruction $instruction): void
    {
        if ($instruction->hold_id === null) {
            return;
        }

        $hold = Hold::query()->findOrFail($instruction->hold_id);
        $this->balances->release($hold, 'RAIL_CONFIRMED_FAILURE');

        $operation = Operation::query()->findOrFail($instruction->operation_id);
        $operation->state = OperationState::FAILED;
        $operation->version = $operation->version + 1;
        $operation->save();
    }
}
