<?php

declare(strict_types=1);

namespace Tests\Feature\Rail;

use Closure;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Audit\Contracts\InboxStore;
use Domain\Audit\Models\OutboxEvent;
use Domain\Audit\Services\DispatchingOutboxConsumer;
use Domain\Audit\Services\PostgresOutboxWorker;
use Domain\Governance\Contracts\FlagSource;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Ledger\Exceptions\JournalPostException;
use Domain\Ledger\Models\Journal;
use Domain\Rail\Contracts\RailAdapter;
use Domain\Rail\DTO\CapabilityManifest;
use Domain\Rail\DTO\Instruction;
use Domain\Rail\DTO\SubmissionResult;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Enums\RailDirection;
use Domain\Rail\Enums\RailResultState;
use Domain\Rail\Models\RailInstruction;
use Domain\Rail\Services\RailSubmitConsumer;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Models\Operation;
use Domain\Transactions\Services\HoldExpiryService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;
use Throwable;

final class RailSubmissionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Account $source;

    private string $token;

    private FakeFlagSource $flags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->token = $this->authenticateAsCustomer();
        $le = LegalEntity::query()->firstOrFail();
        $this->source = Account::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $le->id,
            'tenant_id' => $this->testTenantId,
            'currency' => 'KES',
            'code' => 'runtime-recovery-wallet',
            'owner_kind' => 'CUSTOMER',
            'owner_id' => $this->testPrincipalId,
            'class' => 'LIABILITY',
            'normal_side' => 'CREDIT',
            'spendable' => true,
            'allows_negative' => false,
            'state' => 'OPEN',
        ]);
        AccountBalance::query()->create(['account_id' => $this->source->id]);
        $revenue = Account::query()->where('code', '4000')->firstOrFail();
        app(PostingGateway::class)->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $le->id,
            currency: 'KES',
            postingKind: 'RUNTIME_HOLD_FUND',
            reasonCode: 'TEST',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($revenue->id, Side::DEBIT, 100_000, 1),
                new JournalDraftLine($this->source->id, Side::CREDIT, 100_000, 2),
            ],
        ));
        $this->flags = new FakeFlagSource;
        $this->flags->setFresh(true);
        $this->app->instance(FlagSource::class, $this->flags);

        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        // Assert a working role scope before any negative permission assertion.
        $this->asRuntime(static fn (): int => 0);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asRuntime(callable $callback): mixed
    {
        try {
            /** @var T $result */
            $result = DB::transaction(function () use ($callback): mixed {
                DB::statement('SET LOCAL ROLE furaia_app');
                $row = DB::selectOne('SELECT current_user AS role');
                $this->assertNotNull($row);
                $this->assertSame('furaia_app', $row->role);

                return $callback();
            });

            return $result;
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    private function payout(): OutboxEvent
    {
        $key = Uuid::v7()->toRfc4122();
        $this->asRuntime(fn () => $this->postJson('/api/v1/payouts', [
            'source_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 10_000],
            'beneficiary_reference' => 'ben-'.$key, 'reference' => $key,
            'destination' => ['kind' => 'MOBILE', 'account_number' => '254700000000', 'account_name' => 'Recovery Test'],
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $key]))->assertStatus(202));

        return OutboxEvent::query()->where('event_type', 'rail.submit')->firstOrFail();
    }

    private function instruction(OutboxEvent $event): RailInstruction
    {
        return RailInstruction::query()->findOrFail($event->aggregate_id);
    }

    private function submitting(OutboxEvent $event, bool $legacy = false): void
    {
        $this->asRuntime(function () use ($event, $legacy): void {
            $row = $this->instruction($event);
            $row->state = InstructionState::SUBMITTING;
            $row->version++;
            $row->save();
            if ($legacy) {
                $this->assertTrue(app(InboxStore::class)->claim('rail.submit', $event->event_id));
            }
        });
    }

    /** @param Closure(Instruction): SubmissionResult $submit */
    private function consumer(Closure $submit, int $calls = 1, bool $idempotent = true, int $hours = 168): RailSubmitConsumer
    {
        $adapter = $this->createMock(RailAdapter::class);
        $adapter->method('providerId')->willReturn('fake');
        $adapter->method('capability')->willReturn(new CapabilityManifest(
            providerId: 'fake', version: 'test', idempotentSubmit: $idempotent,
            idempotencyRetentionHours: $hours, signedCallbacks: true,
            callbackSignatureAlgorithm: 'hmac-sha256', hasInquiry: true,
            maxTimeoutSeconds: 30, settlementFinality: 'INSTANT', currencies: ['KES'], directions: ['IN', 'OUT'],
        ));
        $adapter->expects($calls === 0 ? $this->never() : $this->exactly($calls))->method('submit')->willReturnCallback($submit);
        $adapter->expects($this->never())->method('query');

        return new RailSubmitConsumer($adapter, app(InboxStore::class), app(PostingGateway::class), app(BalanceGateway::class));
    }

    private function accepted(Instruction $command): SubmissionResult
    {
        return new SubmissionResult(RailResultState::ACCEPTED, $command->providerReference, 'ACCEPTED', null, []);
    }

    private function attempt(RailSubmitConsumer $consumer, OutboxEvent $event): ?Throwable
    {
        // Catch inside the outer role transaction so the committed SUBMITTING
        // claim survives the simulated external failure, as it does in a worker.
        return $this->asRuntime(function () use ($consumer, $event): ?Throwable {
            try {
                $consumer->consume($event);

                return null;
            } catch (Throwable $e) {
                return $e;
            }
        });
    }

    private function assertIncomplete(OutboxEvent $event, int $inbox = 0): void
    {
        $this->assertSame(InstructionState::SUBMITTING, $this->instruction($event)->state);
        $this->assertSame($inbox, DB::table('inbox')->where('consumer', 'rail.submit')->where('event_id', $event->event_id)->count());
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
        $hold = Hold::query()->findOrFail($this->instruction($event)->hold_id);
        $this->assertSame('ACTIVE', $hold->state->value);
        $balance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame(100_000, $balance->posted_minor);
        $this->assertSame(10_000, $balance->reserved_minor);
    }

    private function assertCompleted(OutboxEvent $event): void
    {
        $this->assertSame(InstructionState::SUBMITTED, $this->instruction($event)->state);
        $this->assertSame(1, DB::table('inbox')->where('consumer', 'rail.submit')->where('event_id', $event->event_id)->count());
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-05')->count());
        $hold = Hold::query()->findOrFail($this->instruction($event)->hold_id);
        $this->assertSame('CAPTURED', $hold->state->value);
        $balance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame(90_000, $balance->posted_minor);
        $this->assertSame(0, $balance->reserved_minor);
    }

    public function test_new_completion_records_inbox_only_after_provider_result(): void
    {
        $event = $this->payout();
        $consumer = $this->consumer(function (Instruction $command) use ($event): SubmissionResult {
            $this->assertSame(0, DB::table('inbox')->where('event_id', $event->event_id)->count());
            $this->assertSame(InstructionState::SUBMITTING, $this->instruction($event)->state);
            $this->assertSame($event->payload['provider_reference'], $command->providerReference);
            $this->assertSame(RailDirection::OUT, $command->direction);

            return $this->accepted($command);
        });
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertCompleted($event);
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertCompleted($event);
    }

    public function test_external_exception_retries_same_frozen_command_without_duplicate_posting(): void
    {
        $event = $this->payout();
        $commands = [];
        $consumer = $this->consumer(function (Instruction $command) use (&$commands): SubmissionResult {
            $commands[] = $command;
            if (count($commands) === 1) {
                throw new RuntimeException('Connection lost after possible provider acceptance.');
            }
            $this->assertEquals($commands[0], $command);

            return $this->accepted($command);
        }, calls: 2);
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertIncomplete($event);
        $this->flags->setFresh(false);
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertCompleted($event);
    }

    public function test_legacy_committed_inbox_does_not_suppress_safe_submitting_recovery(): void
    {
        $event = $this->payout();
        $this->submitting($event, legacy: true);
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command));
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertCompleted($event);
    }

    public function test_non_idempotent_recovery_is_denied_and_due_hold_is_preserved(): void
    {
        $event = $this->payout();
        $this->submitting($event);
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command), calls: 0, idempotent: false);
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('RAIL_SUBMISSION_RECOVERY_UNSAFE', $error->getMessage());
        $this->assertIncomplete($event);
        DB::table('holds')->where('id', $this->instruction($event)->hold_id)->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(0, $this->asRuntime(fn () => app(HoldExpiryService::class)->expireDue(1)));
        $this->assertIncomplete($event);
    }

    public function test_expired_retention_and_legacy_claim_require_manual_recovery(): void
    {
        $event = $this->payout();
        $this->submitting($event, legacy: true);
        DB::table('rail_instructions')->where('id', $event->aggregate_id)->update(['created_at' => now()->subHours(169)]);
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command), calls: 0);
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('RAIL_SUBMISSION_RECOVERY_WINDOW_EXPIRED', $error->getMessage());
        $this->assertIncomplete($event, 1);
    }

    public function test_zero_retention_is_not_an_idempotency_guarantee(): void
    {
        $event = $this->payout();
        $this->submitting($event);
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command), calls: 0, hours: 0);
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('RAIL_SUBMISSION_RECOVERY_UNSAFE', $error->getMessage());
        $this->assertIncomplete($event);
    }

    public function test_instruction_drift_from_frozen_outbox_command_fails_before_resubmission(): void
    {
        $event = $this->payout();
        $this->submitting($event);
        $row = $this->instruction($event);
        $row->destination_payload = ['kind' => 'MOBILE', 'account_number' => 'different'];
        $row->save();
        $version = $row->version;
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command), calls: 0);
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('RAIL_SUBMISSION_COMMAND_MISMATCH', $error->getMessage());
        $this->assertSame($version, $this->instruction($event)->version);
        $this->assertIncomplete($event);
    }

    public function test_result_reference_mismatch_is_not_completed(): void
    {
        $event = $this->payout();
        $consumer = $this->consumer(fn (): SubmissionResult => new SubmissionResult(
            RailResultState::ACCEPTED, 'wrong-reference', 'ACCEPTED', null, [],
        ));
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('RAIL_SUBMISSION_RESULT_REFERENCE_MISMATCH', $error->getMessage());
        $this->assertIncomplete($event);
    }

    public function test_late_reject_cannot_overwrite_a_newer_completed_attempt(): void
    {
        $event = $this->payout();
        $replacement = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command));
        $old = $this->consumer(function (Instruction $command) use ($replacement, $event): SubmissionResult {
            // Same-session deterministic interleaving exercises persisted version
            // fencing; it does not claim concurrent provider/process evidence.
            $replacement->consume($event);
            $this->assertCompleted($event);

            return new SubmissionResult(RailResultState::DEFINITIVE_REJECT, $command->providerReference, 'REJECTED', 'LATE', []);
        });
        $error = $this->attempt($old, $event);
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('RAIL_SUBMISSION_RESULT_STALE', $error->getMessage());
        $this->assertCompleted($event);
    }

    public function test_posting_failure_rolls_back_completion_and_recovery_posts_once(): void
    {
        $event = $this->payout();
        $clearing = Account::query()->where('code', '2100')->where('legal_entity_id', $this->source->legal_entity_id)->firstOrFail();
        DB::table('account_balances')->where('account_id', $clearing->id)->update(['posted_minor' => PHP_INT_MAX]);
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command), calls: 2);
        $error = $this->attempt($consumer, $event);
        $this->assertInstanceOf(JournalPostException::class, $error);
        $this->assertStringContainsString('22003', $error->getMessage());
        $this->assertIncomplete($event);
        DB::table('account_balances')->where('account_id', $clearing->id)->update(['posted_minor' => 0]);
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertCompleted($event);
    }

    public function test_inbox_insert_failure_rolls_back_money_and_result_before_safe_retry(): void
    {
        $event = $this->payout();
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => $this->accepted($command), calls: 2);
        DB::statement('REVOKE INSERT ON inbox FROM furaia_app');
        try {
            $error = $this->attempt($consumer, $event);
            $this->assertInstanceOf(QueryException::class, $error);
            $this->assertSame('42501', $error->errorInfo[0] ?? null);
            $this->assertIncomplete($event);
        } finally {
            DB::statement('GRANT INSERT ON inbox TO furaia_app');
        }
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertCompleted($event);
    }

    public function test_actual_outbox_retry_recovers_the_same_instruction_after_submit_throws(): void
    {
        $event = $this->payout();
        $calls = 0;
        $consumer = $this->consumer(function (Instruction $command) use (&$calls): SubmissionResult {
            $calls++;
            if ($calls === 1) {
                throw new RuntimeException('Simulated lost response.');
            }

            return $this->accepted($command);
        }, calls: 2);
        $worker = new PostgresOutboxWorker(new DispatchingOutboxConsumer($consumer));
        $this->assertSame(0, $this->asRuntime(fn () => $worker->runOnce(1, 3)));
        $this->assertIncomplete($event);
        $row = OutboxEvent::query()->findOrFail($event->id);
        $this->assertSame('PENDING', $row->status);
        $this->assertSame(1, $row->attempts);
        DB::table('outbox')->where('id', $event->id)->update(['available_at' => now()->subMinute()]);
        $this->assertSame(1, $this->asRuntime(fn () => $worker->runOnce(1, 3)));
        $this->assertCompleted($event);
        $this->assertSame('PUBLISHED', OutboxEvent::query()->findOrFail($event->id)->status);
        $this->assertSame(2, OutboxEvent::query()->findOrFail($event->id)->attempts);
    }

    public function test_recovered_definitive_reject_releases_hold_once_without_dispatch_posting(): void
    {
        $event = $this->payout();
        $this->submitting($event);
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => new SubmissionResult(
            RailResultState::DEFINITIVE_REJECT, $command->providerReference, 'REJECTED', 'REJECT', [],
        ));
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertSame(InstructionState::CONFIRMED_FAILURE, $this->instruction($event)->state);
        $this->assertSame('REJECTED', Operation::query()->findOrFail($this->instruction($event)->operation_id)->state->value);
        $this->assertSame('RELEASED', Hold::query()->findOrFail($this->instruction($event)->hold_id)->state->value);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
        $this->assertSame(1, DB::table('inbox')->where('event_id', $event->event_id)->count());
        $this->assertNull($this->attempt($consumer, $event));
    }

    public function test_unknown_result_retains_hold_and_is_not_blindly_resubmitted(): void
    {
        $event = $this->payout();
        $consumer = $this->consumer(fn (Instruction $command): SubmissionResult => new SubmissionResult(
            RailResultState::UNKNOWN, $command->providerReference, 'TIMEOUT', 'UNKNOWN', [],
        ));
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertSame(InstructionState::UNKNOWN, $this->instruction($event)->state);
        $this->assertSame('ACTIVE', Hold::query()->findOrFail($this->instruction($event)->hold_id)->state->value);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
        $this->assertSame(1, DB::table('inbox')->where('event_id', $event->event_id)->count());
        $this->assertNull($this->attempt($consumer, $event));
    }

    public function test_collection_submission_preserves_inbound_direction_and_no_payout_posting(): void
    {
        $key = Uuid::v7()->toRfc4122();
        $this->asRuntime(fn () => $this->postJson('/api/v1/collections', [
            'destination_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 10_000],
            'payer_reference' => 'payer-'.$key, 'reference' => $key,
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $key]))->assertStatus(202));
        $event = OutboxEvent::query()->where('event_type', 'rail.submit')->firstOrFail();
        $consumer = $this->consumer(function (Instruction $command) use ($key): SubmissionResult {
            $this->assertSame(RailDirection::IN, $command->direction);
            $this->assertSame(['payer_reference' => 'payer-'.$key], $command->destination);

            return $this->accepted($command);
        });
        $this->assertNull($this->attempt($consumer, $event));
        $this->assertSame(InstructionState::SUBMITTED, $this->instruction($event)->state);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
        $this->assertSame(1, DB::table('inbox')->where('event_id', $event->event_id)->count());
    }
}
