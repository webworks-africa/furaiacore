<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\BusinessFinance\FinanceBusy;
use Domain\BusinessFinance\Services\BusinessFinanceService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

/** Committed fixtures, two actual PostgreSQL sessions, no sleeps or skipped integration. */
final class BusinessFinanceLockingTest extends TestCase
{
    use DatabaseMigrations;

    private string $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->authenticateAsCustomer();
        $this->business = Uuid::v7()->toRfc4122();
        DB::table('bf_businesses')->insert(['id' => $this->business, 'tenant_id' => $this->testTenantId,
            'legal_entity_id' => LegalEntity::query()->firstOrFail()->id, 'owner_customer_id' => $this->testPrincipalId,
            'environment' => 'SANDBOX', 'state' => 'ACTIVE']);
        DB::table('bf_memberships')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId,
            'customer_id' => $this->testPrincipalId, 'state' => 'ACTIVE', 'permissions' => '["contacts.write","finance.view"]']);
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
    }

    public function test_repeated_fresh_migrations_replace_standalone_functions(): void
    {
        // PostgreSQL drops tables, not standalone functions, during migrate:fresh.
        // Repeat the actual reset path without manual function cleanup.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
            $functions = DB::selectOne("SELECT count(*) AS total FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname IN ('bf_lock_business', 'bf_lock_receiving_account')");
            $this->assertNotNull($functions);
            $this->assertSame(2, (int) $functions->total);
            DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
            $this->assertSame(0, DB::table('bf_contacts')->count());
        }
    }

    public function test_inflight_revocation_blocks_write_then_revoked_membership_denies(): void
    {
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $this->assertSame('furaia_app', $other->selectOne('SELECT current_user AS role')?->role);
        $other->statement("SET statement_timeout = '5s'");
        $owner->beginTransaction();
        try {
            $owner->table('bf_memberships')->where('business_id', $this->business)->update(['state' => 'REVOKED']);
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->create('revocation-race');
                $this->fail('Concurrent scope change was ignored.');
            } catch (FinanceBusy $e) {
                $this->assertTrue($e->retryable());
                $this->assertSame(503, $e->httpStatus());
            }
            $this->assertSame(0, $other->table('idempotency')->count());
            $owner->commit();
            $this->expectException(ResourceNotFoundException::class);
            $this->create('revocation-race');
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::setDefaultConnection($ownerName);
            DB::purge('pgsql_app');
        }
    }

    public function test_locked_claim_times_out_without_duplicate_then_retries_and_replays_once(): void
    {
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        // Create a committed FINAL claim before a second transaction locks it.
        $first = $this->create('same-command');
        $other = DB::connection('pgsql_app');
        $this->assertSame('furaia_app', $other->selectOne('SELECT current_user AS role')?->role);
        $other->statement("SET statement_timeout = '5s'");
        $owner->beginTransaction();
        try {
            $owner->table('idempotency')->where('key', 'same-command')->lockForUpdate()->firstOrFail();
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->create('same-command');
                $this->fail('Locked concurrent claim was ignored.');
            } catch (FinanceBusy $e) {
                $this->assertSame('BUSINESS_FINANCE_BUSY', $e->code());
            }
            $owner->rollBack();
            $replay = $this->create('same-command');
            $this->assertEquals($first, $replay);
            $this->assertSame(1, $other->table('bf_contacts')->count());
            $this->assertSame(1, $other->table('idempotency')->count());
            $this->assertSame(1, $other->table('audit_events')->where('event_type', 'business_finance.contact.create')->count());
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::setDefaultConnection($ownerName);
            DB::purge('pgsql_app');
        }
    }

    /** @return array<string, mixed> */
    private function create(string $key): array
    {
        return app(BusinessFinanceService::class)->mutate(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId),
            $this->business, 'contact.create', null, ['name' => 'Bounded concurrent contact'], $key);
    }
}
