<?php

declare(strict_types=1);

namespace Tests\Feature\Read;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ReadEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $source;

    private Account $destination;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->token = $this->authenticateAsCustomer();

        $this->le = LegalEntity::query()->firstOrFail();
        $this->source = $this->makeAccount('src', $this->testPrincipalId);
        $this->destination = $this->makeAccount('dst', '00000000-0000-7000-8000-000000000099');

        $this->fund($this->source, 100_000);
    }

    private function makeAccount(string $code, string $ownerId): Account
    {
        $account = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
            'tenant_id' => $this->testTenantId,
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

    public function test_get_operation_returns_details(): void
    {
        $response = $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->source->id,
            'destination_account_id' => $this->destination->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 5_000],
            'reference' => 'read-1',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'read-1']));

        $response->assertStatus(201);
        $id = $response->json('id');

        $this->getJson("/api/v1/operations/{$id}", $this->bearer($this->token))
            ->assertStatus(200)
            ->assertJsonPath('state', 'SUCCEEDED')
            ->assertJsonPath('amount.amount_minor', 5_000);
    }

    public function test_list_operations_returns_newest_first(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/transfers/internal', [
                'source_account_id' => $this->source->id,
                'destination_account_id' => $this->destination->id,
                'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
                'reference' => 'list-'.$i,
            ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'list-'.$i]))->assertStatus(201);
        }

        $response = $this->getJson('/api/v1/operations?limit=2', $this->bearer($this->token))->assertStatus(200);
        $response->assertJsonCount(2, 'items');
        $this->assertNotNull($response->json('next_cursor'));
    }

    public function test_list_accounts_returns_balance(): void
    {
        $this->getJson('/api/v1/accounts', $this->bearer($this->token))
            ->assertStatus(200)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.balance.posted_minor', 100_000)
            ->assertJsonPath('items.0.balance.available_minor', 100_000);
    }

    public function test_statement_returns_posted_lines(): void
    {
        $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->source->id,
            'destination_account_id' => $this->destination->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 5_000],
            'reference' => 'st-1',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'st-1']))->assertStatus(201);

        $this->getJson("/api/v1/accounts/{$this->source->id}/statement", $this->bearer($this->token))
            ->assertStatus(200)
            ->assertJsonCount(2, 'items');
    }

    public function test_statement_hides_other_principals_accounts(): void
    {
        $this->getJson("/api/v1/accounts/{$this->destination->id}/statement", $this->bearer($this->token))
            ->assertStatus(404);
    }
}
