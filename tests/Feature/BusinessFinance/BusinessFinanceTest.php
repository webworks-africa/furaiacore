<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Models\Account;
use Domain\Audit\Contracts\AuditSink;
use Domain\BusinessFinance\Services\BusinessFinanceService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class BusinessFinanceTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private string $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->token = $this->authenticateAsCustomer();
        $this->business = Uuid::v7()->toRfc4122();
        DB::table('bf_businesses')->insert(['id' => $this->business, 'tenant_id' => $this->testTenantId,
            'legal_entity_id' => LegalEntity::query()->firstOrFail()->id, 'owner_customer_id' => $this->testPrincipalId,
            'environment' => 'SANDBOX', 'state' => 'ACTIVE']);
        DB::table('bf_memberships')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId,
            'customer_id' => $this->testPrincipalId, 'state' => 'ACTIVE',
            'permissions' => json_encode(['finance.view', 'settings.write', 'contacts.write', 'documents.draft'], JSON_THROW_ON_ERROR)]);
    }

    private function url(string $suffix): string
    {
        return '/api/v1/businesses/'.$this->business.'/finance/'.$suffix;
    }

    /** @return array<string, string> */
    private function headers(string $key = 'bf1-key'): array
    {
        return [...$this->bearer($this->token), 'Idempotency-Key' => $key];
    }

    public function test_settings_contacts_and_archive_are_nonmonetary_and_replayable(): void
    {
        $gate = Mockery::mock(MoneyWritesGate::class);
        $gate->shouldNotReceive('check');
        $this->app->instance(MoneyWritesGate::class, $gate);
        $this->getJson($this->url('settings'), $this->headers())->assertOk()->assertJsonPath('version', 0);
        $settings = ['expected_version' => 0, 'display_name' => 'Synthetic seller', 'tax_identifiers' => [['label' => 'Configured tax ID', 'value' => 'synthetic']]];
        $first = $this->patchJson($this->url('settings'), $settings, $this->headers())->assertOk()->assertJsonPath('version', 1)->json();
        $this->assertEquals($first, $this->patchJson($this->url('settings'), $settings, $this->headers())->assertOk()->json());
        $contact = $this->postJson($this->url('contacts'), ['name' => 'Buyer'], $this->headers('contact'))->assertCreated()->json();
        $this->assertIsArray($contact);
        $this->assertEquals($contact, $this->postJson($this->url('contacts'), ['name' => 'Buyer'], $this->headers('contact'))->assertCreated()->json());
        $id = $contact['id'];
        $this->assertIsString($id);
        $this->postJson($this->url('contacts/'.$id.'/archive'), ['expected_version' => 0], $this->headers('archive'))->assertOk()->assertJsonPath('archived', true);
        $this->patchJson($this->url('contacts/'.$id), ['expected_version' => 1, 'name' => 'rewritten'], $this->headers('edit'))->assertStatus(409);
        $this->assertSame(1, DB::table('bf_contacts')->count());
        $this->assertSame(0, DB::table('journals')->count());
        $this->assertSame(0, DB::table('operations')->count());
        $this->assertSame(0, DB::table('rail_instructions')->count());
        $this->assertSame(3, DB::table('audit_events')->where('event_type', 'like', 'business_finance.%')->count());
    }

    public function test_contact_edit_and_archive_return_complete_versioned_resources_and_replay(): void
    {
        $id = $this->postJson($this->url('contacts'), ['name' => 'Original buyer'], $this->headers('create-full'))->assertCreated()->json('id');
        $this->assertIsString($id);
        $edit = ['expected_version' => 0, 'name' => 'Edited buyer'];
        $updated = $this->patchJson($this->url('contacts/'.$id), $edit, $this->headers('edit-full'))
            ->assertOk()->assertJsonPath('id', $id)->assertJsonPath('business_id', $this->business)
            ->assertJsonPath('version', 1)->assertJsonPath('archived', false)->assertJsonPath('contact.name', 'Edited buyer')->json();
        $this->assertEquals($updated, $this->patchJson($this->url('contacts/'.$id), $edit, $this->headers('edit-full'))->assertOk()->json());
        $archived = $this->postJson($this->url('contacts/'.$id.'/archive'), ['expected_version' => 1], $this->headers('archive-full'))
            ->assertOk()->assertJsonPath('id', $id)->assertJsonPath('business_id', $this->business)
            ->assertJsonPath('version', 2)->assertJsonPath('archived', true)->assertJsonPath('contact.name', 'Edited buyer')->json();
        $this->assertEquals($archived, $this->postJson($this->url('contacts/'.$id.'/archive'), ['expected_version' => 1], $this->headers('archive-full'))->assertOk()->json());
        $this->assertSame(1, DB::table('bf_contacts')->count());
        $this->assertSame(2, DB::table('bf_contacts')->where('id', $id)->value('version'));
        $this->assertSame(3, DB::table('audit_events')->where('event_type', 'like', 'business_finance.%')->count());
    }

    public function test_mutation_requires_key_rejects_unknown_scope_and_conflicts_do_not_mutate(): void
    {
        $this->postJson($this->url('contacts'), ['name' => 'Buyer'], $this->bearer($this->token))->assertStatus(422)->assertJsonPath('error.code', 'BUSINESS_FINANCE_INVALID_INPUT');
        $this->postJson($this->url('contacts'), ['name' => 'Buyer', 'tenant_id' => $this->testTenantId], $this->headers())->assertStatus(422);
        $this->assertSame(0, DB::table('idempotency')->count());
        $this->postJson($this->url('contacts'), ['name' => 'Buyer'], $this->headers())->assertCreated();
        $this->postJson($this->url('contacts'), ['name' => 'Different'], $this->headers())->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $this->assertSame(1, DB::table('bf_contacts')->count());
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_cross_tenant_cross_business_and_revoked_membership_cannot_call_services_or_replay(): void
    {
        $input = ['name' => 'Buyer'];
        $this->postJson($this->url('contacts'), $input, $this->headers())->assertCreated();
        $other = new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, Uuid::v7()->toRfc4122());
        try {
            app(BusinessFinanceService::class)->settings($other, $this->business);
            $this->fail('Cross tenant service call accepted.');
        } catch (ResourceNotFoundException $e) {
            $this->assertSame(404, $e->httpStatus());
        }
        $this->getJson('/api/v1/businesses/'.Uuid::v7()->toRfc4122().'/finance/settings', $this->headers())->assertNotFound();
        DB::table('bf_memberships')->update(['state' => 'REVOKED']);
        $this->postJson($this->url('contacts'), $input, $this->headers())->assertNotFound();
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_current_grants_business_and_customer_state_are_required(): void
    {
        DB::table('bf_memberships')->update(['permissions' => '["finance.view"]']);
        $this->postJson($this->url('contacts'), ['name' => 'Denied'], $this->headers())->assertNotFound();
        $this->getJson($this->url('settings'), $this->headers())->assertOk();
        DB::table('customers')->where('id', $this->testPrincipalId)->update(['state' => 'SUSPENDED']);
        $this->getJson($this->url('settings'), $this->headers())->assertNotFound();
        DB::table('customers')->where('id', $this->testPrincipalId)->update(['state' => 'NOT_STARTED']);
        DB::table('bf_businesses')->update(['state' => 'SUSPENDED']);
        $this->getJson($this->url('settings'), $this->headers())->assertNotFound();
        $this->assertSame(0, DB::table('idempotency')->count());
    }

    public function test_settings_version_conflict_rolls_back_claim_and_private_data_is_not_audited(): void
    {
        $this->patchJson($this->url('settings'), ['expected_version' => 0, 'display_name' => 'Private seller'], $this->headers())->assertOk();
        $this->patchJson($this->url('settings'), ['expected_version' => 0, 'display_name' => 'Lost update'], $this->headers('stale'))->assertStatus(409);
        $this->assertSame(1, DB::table('idempotency')->count());
        $this->assertStringNotContainsString('Private seller', (string) DB::table('audit_events')->value('redacted_metadata'));
    }

    public function test_exact_preview_rejects_disabled_currency_float_and_overflow(): void
    {
        $body = ['currency' => 'KES', 'lines' => [['quantity' => '2.5', 'unit_minor' => '101', 'discount_percent' => '10', 'tax_percent' => '16']]];
        $this->postJson($this->url('calculations'), $body, $this->headers())->assertOk()->assertJsonPath('totals.total_minor', 264);
        $body['currency'] = 'USD';
        $this->postJson($this->url('calculations'), $body, $this->headers())->assertStatus(422);
        $body['currency'] = 'KES';
        DB::table('currencies')->where('code', 'KES')->update(['enabled' => false]);
        $this->postJson($this->url('calculations'), $body, $this->headers())->assertStatus(422);
        DB::table('currencies')->where('code', 'KES')->update(['enabled' => true]);
        $body['lines'][0]['quantity'] = 2.5;
        $this->postJson($this->url('calculations'), $body, $this->headers())->assertStatus(422);
        $this->assertSame(0, DB::table('idempotency')->count());
        $this->assertSame(0, DB::table('journals')->count());
    }

    public function test_request_bounds_pagination_email_preference_and_envelope(): void
    {
        $response = $this->postJson($this->url('contacts'), ['name' => 'Buyer', 'delivery_preference' => 'EMAIL'], $this->headers())->assertStatus(422);
        $this->assertNotNull($response->headers->get('X-Request-Id'));
        $this->assertSame($response->headers->get('X-Request-Id'), $response->json('error.request_id'));
        $this->postJson($this->url('contacts'), ['name' => str_repeat('x', 70000)], $this->headers())->assertStatus(422);
        $this->getJson($this->url('contacts').'?limit=101', $this->headers())->assertStatus(422);
        $this->getJson($this->url('contacts').'?cursor=invalid', $this->headers())->assertStatus(422);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($this->url('contacts'), ['name' => 'Buyer '.$i], $this->headers('contact-'.$i))->assertCreated();
        }
        $page = $this->getJson($this->url('contacts').'?limit=1', $this->headers())->assertOk()->json();
        $this->assertIsArray($page);
        $this->assertCount(1, $page['data']);
        $this->assertIsString($page['next_cursor']);
        $next = $this->getJson($this->url('contacts').'?limit=1&cursor='.$page['next_cursor'], $this->headers())->assertOk()->json();
        $this->assertIsArray($next);
        $this->assertNotSame($page['data'][0]['id'], $next['data'][0]['id']);
    }

    public function test_authorized_second_business_cannot_edit_first_business_contact(): void
    {
        $first = $this->postJson($this->url('contacts'), ['name' => 'First business buyer'], $this->headers())->assertCreated()->json('id');
        $this->assertIsString($first);
        $original = $this->business;
        $this->business = Uuid::v7()->toRfc4122();
        DB::table('bf_businesses')->insert(['id' => $this->business, 'tenant_id' => $this->testTenantId,
            'legal_entity_id' => LegalEntity::query()->firstOrFail()->id, 'owner_customer_id' => $this->testPrincipalId,
            'environment' => 'SANDBOX', 'state' => 'ACTIVE']);
        DB::table('bf_memberships')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId,
            'customer_id' => $this->testPrincipalId, 'state' => 'ACTIVE', 'permissions' => '["finance.view","contacts.write"]']);
        $this->patchJson($this->url('contacts/'.$first), ['expected_version' => 0, 'name' => 'Cross business edit'], $this->headers('other'))->assertNotFound();
        $this->getJson($this->url('contacts'), $this->headers())->assertOk()->assertJsonPath('data', []);
        $this->assertSame($original, DB::table('bf_contacts')->where('id', $first)->value('business_id'));
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_uuid_case_does_not_split_idempotency_scope(): void
    {
        $first = $this->postJson($this->url('contacts'), ['name' => 'Case safe'], $this->headers())->assertCreated()->json();
        $this->business = strtoupper($this->business);
        $replay = $this->postJson($this->url('contacts'), ['name' => 'Case safe'], $this->headers())->assertCreated()->json();
        $this->assertEquals($first, $replay);
        $this->assertSame(1, DB::table('bf_contacts')->count());
    }

    public function test_actual_success_and_error_responses_match_openapi_components(): void
    {
        $examples = [
            ['Settings', $this->getJson($this->url('settings'), $this->headers())->assertOk()->getContent()],
            ['Contact', $this->postJson($this->url('contacts'), ['name' => 'Contract buyer'], $this->headers())->assertCreated()->getContent()],
            ['ContactsPage', $this->getJson($this->url('contacts'), $this->headers())->assertOk()->getContent()],
            ['Calculation', $this->postJson($this->url('calculations'), ['currency' => 'KES', 'lines' => [['quantity' => '1', 'unit_minor' => '100']]], $this->headers())->assertOk()->getContent()],
            ['Error', $this->postJson($this->url('contacts'), ['name' => 'Different'], $this->headers())->assertStatus(409)->getContent()],
        ];
        foreach ($examples as [$schema, $json]) {
            $this->assertIsString($json);
            $process = new Process(['python', base_path('infrastructure/validate_business_finance_contract.py'), '--response-schema', $schema], base_path());
            $process->setInput($json);
            $process->setTimeout(10);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        }
    }

    public function test_tax_settings_reject_unsupported_currency_inexact_rates_and_duplicate_rule_ids(): void
    {
        foreach ([
            ['default_currency' => 'USD'],
            ['tax_rules' => ['named' => ['id' => 'STANDARD', 'label' => 'Invalid object', 'rate_percent' => '16']]],
            ['tax_rules' => [['id' => 'STANDARD', 'label' => 'Example', 'rate_percent' => 16.0]]],
            ['tax_rules' => [['id' => 'STANDARD', 'label' => 'Example', 'rate_percent' => '100.000001']]],
            ['tax_rules' => [['id' => 'STANDARD', 'label' => 'One', 'rate_percent' => '16'], ['id' => 'STANDARD', 'label' => 'Two', 'rate_percent' => '5']]],
        ] as $input) {
            $this->patchJson($this->url('settings'), ['expected_version' => 0, ...$input], $this->headers())->assertStatus(422);
        }
        $this->assertSame(0, DB::table('idempotency')->count());
        $this->patchJson($this->url('settings'), ['expected_version' => 0, 'default_currency' => 'KES',
            'tax_rules' => [['id' => 'STANDARD', 'label' => 'Configured example', 'rate_percent' => '16.000000']]], $this->headers())->assertOk()->assertJsonPath('settings.tax_rules.0.rate_percent', '16.000000');
        $this->assertSame(0, DB::table('journals')->count());
    }

    private function account(): string
    {
        $account = Account::query()->create(['id' => Uuid::v7()->toRfc4122(), 'legal_entity_id' => LegalEntity::query()->firstOrFail()->id,
            'tenant_id' => $this->testTenantId, 'currency' => 'KES', 'code' => 'BF1_TEST', 'owner_kind' => 'CUSTOMER',
            'owner_id' => $this->testPrincipalId, 'class' => 'LIABILITY', 'normal_side' => 'CREDIT', 'state' => 'OPEN',
            'spendable' => true, 'allows_negative' => false]);

        return $account->id;
    }

    public function test_receiving_account_must_be_approved_current_and_owned_in_exact_scope(): void
    {
        $id = $this->account();
        $body = ['expected_version' => 0, 'receiving_account_id' => $id];
        $this->patchJson($this->url('settings'), $body, $this->headers())->assertNotFound();
        $this->assertSame(0, DB::table('idempotency')->count());
        DB::table('bf_receiving_accounts')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId, 'account_id' => $id, 'active' => true]);
        DB::table('accounts')->where('id', $id)->update(['owner_id' => Uuid::v7()->toRfc4122()]);
        $this->patchJson($this->url('settings'), $body, $this->headers())->assertNotFound();
        DB::table('accounts')->where('id', $id)->update(['owner_id' => $this->testPrincipalId]);
        foreach ([['tenant_id', Uuid::v7()->toRfc4122(), $this->testTenantId], ['state', 'FROZEN', 'OPEN'], ['owner_kind', 'BUSINESS', 'CUSTOMER']] as [$column, $bad, $valid]) {
            DB::table('accounts')->where('id', $id)->update([$column => $bad]);
            $this->patchJson($this->url('settings'), $body, $this->headers())->assertNotFound();
            DB::table('accounts')->where('id', $id)->update([$column => $valid]);
        }
        DB::table('currencies')->where('code', 'KES')->update(['enabled' => false]);
        $this->patchJson($this->url('settings'), $body, $this->headers())->assertNotFound();
        DB::table('currencies')->where('code', 'KES')->update(['enabled' => true]);
        $this->patchJson($this->url('settings'), $body, $this->headers())->assertOk();
        DB::table('bf_receiving_accounts')->update(['active' => false]);
        $this->patchJson($this->url('settings'), $body, $this->headers())->assertNotFound();
        $this->getJson($this->url('settings'), $this->headers())->assertNotFound();
    }

    public function test_audit_failure_rolls_back_settings_and_idempotency_claim(): void
    {
        $sink = Mockery::mock(AuditSink::class);
        $sink->shouldReceive('append')->once()->andThrow(new RuntimeException('Synthetic audit outage'));
        $this->app->instance(AuditSink::class, $sink);
        try {
            app(BusinessFinanceService::class)->mutate(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId), $this->business,
                'settings', null, ['expected_version' => 0, 'display_name' => 'Rollback'], 'rollback');
            $this->fail('Audit error ignored.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic audit outage', $e->getMessage());
        }
        $this->assertSame(0, DB::table('bf_settings')->count());
        $this->assertSame(0, DB::table('idempotency')->count());
    }

    public function test_real_runtime_role_can_edit_content_but_not_membership_scope_or_history(): void
    {
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $account = $this->account();
        DB::table('bf_receiving_accounts')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId, 'account_id' => $account, 'active' => true]);
        DB::transaction(function () use ($account): void {
            DB::statement('SET LOCAL ROLE furaia_app');
            $this->assertSame('furaia_app', DB::selectOne('SELECT current_user AS role')?->role);
            $this->postJson($this->url('contacts'), ['name' => 'Runtime'], $this->headers())->assertCreated();
            $this->patchJson($this->url('settings'), ['expected_version' => 0, 'display_name' => 'Runtime', 'receiving_account_id' => $account], $this->headers('settings'))->assertOk();
        });
        foreach (["UPDATE bf_memberships SET permissions = '[\"refund\"]'", "UPDATE bf_businesses SET state = 'SUSPENDED'",
            'UPDATE bf_receiving_accounts SET active = true', 'DELETE FROM bf_contacts',
            "UPDATE bf_contacts SET tenant_id = '00000000-0000-7000-8000-000000000099'", 'UPDATE account_balances SET posted_minor = 1'] as $sql) {
            try {
                DB::transaction(function () use ($sql): void {
                    DB::statement('SET LOCAL ROLE furaia_app');
                    DB::statement($sql);
                });
                $this->fail('Runtime privilege unexpectedly allowed: '.$sql);
            } catch (QueryException $e) {
                $this->assertSame('42501', ($e->errorInfo[0] ?? null));
            }
        }
    }
}
