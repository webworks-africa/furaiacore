<?php

declare(strict_types=1);

namespace Tests\Feature\Rail;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Identity\Models\LegalEntity;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Models\Operation;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

/**
 * Committed fixtures and two real sessions prove serialization. Each competing
 * statement has a 500ms lock timeout and a 2s statement timeout; no sleeps,
 * workers, forks, Redis substitutes or platform skips are used.
 */
final class RuntimeHoldLockingTest extends TestCase
{
    use DatabaseMigrations;

    private string $holdId;

    private string $instructionId;

    private string $accountId;

    private Connection $competitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $le = LegalEntity::query()->firstOrFail();
        $account = Account::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $le->id,
            'tenant_id' => $this->testTenantId,
            'currency' => 'KES',
            'code' => 'hold-lock-wallet',
            'owner_kind' => 'CUSTOMER',
            'owner_id' => $this->testPrincipalId,
            'class' => 'LIABILITY',
            'normal_side' => 'CREDIT',
            'spendable' => true,
            'allows_negative' => false,
            'state' => 'OPEN',
        ]);
        $this->accountId = $account->id;
        // Privileged fixture only; concurrent statements below use furaia_app.
        AccountBalance::query()->create(['account_id' => $account->id, 'posted_minor' => 10_000]);
        $operation = Operation::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'kind' => 'PAYOUT',
            'principal_id' => $this->testPrincipalId,
            'tenant_id' => $this->testTenantId,
            'legal_entity_id' => $le->id,
            'source_account_id' => $account->id,
            'currency' => 'KES',
            'amount_minor' => 1000,
            'state' => 'RECEIVED',
            'business_reference' => 'hold-lock-operation',
        ]);
        $hold = DB::transaction(function () use ($account, $operation) {
            DB::statement('SET LOCAL ROLE furaia_app');
            $this->assertRuntime(DB::connection());

            return app(BalanceGateway::class)->reserve(
                $account->id, $operation->id, 'KES', 1000, new \DateTimeImmutable('-1 minute'),
            );
        });
        $this->holdId = $hold->id;
        $instruction = RailInstruction::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'operation_id' => $operation->id,
            'hold_id' => $hold->id,
            'provider' => 'fake',
            'provider_reference' => 'hold-lock-reference',
            'direction' => 'OUT',
            'currency' => 'KES',
            'amount_minor' => 1000,
            'state' => 'PENDING',
            'destination_payload' => [],
        ]);
        $this->instructionId = $instruction->id;
        $this->competitor = DB::connection('pgsql_app');
        $this->assertRuntime($this->competitor);
        $this->competitor->statement("SET lock_timeout = '500ms'");
        $this->competitor->statement("SET statement_timeout = '2s'");
    }

    private function assertRuntime(Connection $connection): void
    {
        $row = $connection->selectOne('SELECT current_user AS role');
        $this->assertNotNull($row);
        $this->assertSame('furaia_app', $row->role);
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function assertSqlState(string $state, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected SQLSTATE '.$state);
        } catch (QueryException $e) {
            $this->assertSame($state, ($e->errorInfo[0] ?? null));
        }
    }

    public function test_expiry_wins_and_competing_submission_is_blocked_then_rejected(): void
    {
        DB::beginTransaction();
        try {
            DB::statement('SET LOCAL ROLE furaia_app');
            $this->assertRuntime(DB::connection());
            $result = DB::selectOne('SELECT public.resolve_customer_hold(?, ?) AS changed', [$this->holdId, 'EXPIRED']);
            $this->assertNotNull($result);
            $this->assertTrue($result->changed);
            $this->assertSqlState('55P03', fn () => $this->competitor->table('rail_instructions')
                ->where('id', $this->instructionId)->update(['state' => 'SUBMITTING']));
            DB::commit();
            $this->assertSqlState('22023', fn () => $this->competitor->table('rail_instructions')
                ->where('id', $this->instructionId)->update(['state' => 'SUBMITTING']));
            $this->assertSame('EXPIRED', $this->competitor->table('holds')->where('id', $this->holdId)->value('state'));
            $this->assertSame('PENDING', $this->competitor->table('rail_instructions')->where('id', $this->instructionId)->value('state'));
            $this->assertSame(0, (int) $this->competitor->table('account_balances')->where('account_id', $this->accountId)->value('reserved_minor'));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::disconnect('pgsql_app');
        }
    }

    public function test_submission_wins_and_competing_expiry_is_blocked_then_skipped(): void
    {
        DB::beginTransaction();
        try {
            DB::statement('SET LOCAL ROLE furaia_app');
            $this->assertRuntime(DB::connection());
            DB::table('rail_instructions')->where('id', $this->instructionId)->update(['state' => 'SUBMITTING']);
            $this->assertSqlState('55P03', fn () => $this->competitor->selectOne(
                'SELECT public.resolve_customer_hold(?, ?)', [$this->holdId, 'EXPIRED'],
            ));
            DB::commit();
            $result = $this->competitor->selectOne('SELECT public.resolve_customer_hold(?, ?) AS changed', [$this->holdId, 'EXPIRED']);
            $this->assertNotNull($result);
            $this->assertFalse($result->changed);
            $this->assertSame('ACTIVE', $this->competitor->table('holds')->where('id', $this->holdId)->value('state'));
            $this->assertSame('SUBMITTING', $this->competitor->table('rail_instructions')->where('id', $this->instructionId)->value('state'));
            $this->assertSame(1000, (int) $this->competitor->table('account_balances')->where('account_id', $this->accountId)->value('reserved_minor'));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::disconnect('pgsql_app');
        }
    }
}
