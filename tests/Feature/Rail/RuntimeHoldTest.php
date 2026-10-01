<?php

declare(strict_types=1);

namespace Tests\Feature\Rail;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Governance\Contracts\FlagSource;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Ledger\Models\Journal;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Models\RailInstruction;
use Domain\Rail\Scenarios\RailScenario;
use Domain\Rail\Scenarios\RailScenarioStore;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Enums\HoldState;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Models\Operation;
use Domain\Transactions\Services\HoldExpiryService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class RuntimeHoldTest extends TestCase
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
            'code' => 'runtime-hold-wallet',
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
        $this->app->singleton(RailScenarioStore::class);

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

    private function operation(int $amount = 10_000): Operation
    {
        return Operation::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'kind' => 'PAYOUT',
            'principal_id' => $this->testPrincipalId,
            'tenant_id' => $this->testTenantId,
            'legal_entity_id' => $this->source->legal_entity_id,
            'source_account_id' => $this->source->id,
            'currency' => 'KES',
            'amount_minor' => $amount,
            'fee_minor' => 0,
            'state' => 'RECEIVED',
            'business_reference' => Uuid::v7()->toRfc4122(),
        ]);
    }

    private function reserve(Operation $operation, bool $due = false): Hold
    {
        return $this->asRuntime(fn (): Hold => app(BalanceGateway::class)->reserve(
            $this->source->id,
            $operation->id,
            'KES',
            $operation->amount_minor,
            new \DateTimeImmutable($due ? '-1 minute' : '+30 minutes'),
        ));
    }

    private function instruction(Hold $hold, string $state = 'PENDING'): RailInstruction
    {
        return RailInstruction::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'operation_id' => $hold->operation_id,
            'hold_id' => $hold->id,
            'provider' => 'fake',
            'provider_reference' => Uuid::v7()->toRfc4122(),
            'direction' => 'OUT',
            'currency' => 'KES',
            'amount_minor' => $hold->amount_minor,
            'fee_minor' => 0,
            'state' => $state,
            'destination_payload' => [],
        ]);
    }

    private function assertBalance(int $posted, int $reserved, int $version): void
    {
        $balance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame($posted, $balance->posted_minor);
        $this->assertSame($reserved, $balance->reserved_minor);
        $this->assertSame($version, $balance->version);
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function assertSqlState(string $expected, callable $callback): void
    {
        try {
            $this->asRuntime($callback);
            $this->fail('Expected SQLSTATE '.$expected);
        } catch (QueryException $e) {
            $this->assertSame($expected, ($e->errorInfo[0] ?? null));
        }
    }

    /**
     * @return TestResponse<Response>
     */
    private function payout(string $key, int $amount = 10_000): TestResponse
    {
        return $this->postJson('/api/v1/payouts', [
            'source_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => $amount],
            'beneficiary_reference' => 'ben-'.$key,
            'reference' => $key,
            'destination' => [
                'kind' => 'MOBILE',
                'account_number' => '254700000000',
                'account_name' => 'Test Beneficiary',
            ],
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $key]));
    }

    public function test_reserve_and_capture_change_only_reserved_balance(): void
    {
        $hold = $this->reserve($this->operation(50_000));
        $this->assertBalance(100_000, 50_000, 2);
        $this->assertSame(HoldState::ACTIVE, $hold->state);
        $this->asRuntime(function () use ($hold): void {
            app(BalanceGateway::class)->capture($hold);
        });
        $hold->refresh();
        $this->assertSame(HoldState::CAPTURED, $hold->state);
        $this->assertSame(1, $hold->version);
        $this->assertNotNull($hold->resolved_at);
        $this->assertBalance(100_000, 0, 3);
    }

    public function test_release_is_terminal_and_cannot_double_decrement(): void
    {
        $hold = $this->reserve($this->operation());
        $this->asRuntime(function () use ($hold): void {
            app(BalanceGateway::class)->release($hold, 'TEST');
        });
        $this->assertSame(HoldState::RELEASED, $hold->fresh()?->state);
        $this->assertSqlState('P0001', fn () => app(BalanceGateway::class)->release($hold, 'TEST'));
        $this->assertSqlState('P0001', fn () => app(BalanceGateway::class)->capture($hold));
        $this->assertBalance(100_000, 0, 3);
    }

    public function test_insufficient_reservation_rolls_back_before_error_mapping(): void
    {
        $operation = $this->operation(100_001);
        try {
            $this->reserve($operation);
            $this->fail('Accepted an unaffordable reservation.');
        } catch (RuntimeException $e) {
            $this->assertSame('INSUFFICIENT_AVAILABLE_FUNDS', $e->getMessage());
        }
        $this->assertSame(0, Hold::query()->count());
        $this->assertBalance(100_000, 0, 1);
        $this->assertSame('RECEIVED', $operation->fresh()?->state->value);
    }

    public function test_duplicate_operation_reservation_does_not_increment_projection(): void
    {
        $operation = $this->operation();
        $this->reserve($operation);
        $this->assertSqlState('23505', fn () => app(BalanceGateway::class)->reserve(
            $this->source->id, $operation->id, 'KES', 10_000, new \DateTimeImmutable('+30 minutes'),
        ));
        $this->assertSame(1, Hold::query()->count());
        $this->assertBalance(100_000, 10_000, 2);
    }

    public function test_reservation_rejects_owner_currency_and_amount_mismatch(): void
    {
        $operation = $this->operation();
        foreach ([['USD', 10_000], ['KES', 9999], ['KES', 0], ['KES', -1]] as [$currency, $amount]) {
            $this->assertSqlState('22023', fn () => app(BalanceGateway::class)->reserve(
                $this->source->id, $operation->id, $currency, $amount, new \DateTimeImmutable('+30 minutes'),
            ));
        }
        $operation->principal_id = Uuid::v7()->toRfc4122();
        $operation->save();
        $this->assertSqlState('22023', fn () => app(BalanceGateway::class)->reserve(
            $this->source->id, $operation->id, 'KES', 10_000, new \DateTimeImmutable('+30 minutes'),
        ));
        $this->assertSame(0, Hold::query()->count());
        $this->assertBalance(100_000, 0, 1);
    }

    public function test_unknown_submitting_and_submitted_all_block_expiry(): void
    {
        foreach (['UNKNOWN', 'SUBMITTING', 'SUBMITTED'] as $state) {
            $hold = $this->reserve($this->operation(1000), due: true);
            $this->instruction($hold, $state);
        }
        $this->assertSame(0, $this->asRuntime(fn (): int => app(HoldExpiryService::class)->expireDue()));
        $this->assertSame(3, Hold::query()->where('state', 'ACTIVE')->count());
        $this->assertBalance(100_000, 3000, 4);
    }

    public function test_pending_expiry_is_once_only_and_late_submission_is_rejected(): void
    {
        $hold = $this->reserve($this->operation(), due: true);
        $instruction = $this->instruction($hold);
        $this->assertSame(1, $this->asRuntime(fn (): int => app(HoldExpiryService::class)->expireDue()));
        $this->assertSame(0, $this->asRuntime(fn (): int => app(HoldExpiryService::class)->expireDue()));
        $this->assertSame(HoldState::EXPIRED, $hold->fresh()?->state);
        $this->assertSqlState('22023', fn () => DB::table('rail_instructions')->where('id', $instruction->id)->update([
            'state' => 'SUBMITTING',
        ]));
        $this->assertSame(InstructionState::PENDING, $instruction->fresh()?->state);
        $this->assertBalance(100_000, 0, 3);
    }

    public function test_expired_hold_cannot_be_attached_to_a_new_instruction(): void
    {
        $hold = $this->reserve($this->operation(), due: true);
        $this->assertSame(1, $this->asRuntime(fn (): int => app(HoldExpiryService::class)->expireDue()));
        $this->assertSqlState('22023', fn () => $this->instruction($hold));
        $this->assertSame(0, RailInstruction::query()->count());
    }

    public function test_not_due_hold_cannot_be_expired_by_direct_function_call(): void
    {
        $hold = $this->reserve($this->operation());
        $row = $this->asRuntime(fn () => DB::selectOne('SELECT public.resolve_customer_hold(?, ?) AS changed', [$hold->id, 'EXPIRED']));
        $this->assertNotNull($row);
        $this->assertFalse($row->changed);
        $this->assertSame(HoldState::ACTIVE, $hold->fresh()?->state);
        $this->assertBalance(100_000, 10_000, 2);
    }

    public function test_projection_mismatch_preserves_hold_state(): void
    {
        $hold = $this->reserve($this->operation());
        DB::table('account_balances')->where('account_id', $this->source->id)->update(['reserved_minor' => 0]);
        $this->assertSqlState('P0001', fn () => app(BalanceGateway::class)->release($hold, 'TEST'));
        $this->assertSame(HoldState::ACTIVE, $hold->fresh()?->state);
        $this->assertBalance(100_000, 0, 2);
    }

    public function test_runtime_direct_hold_and_projection_writes_remain_denied(): void
    {
        $hold = $this->reserve($this->operation());
        foreach ([
            'UPDATE public.holds SET amount_minor = 1 WHERE id = ?',
            'DELETE FROM public.holds WHERE id = ?',
            'INSERT INTO public.holds (id) VALUES (?)',
            'UPDATE public.account_balances SET posted_minor = 1 WHERE account_id = ?',
            'UPDATE public.account_balances SET reserved_minor = 0 WHERE account_id = ?',
            'DELETE FROM public.account_balances WHERE account_id = ?',
        ] as $sql) {
            $this->assertSqlState('42501', fn () => DB::statement($sql, [$hold->id]));
        }
        $this->assertBalance(100_000, 10_000, 2);
    }

    public function test_reservation_and_capture_follow_outer_transaction_rollback(): void
    {
        $operation = $this->operation();
        try {
            $this->asRuntime(function () use ($operation): void {
                app(BalanceGateway::class)->reserve(
                    $this->source->id, $operation->id, 'KES', 10_000, new \DateTimeImmutable('+30 minutes'),
                );
                throw new RuntimeException('rollback reserve');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rollback reserve', $e->getMessage());
        }
        $this->assertSame(0, Hold::query()->count());
        $this->assertBalance(100_000, 0, 1);
        $hold = $this->reserve($operation);
        try {
            $this->asRuntime(function () use ($hold): void {
                app(BalanceGateway::class)->capture($hold);
                throw new RuntimeException('rollback capture');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rollback capture', $e->getMessage());
        }
        $this->assertSame(HoldState::ACTIVE, $hold->fresh()?->state);
        $this->assertBalance(100_000, 10_000, 2);
    }

    public function test_runtime_full_balance_payout_dispatch_captures_and_posts_atomically(): void
    {
        $this->asRuntime(function (): void {
            $this->payout('full-balance', 100_000)->assertStatus(202);
            app(OutboxWorker::class)->runOnce(batchSize: 10, maxAttempts: 3);
            $this->assertSame(HoldState::CAPTURED, Hold::query()->firstOrFail()->state);
            $this->assertSame(InstructionState::SUBMITTED, RailInstruction::query()->firstOrFail()->state);
            $this->assertSame('SUBMITTED', Operation::query()->firstOrFail()->state->value);
            $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-05')->count());
            $this->assertBalance(0, 0, 4);
        });
    }

    public function test_runtime_definitive_rejection_releases_without_posting(): void
    {
        $this->asRuntime(function (): void {
            $this->payout('definitive-reject')->assertStatus(202);
            $instruction = RailInstruction::query()->firstOrFail();
            app(RailScenarioStore::class)->put($instruction->provider_reference, RailScenario::definitiveReject());
            app(OutboxWorker::class)->runOnce(batchSize: 10, maxAttempts: 3);
            $this->assertSame(HoldState::RELEASED, Hold::query()->firstOrFail()->state);
            $this->assertSame(InstructionState::CONFIRMED_FAILURE, $instruction->fresh()?->state);
            $this->assertSame('REJECTED', Operation::query()->firstOrFail()->state->value);
            $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
            $this->assertBalance(100_000, 0, 3);
        });
    }

    public function test_runtime_unknown_rail_result_keeps_hold_during_expiry(): void
    {
        $this->asRuntime(function (): void {
            $this->payout('unknown')->assertStatus(202);
            $instruction = RailInstruction::query()->firstOrFail();
            app(RailScenarioStore::class)->put($instruction->provider_reference, RailScenario::acceptedThenTimeout());
            app(OutboxWorker::class)->runOnce(batchSize: 10, maxAttempts: 3);
            $this->assertSame(InstructionState::UNKNOWN, $instruction->fresh()?->state);
        });
        Hold::query()->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(0, $this->asRuntime(fn (): int => app(HoldExpiryService::class)->expireDue()));
        $this->assertSame(HoldState::ACTIVE, Hold::query()->firstOrFail()->state);
        $this->assertBalance(100_000, 10_000, 2);
    }

    public function test_runtime_payout_final_replay_survives_disabled_gate_without_new_key_claim(): void
    {
        $this->asRuntime(function (): void {
            $first = $this->payout('replay')->assertStatus(202)->json();
            $this->flags->setFresh(false);
            $second = $this->payout('replay')->assertStatus(202)->json();
            // JSONB preserves object values and types, not object key order.
            ksort($first);
            ksort($second);
            $this->assertSame($first, $second);
            $this->payout('denied-new')->assertStatus(503);
            $this->assertSame(0, DB::table('idempotency')->where('key', 'denied-new')->count());
            $this->assertSame(1, Hold::query()->count());
            $this->assertBalance(100_000, 10_000, 2);
        });
    }

    public function test_dispatch_posting_failure_rolls_capture_back(): void
    {
        $this->asRuntime(function (): void {
            $this->payout('posting-failure')->assertStatus(202);
        });
        Account::query()->where('code', '2100')->update(['state' => 'CLOSED']);
        $this->asRuntime(function (): void {
            app(OutboxWorker::class)->runOnce(batchSize: 10, maxAttempts: 3);
            $this->assertSame(HoldState::ACTIVE, Hold::query()->firstOrFail()->state);
            $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
            $this->assertSame(InstructionState::SUBMITTING, RailInstruction::query()->firstOrFail()->state);
            $this->assertBalance(100_000, 10_000, 2);
        });
    }

    public function test_hold_function_owners_search_paths_and_public_acls_are_safe(): void
    {
        $rows = DB::select(<<<'SQL'
SELECT p.proname, pg_get_userbyid(p.proowner) AS owner, p.prosecdef AS definer,
       array_to_string(p.proconfig, ';') AS configuration,
       EXISTS (
           SELECT 1 FROM aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) AS a
           WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE'
       ) AS public_execute
FROM pg_proc AS p JOIN pg_namespace AS n ON n.oid = p.pronamespace
WHERE n.nspname = 'public' AND p.proname IN
    ('reserve_customer_hold', 'resolve_customer_hold', 'guard_rail_hold_submission')
SQL);
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertNotSame('furaia_app', $row->owner);
            $this->assertTrue($row->definer);
            $this->assertSame('search_path=pg_catalog, pg_temp', $row->configuration);
            $this->assertFalse($row->public_execute);
        }
    }
}
