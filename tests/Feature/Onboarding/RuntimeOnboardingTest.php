<?php

declare(strict_types=1);

namespace Tests\Feature\Onboarding;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\OnboardingPolicySeeder;
use Domain\Accounts\Models\Account;
use Domain\Identity\Models\Customer;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Onboarding\Services\OpenAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class RuntimeOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(OnboardingPolicySeeder::class);
        $this->token = $this->authenticateAsCustomer();

        // Mandatory real PostgreSQL role. Missing role/grants fail, never skip.
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));

        // Fail setup if role switching is unavailable. A 42501 from SET ROLE
        // must never be mistaken for a successful negative DML test.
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

    private function verifyCustomer(): void
    {
        $this->postJson('/api/v1/sandbox/customers/'.$this->testPrincipalId.'/verify', [], $this->bearer($this->token))
            ->assertOk()
            ->assertJsonPath('state', 'VERIFIED');
    }

    private function openAccount(): string
    {
        $response = $this->postJson('/api/v1/accounts', [
            'product_code' => 'CUSTOMER_WALLET_KES',
            'currency' => 'KES',
        ], $this->bearer($this->token))->assertCreated();

        $id = $response->json('id');
        $this->assertIsString($id);

        return $id;
    }

    public function test_http_creation_verification_opening_and_replay_use_runtime_role(): void
    {
        // Token issuance is a privileged fixture; customer creation is runtime.
        Customer::query()->where('id', $this->testPrincipalId)->delete();

        $this->asRuntime(function (): void {
            $body = [
                'identity_ref' => 'runtime-customer',
                'currency' => 'KES',
                'product_code' => 'CUSTOMER_WALLET_KES',
            ];
            $headers = array_merge($this->bearer($this->token), ['Idempotency-Key' => 'runtime-onboard']);
            $this->postJson('/api/v1/customers', $body, $headers)->assertCreated();
            $this->postJson('/api/v1/customers', $body, $headers)->assertCreated();
            $this->verifyCustomer();
            $id = $this->openAccount();
            $this->assertSame($id, $this->openAccount());
            $this->assertSame(1, Account::query()->where('owner_id', $this->testPrincipalId)->count());
            $row = DB::table('account_balances')->where('account_id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame(0, (int) $row->posted_minor);
            $this->assertSame(0, (int) $row->reserved_minor);
            $this->assertSame(0, (int) $row->version);
        });
    }

    public function test_runtime_unverified_customer_cannot_open_account(): void
    {
        $this->asRuntime(function (): void {
            $this->postJson('/api/v1/accounts', [
                'product_code' => 'CUSTOMER_WALLET_KES',
                'currency' => 'KES',
            ], $this->bearer($this->token))->assertStatus(422)->assertJsonPath('error.code', 'KYC_REQUIRED');
            $this->assertSame(0, Account::query()->where('owner_id', $this->testPrincipalId)->count());
        });
    }

    public function test_runtime_cannot_verify_customer_in_another_tenant(): void
    {
        Customer::query()->where('id', $this->testPrincipalId)->update([
            'tenant_id' => Uuid::v7()->toRfc4122(),
        ]);
        $this->asRuntime(function (): void {
            $this->postJson('/api/v1/sandbox/customers/'.$this->testPrincipalId.'/verify', [], $this->bearer($this->token))
                ->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_NOT_FOUND');
        });
    }

    public function test_initializer_does_not_reset_existing_projection(): void
    {
        $id = $this->asRuntime(function (): string {
            $this->verifyCustomer();

            return $this->openAccount();
        });
        // Deliberately nonzero fixture detects any destructive reinitialization.
        DB::table('account_balances')->where('account_id', $id)->update([
            'posted_minor' => 1000,
            'reserved_minor' => 100,
            'version' => 7,
        ]);
        $this->asRuntime(function () use ($id): void {
            DB::select('SELECT public.initialize_customer_account_balance(?, ?, ?)', [
                $id, $this->testTenantId, $this->testPrincipalId,
            ]);
            $row = DB::table('account_balances')->where('account_id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame(1000, (int) $row->posted_minor);
            $this->assertSame(100, (int) $row->reserved_minor);
            $this->assertSame(7, (int) $row->version);
        });
    }

    public function test_initializer_rejects_wrong_owner(): void
    {
        $id = $this->asRuntime(function (): string {
            $this->verifyCustomer();

            return $this->openAccount();
        });
        try {
            $this->asRuntime(fn () => DB::select('SELECT public.initialize_customer_account_balance(?, ?, ?)', [
                $id, $this->testTenantId, Uuid::v7()->toRfc4122(),
            ]));
            $this->fail('Initializer accepted a different owner.');
        } catch (QueryException $e) {
            $this->assertSame('22023', ($e->errorInfo[0] ?? null));
            $this->assertStringContainsString('CUSTOMER_ACCOUNT_NOT_FOUND', $e->getMessage());
        }
    }

    public function test_runtime_cannot_insert_update_or_delete_projection(): void
    {
        foreach ([
            'INSERT INTO public.account_balances (account_id) VALUES (?)',
            'UPDATE public.account_balances SET posted_minor = 1 WHERE account_id = ?',
            'UPDATE public.account_balances SET reserved_minor = 1 WHERE account_id = ?',
            'DELETE FROM public.account_balances WHERE account_id = ?',
        ] as $sql) {
            try {
                $this->asRuntime(fn () => DB::statement($sql, [$this->testPrincipalId]));
                $this->fail('Runtime projection DML was accepted.');
            } catch (QueryException $e) {
                $this->assertSame('42501', ($e->errorInfo[0] ?? null));
            }
        }
    }

    public function test_runtime_cannot_change_customer_identity(): void
    {
        try {
            $this->asRuntime(fn () => DB::table('customers')->where('id', $this->testPrincipalId)->update([
                'tenant_id' => Uuid::v7()->toRfc4122(),
            ]));
            $this->fail('Runtime changed customer identity.');
        } catch (QueryException $e) {
            $this->assertSame('42501', ($e->errorInfo[0] ?? null));
        }
    }

    public function test_initializer_has_a_safe_owner_search_path_and_no_public_execution(): void
    {
        $row = DB::selectOne(<<<'SQL'
SELECT pg_get_userbyid(p.proowner) AS owner, p.prosecdef AS definer,
       array_to_string(p.proconfig, ';') AS configuration,
       EXISTS (
           SELECT 1 FROM aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) AS a
           WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE'
       ) AS public_execute
FROM pg_proc AS p
WHERE p.oid = 'public.initialize_customer_account_balance(uuid,uuid,uuid)'::regprocedure
SQL);
        $this->assertNotNull($row);
        $this->assertNotSame('furaia_app', $row->owner);
        $this->assertTrue($row->definer);
        $this->assertSame('search_path=pg_catalog, pg_temp', $row->configuration);
        $this->assertFalse($row->public_execute);
        $role = DB::selectOne("SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = 'furaia_app'");
        $this->assertNotNull($role);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
    }

    public function test_missing_projection_with_ledger_history_is_not_initialized_as_zero(): void
    {
        $id = $this->asRuntime(function (): string {
            $this->verifyCustomer();

            return $this->openAccount();
        });
        $account = Account::query()->findOrFail($id);
        $journalId = Uuid::v7()->toRfc4122();
        DB::table('journals')->insert([
            'id' => $journalId,
            'event_id' => Uuid::v7()->toRfc4122(),
            'posting_kind' => 'TEST_HISTORY',
            'legal_entity_id' => $account->legal_entity_id,
            'currency' => 'KES',
            'status' => 'DRAFT',
            'reason_code' => 'TEST',
            'occurred_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            'id' => Uuid::v7()->toRfc4122(),
            'journal_id' => $journalId,
            'account_id' => $id,
            'side' => 'CREDIT',
            'amount_minor' => 100,
            'line_no' => 1,
        ]);
        DB::table('account_balances')->where('account_id', $id)->delete();
        try {
            $this->asRuntime(fn () => DB::select('SELECT public.initialize_customer_account_balance(?, ?, ?)', [
                $id, $this->testTenantId, $this->testPrincipalId,
            ]));
            $this->fail('Missing projection with history was initialized as zero.');
        } catch (QueryException $e) {
            $this->assertSame('22023', ($e->errorInfo[0] ?? null));
            $this->assertStringContainsString('ACCOUNT_HAS_LEDGER_HISTORY', $e->getMessage());
        }
        $this->assertFalse(DB::table('account_balances')->where('account_id', $id)->exists());
    }

    public function test_account_and_projection_roll_back_together(): void
    {
        $this->asRuntime(function (): void {
            $this->verifyCustomer();
        });
        try {
            $this->asRuntime(function (): void {
                app(OpenAccount::class)->open(
                    new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId),
                    'CUSTOMER_WALLET_KES',
                    'KES',
                );
                throw new RuntimeException('test rollback');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('test rollback', $e->getMessage());
        }
        $this->assertSame(0, Account::query()->where('owner_id', $this->testPrincipalId)->count());
        $this->assertSame(0, DB::table('account_balances')->count());
    }
}
