<?php

declare(strict_types=1);

namespace Domain\Rail\Services;

use Domain\Audit\Contracts\InboxStore;
use Domain\Audit\Models\OutboxEvent;
use Domain\Rail\Contracts\RailAdapter;
use Domain\Rail\DTO\Instruction;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Enums\RailDirection;
use Domain\Rail\Enums\RailResultState;
use Domain\Rail\Models\RailInstruction;
use Illuminate\Support\Facades\DB;

final class RailSubmitConsumer
{
    public function __construct(
        private readonly RailAdapter $rail,
        private readonly InboxStore $inbox,
    ) {}

    public function consume(OutboxEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            if (! $this->inbox->claim('rail.submit', $event->event_id)) {
                return;
            }

            /** @var RailInstruction|null $instruction */
            $instruction = RailInstruction::query()
                ->lockForUpdate()
                ->find($event->aggregate_id);

            if ($instruction === null) {
                return;
            }

            if ($instruction->state !== InstructionState::PENDING) {
                return;
            }

            $instruction->state = InstructionState::SUBMITTING;
            $instruction->version = $instruction->version + 1;
            $instruction->save();
        });

        // Dispatch outside the DB transaction. At-least-once: the outbox
        // worker may redeliver this event if it crashes between here and
        // marking the row PUBLISHED. The consumer dedups on the inbox.
        /** @var RailInstruction|null $instruction */
        $instruction = RailInstruction::query()->find($event->aggregate_id);

        if ($instruction === null) {
            return;
        }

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

            $locked->state = match ($result->state) {
                RailResultState::ACCEPTED => InstructionState::SUBMITTED,
                RailResultState::DEFINITIVE_REJECT => InstructionState::CONFIRMED_FAILURE,
                RailResultState::UNKNOWN => InstructionState::UNKNOWN,
                RailResultState::CONFIRMED_SUCCESS => InstructionState::CONFIRMED_SUCCESS,
                RailResultState::CONFIRMED_FAILURE => InstructionState::CONFIRMED_FAILURE,
            };

            $locked->version = $locked->version + 1;
            $locked->save();
        });
    }
}
