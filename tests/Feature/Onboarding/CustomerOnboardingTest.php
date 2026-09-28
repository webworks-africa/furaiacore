<?php

declare(strict_types=1);

namespace Tests\Feature\Onboarding;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\OnboardingPolicySeeder;
use Domain\Accounts\Models\Account;
use Domain\Identity\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class CustomerOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->seed(OnboardingPolicySeeder::class);

        $this->token = $this->authenticateAsCustomer();
    }

    public function test_customer_creation_and_verification(): void
    {
        $created = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-'.Uuid::v7(),
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'cust-1']))->assertStatus(201);

        $customerId = $created->json('id');
        $this->assertSame('NOT_STARTED', $created->json('state'));

        $verified = $this->postJson("/api/v1/sandbox/customers/{$customerId}/verify", [], $this->bearer($this->token))
            ->assertStatus(200);

        $this->assertSame('VERIFIED', $verified->json('state'));
        $this->assertSame('sandbox', $verified->json('kyc_version'));
        $this->assertTrue($verified->json('synthetic'));
    }

    public function test_account_opening_creates_zero_balance(): void
    {
        $created = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-'.Uuid::v7(),
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'cust-2']))->assertStatus(201);

        $customerId = $created->json('id');
        $this->postJson("/api/v1/sandbox/customers/{$customerId}/verify", [], $this->bearer($this->token))->assertStatus(200);

        $account = $this->postJson('/api/v1/accounts', [
            'product_code' => 'CUSTOMER_WALLET_KES',
            'currency' => 'KES',
        ], $this->bearer($this->token))->assertStatus(201);

        $this->assertSame('CUSTOMER_WALLET_KES', $account->json('product_code'));
        $this->assertSame('LIABILITY', $account->json('class'));
        $this->assertSame('CREDIT', $account->json('normal_side'));
        $this->assertSame(0, $account->json('balance.posted_minor'));
        $this->assertSame(0, $account->json('balance.reserved_minor'));
        $this->assertSame(0, $account->json('balance.available_minor'));
    }

    public function test_account_opening_requires_verified_customer(): void
    {
        $created = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-'.Uuid::v7(),
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'cust-3']))->assertStatus(201);

        $this->assertSame('NOT_STARTED', $created->json('state'));

        $response = $this->postJson('/api/v1/accounts', [
            'product_code' => 'CUSTOMER_WALLET_KES',
            'currency' => 'KES',
        ], $this->bearer($this->token));

        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'KYC_REQUIRED');
    }

     public function test_customer_creation_is_idempotent_on_key(): void
    {
        $first = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-fixed',
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'same-key']))->assertStatus(201);

        $second = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-fixed',
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'same-key']))->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, Customer::query()->where('id', $this->testPrincipalId)->count());
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_account_opening_is_idempotent_per_product(): void
    {
        $created = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-'.Uuid::v7(),
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'cust-4']))->assertStatus(201);

        $this->postJson("/api/v1/sandbox/customers/{$created->json('id')}/verify", [], $this->bearer($this->token))->assertStatus(200);

        $first = $this->postJson('/api/v1/accounts', [
            'product_code' => 'CUSTOMER_WALLET_KES',
            'currency' => 'KES',
        ], $this->bearer($this->token))->assertStatus(201);

        $second = $this->postJson('/api/v1/accounts', [
            'product_code' => 'CUSTOMER_WALLET_KES',
            'currency' => 'KES',
        ], $this->bearer($this->token))->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, Account::query()->where('owner_id', $this->testPrincipalId)->count());
    }

    public function test_customer_creation_denies_cross_tenant_principal(): void
    {
        $otherTenantToken = $this->authenticateAsCustomerInTenant('33333333-3333-7000-8000-000000000003');

        $response = $this->postJson('/api/v1/customers', [
            'identity_ref' => 'id-cross-tenant',
            'currency' => 'KES',
            'product_code' => 'CUSTOMER_WALLET_KES',
        ], array_merge($this->bearer($otherTenantToken), ['Idempotency-Key' => 'cross-1']));

        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'ONBOARDING_POLICY_UNAVAILABLE');
    }
}
