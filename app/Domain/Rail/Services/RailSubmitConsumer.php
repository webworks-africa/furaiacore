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
use RuntimeException;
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
        // Persist SUBMITTING before the external call. Inbox is a completion
        // marker, never a reason to suppress recovery of an uncertain attempt.
        $instruction = DB::transaction(function () use ($event): ?RailInstruction {
            /** @var RailInstruction|null $instruction */
            $instruction = RailInstruction::query()->lockForUpdate()->find($event->aggregate_id);
            if ($instruction === null) {
                throw new RuntimeException('RAIL_SUBMISSION_INSTRUCTION_MISSING');
            }

            if (! in_array($instruction->state, [InstructionState::PENDING, InstructionState::SUBMITTING], true)) {
                return null;
            }

            $this->validateCommand($event, $instruction);
            if ($instruction->provider !== $this->rail->providerId()) {
                throw new RuntimeException('RAIL_SUBMISSION_PROVIDER_MISMATCH');
            }

            $legacyClaim = DB::table('inbox')->where('consumer', 'rail.submit')
                ->where('event_id', $event->event_id)->exists();
            if ($instruction->state === InstructionState::SUBMITTING || $legacyClaim) {
                $this->validateRecovery($instruction);
            }

            $instruction->state = InstructionState::SUBMITTING;
            $instruction->version++;
            $instruction->save();

            return $instruction;
        });

        if ($instruction === null) {
            return;
        }

        // Reuse the exact reference and validated immutable event command.
        $result = $this->rail->submit(new Instruction(
            operationId: $instruction->operation_id,
            providerReference: $instruction->provider_reference,
            direction: $instruction->direction,
            currency: $instruction->currency,
            amountMinor: $instruction->amount_minor,
            feeMinor: $instruction->fee_minor,
            destination: $instruction->destination_payload,
        ));
        if ($result->providerReference !== $instruction->provider_reference) {
            throw new RuntimeException('RAIL_SUBMISSION_RESULT_REFERENCE_MISMATCH');
        }

        DB::transaction(function () use ($instruction, $result, $event): void {
            /** @var RailInstruction $locked */
            $locked = RailInstruction::query()->lockForUpdate()->findOrFail($instruction->id);
            if ($locked->state !== InstructionState::SUBMITTING || $locked->version !== $instruction->version) {
                throw new RuntimeException('RAIL_SUBMISSION_RESULT_STALE');
            }
            $this->validateCommand($event, $locked);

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
            // Any posting, hold mutation or completion failure rolls back this
            // marker with the result, so a later delivery can retry safely.
            $this->inbox->claim('rail.submit', $event->event_id);
        });
    }

    private function validateRecovery(RailInstruction $instruction): void
    {
        $capability = $this->rail->capability();
        if ($capability->providerId !== $instruction->provider
            || ! $capability->idempotentSubmit
            || $capability->idempotencyRetentionHours < 1
            || $capability->maxTimeoutSeconds < 1
        ) {
            throw new RuntimeException('RAIL_SUBMISSION_RECOVERY_UNSAFE');
        }

        // Creation is a conservative lower bound on the first external attempt.
        // Never enlarge a retention window by refreshing an attempt timestamp.
        $withinWindow = RailInstruction::query()->where('id', $instruction->id)
            ->whereRaw('created_at <= clock_timestamp()')
            ->whereRaw("created_at + (? * interval '1 hour') > clock_timestamp() + (? * interval '1 second')", [
                $capability->idempotencyRetentionHours, $capability->maxTimeoutSeconds,
            ])
            ->exists();
        if (! $withinWindow) {
            throw new RuntimeException('RAIL_SUBMISSION_RECOVERY_WINDOW_EXPIRED');
        }
    }

    private function validateCommand(OutboxEvent $event, RailInstruction $instruction): void
    {
        $expected = [
            'instruction_id' => $instruction->id,
            'operation_id' => $instruction->operation_id,
            'provider_reference' => $instruction->provider_reference,
            'direction' => $instruction->direction->value,
            'currency' => $instruction->currency,
            'amount_minor' => $instruction->amount_minor,
        ];
        if ($event->event_type !== 'rail.submit' || $event->aggregate_kind !== 'rail_instruction'
            || $instruction->fee_minor !== 0
        ) {
            throw new RuntimeException('RAIL_SUBMISSION_COMMAND_MISMATCH');
        }
        foreach ($expected as $key => $value) {
            if (($event->payload[$key] ?? null) !== $value) {
                throw new RuntimeException('RAIL_SUBMISSION_COMMAND_MISMATCH');
            }
        }
        $destination = $instruction->direction === RailDirection::OUT
            ? ($event->payload['destination'] ?? null)
            : ['payer_reference' => $event->payload['payer_reference'] ?? null];
        if (! is_array($destination)
            || $this->canonical($destination) !== $this->canonical($instruction->destination_payload)
        ) {
            throw new RuntimeException('RAIL_SUBMISSION_COMMAND_MISMATCH');
        }
    }

    /** @param array<array-key, mixed> $data */
    private function canonical(array $data): string
    {
        return json_encode($this->sortKeys($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function sortKeys(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortKeys($value);
            }
        }

        return $data;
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
