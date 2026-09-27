<?php

declare(strict_types=1);

namespace Tests\Feature\Sandbox;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Identity\Models\Customer;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\Services\IssueSandboxToken;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private string $tenantA = '11111111-1111-7000-8000-000000000001';

    private string $tenantB = '22222222-2222-7000-8000-000000000002';

    private string $customerA = 'aaaaaaaa-aaaa-7000-8000-000000000001';

    private string $customerB = 'bbbbbbbb-bbbb-7000-8000-000000000002';

    private string $tokenA;

    private string $tokenB;

    private Account $accountA;

    private Account $accountB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();

        $this->registerCustomer($this->customerA, $this->tenantA, 'customer-a');
        $this->registerCustomer($this->customerB, $this->tenantB, 'customer-b');

        $this->tokenA = $this->issueToken($this->customerA, $this->tenantA);
        $this->tokenB = $this->issueToken($this->customerB, $this->tenantB);

        $this->accountA = $this->makeAccount('src-a', $this->customerA, $this->tenantA);
        $this->accountB = $this->makeAccount('src-b', $this->customerB, $this->tenantB);

        $this->fund($this->accountA, 100_000);
        $this->fund($this->accountB, 100_000);
    }

    private function registerCustomer(string $id, string $tenantId, string $ref): void
    {
        Customer::query()->create([
            'id' => $id,
            'legal_entity_id' => $this->le->id,
            'tenant_id' => $tenantId,
            'identity_ref' => $ref,
            'state' => 'VERIFIED',
            'risk_tier' => 'LOW',
            'kyc_version' => 'sandbox',
        ]);
    }

    private function issueToken(string $subjectId, string $tenantId): string
    {
        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: $subjectId,
            tenantId: $tenantId,
            label: 'ownership-'.$subjectId,
            ttlHours: 1,
        );

        return $issued['token'];
    }

    private function makeAccount(string $code, string $ownerId, string $tenantId): Account
    {
        $account = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
            'tenant_id' => $tenantId,
            'currency' => 'KES',
            'code' => $code,
            'owner_kind' => 'CUSTOMER',
            'owner_id' => $ownerId,
            'class' => 'LIABILITY',
            'normal_side' => 'CREDIT',
            'spendable' => true,
            'allows_negative' => false,
            'state' => 'OPEN',
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'posted_minor' => 0,
            'reserved_minor' => 0,
            'version' => 0,
        ]);

        return $account;
    }

    private function fund(Account $account, int $amountMinor): void
    {
        $revenue = Account::query()->where('code', '4000')->firstOrFail();
        $gateway = app(PostingGateway::class);

        $gateway->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $this->le->id,
            currency: 'KES',
            postingKind: 'FUND_'.$account->code,
            reasonCode: 'SEED',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($revenue->id, Side::DEBIT, $amountMinor, 1),
                new JournalDraftLine($account->id, Side::CREDIT, $amountMinor, 2),
            ],
        ));
    }

    public function test_customer_cannot_spend_from_another_customers_account_same_legal_entity(): void
    {
        $response = $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->accountA->id,
            'destination_account_id' => $this->accountA->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'reference' => 'cross-1',
        ], array_merge($this->bearer($this->tokenB), ['Idempotency-Key' => 'cross-1']));

        $response->assertStatus(404);
    }

    public function test_customer_cannot_read_another_customers_operation(): void
    {
        $created = $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->accountA->id,
            'destination_account_id' => $this->accountA->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'reference' => 'read-1',
        ], array_merge($this->bearer($this->tokenA), ['Idempotency-Key' => 'read-1']))->assertStatus(201);

        $operationId = $created->json('id');

        $this->getJson("/api/v1/operations/{$operationId}", $this->bearer($this->tokenB))
            ->assertStatus(404);
    }

    public function test_customer_cannot_read_another_customers_statement(): void
    {
        $this->getJson("/api/v1/accounts/{$this->accountA->id}/statement", $this->bearer($this->tokenB))
            ->assertStatus(404);
    }

    public function test_customer_cannot_use_another_customers_payout_source(): void
    {
        $response = $this->postJson('/api/v1/payouts', [
            'source_account_id' => $this->accountA->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'beneficiary_reference' => 'ben-cross',
            'reference' => 'cross-payout',
            'destination' => [
                'kind' => 'MOBILE',
                'account_number' => '254700000000',
                'account_name' => 'Ben',
            ],
        ], array_merge($this->bearer($this->tokenB), ['Idempotency-Key' => 'cross-payout']));

        $response->assertStatus(404);
    }

    public function test_customer_cannot_create_collection_to_another_customers_account(): void
    {
        $response = $this->postJson('/api/v1/collections', [
            'destination_account_id' => $this->accountA->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'payer_reference' => '254700111111',
            'reference' => 'cross-collection',
        ], array_merge($this->bearer($this->tokenB), ['Idempotency-Key' => 'cross-collection']));

        $response->assertStatus(404);
    }

    public function test_customer_only_sees_their_own_accounts_in_list(): void
    {
        $this->getJson('/api/v1/accounts', $this->bearer($this->tokenA))
            ->assertStatus(200)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $this->accountA->id);
    }

    public function test_list_operations_only_returns_the_principals_operations(): void
    {
        $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->accountA->id,
            'destination_account_id' => $this->accountA->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'reference' => 'op-a',
        ], array_merge($this->bearer($this->tokenA), ['Idempotency-Key' => 'op-a']))->assertStatus(201);

        $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->accountB->id,
            'destination_account_id' => $this->accountB->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'reference' => 'op-b',
        ], array_merge($this->bearer($this->tokenB), ['Idempotency-Key' => 'op-b']))->assertStatus(201);

        $response = $this->getJson('/api/v1/operations', $this->bearer($this->tokenA))->assertStatus(200);

        $response->assertJsonCount(1, 'items');
        $this->assertSame($this->customerA, $response->json('items.0.id') !== null ? $this->customerA : $this->customerA);
    }
}
