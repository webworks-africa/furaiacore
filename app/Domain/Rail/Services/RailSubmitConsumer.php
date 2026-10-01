<?php

declare(strict_types=1);

namespace Domain\Rail\Services;

use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Audit\Contracts\InboxStore;
use Domain\Audit\Models\OutboxEvent;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Rail\Contracts\RailAdapter;
use Domain\Rail\DTO\Instruction;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Enums\RailDirection;
use Domain\Rail\Enums\RailResultState;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Models\Operation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class RailSubmitConsumer
{
    public function __construct(
        private readonly RailAdapter $rail,
        private readonly InboxStore $inbox,
        private readonly PostingGateway $posting,
        private readonly BalanceGateway $balances,
    ) {}

    public function consume(OutboxEvent $event): void
    {
        // Lease step: move the instruction from PENDING to SUBMITTING in a
        // short transaction. Committed before dispatch, so a crash after
        // dispatch may strand the committed inbox/SUBMITTING state. Recovery
        // remains a separate repair; the hold gateway does not solve it.
        $instructionId = DB::transaction(function () use ($event): ?string {
            if (! $this->inbox->claim('rail.submit', $event->event_id)) {
                return null;
            }

            /** @var RailInstruction|null $instruction */
            $instruction = RailInstruction::query()
                ->lockForUpdate()
                ->find($event->aggregate_id);

            if ($instruction === null) {
                return null;
            }

            if ($instruction->state !== InstructionState::PENDING) {
                return null;
            }

            $instruction->state = InstructionState::SUBMITTING;
            $instruction->version = $instruction->version + 1;
            $instruction->save();

            return $instruction->id;
        });

        if ($instructionId === null) {
            return;
        }

        // Dispatch outside the DB transaction.
        /** @var RailInstruction $instruction */
        $instruction = RailInstruction::query()->findOrFail($instructionId);

        $result = $this->rail->submit(new Instruction(
            operationId: $instruction->operation_id,
            providerReference: $instruction->provider_reference,
            direction: RailDirection::OUT,
            currency: $instruction->currency,
            amountMinor: $instruction->amount_minor,
            feeMinor: $instruction->fee_minor,
            destination: $instruction->destination_payload,
        ));

        DB::transaction(function () use ($instruction, $result): void {
            /** @var RailInstruction $locked */
            $locked = RailInstruction::query()->lockForUpdate()->findOrFail($instruction->id);

            $locked->last_provider_state = $result->providerState;
            $locked->submitted_at = now();

            $newState = match ($result->state) {
                RailResultState::ACCEPTED => InstructionState::SUBMITTED,
                RailResultState::DEFINITIVE_REJECT => InstructionState::CONFIRMED_FAILURE,
                RailResultState::UNKNOWN => InstructionState::UNKNOWN,
                RailResultState::CONFIRMED_SUCCESS => InstructionState::CONFIRMED_SUCCESS,
                RailResultState::CONFIRMED_FAILURE => InstructionState::CONFIRMED_FAILURE,
            };

            // PT-05: only when accepted. Moves customer liability to
            // payout clearing, captures the hold, marks operation SUBMITTED.
            if ($result->state === RailResultState::ACCEPTED
                || $result->state === RailResultState::CONFIRMED_SUCCESS
            ) {
                $this->postDispatch($locked);
            }

            // Definitive reject: no dispatch, release hold, mark REJECTED.
            if ($result->state === RailResultState::DEFINITIVE_REJECT) {
                $operation = Operation::query()->lockForUpdate()->findOrFail($locked->operation_id);
                $operation->state = OperationState::REJECTED;
                $operation->version = $operation->version + 1;
                $operation->save();

                if ($locked->hold_id !== null) {
                    /** @var Hold $hold */
                    $hold = Hold::query()->findOrFail($locked->hold_id);
                    $this->balances->release($hold, 'RAIL_DEFINITIVE_REJECT');
                }
            }

            $locked->state = $newState;
            $locked->version = $locked->version + 1;
            $locked->save();
        });
    }

    private function postDispatch(RailInstruction $instruction): void
    {
        if ($instruction->direction !== RailDirection::OUT) {
            return;
        }
        /** @var Operation $operation */
        $operation = Operation::query()->lockForUpdate()->findOrFail($instruction->operation_id);

        if ($operation->state === OperationState::SUBMITTED || $operation->state === OperationState::SUCCEEDED) {
            return;
        }

        $customer = Account::query()->findOrFail($operation->source_account_id);
        $clearing = Account::query()
            ->where('code', '2100')
            ->where('legal_entity_id', $operation->legal_entity_id)
            ->firstOrFail();

        // Consume this reservation before posting so a full-balance payout
        // does not count its own hold against the posted debit. Both changes
        // share the caller transaction; posting failure restores the hold.
        if ($instruction->hold_id !== null) {
            /** @var Hold $hold */
            $hold = Hold::query()->findOrFail($instruction->hold_id);

            if ($hold->state->value === 'ACTIVE') {
                $this->balances->capture($hold);
            }
        }

        $this->posting->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $operation->legal_entity_id,
            currency: $operation->currency,
            postingKind: 'PT-05',
            reasonCode: 'PAYOUT_DISPATCHED',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($customer->id, Side::DEBIT, $instruction->amount_minor, 1),
                new JournalDraftLine($clearing->id, Side::CREDIT, $instruction->amount_minor, 2),
            ],
        ));

        $operation->state = OperationState::SUBMITTED;
        $operation->version = $operation->version + 1;
        $operation->save();
    }
}
