<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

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
use Domain\Ledger\Models\Journal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class InternalTransferTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $source;

    private Account $destination;

    private string $principalId = '00000000-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();
        $this->source = $this->makeCustomerAccount('src', $this->principalId);
        $this->destination = $this->makeCustomerAccount('dst', '00000000-0000-7000-8000-000000000099');

        $this->fund($this->source, 500_000);
    }

    private function makeCustomerAccount(string $code, string $ownerId): Account
    {
        $account = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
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

    /**
     * @return TestResponse<Response>
     */
    private function submitTransfer(string $key, int $amountMinor, ?string $reference = null): TestResponse
    {
        return $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->source->id,
            'destination_account_id' => $this->destination->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => $amountMinor],
            'reference' => $reference ?? ('ref-'.$key),
        ], [
            'Idempotency-Key' => $key,
        ]);
    }

    public function test_happy_path_transfer_posts_journal_and_moves_balance(): void
    {
        $response = $this->submitTransfer('key-1', 10_000);

        $response->assertStatus(201);
        $response->assertJsonPath('state', 'SUCCEEDED');

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $dstBalance = AccountBalance::query()->where('account_id', $this->destination->id)->firstOrFail();

        $this->assertSame(490_000, $srcBalance->posted_minor);
        $this->assertSame(10_000, $dstBalance->posted_minor);
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_exact_replay_returns_same_body_with_replayed_header(): void
    {
        $first = $this->submitTransfer('key-2', 10_000, 'ref-fixed');
        $first->assertStatus(201);
        $firstBody = $first->json();

        $second = $this->submitTransfer('key-2', 10_000, 'ref-fixed');
        $second->assertStatus(201);
        $second->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($firstBody['id'], $second->json('id'));
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_same_key_different_body_returns_conflict(): void
    {
        $this->submitTransfer('key-3', 10_000, 'ref-a')->assertStatus(201);
        $this->submitTransfer('key-3', 20_000, 'ref-b')->assertStatus(409);
    }

    public function test_insufficient_funds_rejects_and_does_not_move_balance(): void
    {
        $response = $this->submitTransfer('key-4', 10_000_000);

        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_FUNDS');

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $dstBalance = AccountBalance::query()->where('account_id', $this->destination->id)->firstOrFail();

        $this->assertSame(500_000, $srcBalance->posted_minor);
        $this->assertSame(0, $dstBalance->posted_minor);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

        public function test_concurrent_distinct_keys_do_not_overdraw_source(): void
    {
        // Drain the source to 10_000 exactly.
        $this->submitTransfer('drain', 490_000)->assertStatus(201);

        $responses = [];

        for ($i = 0; $i < 10; $i++) {
            $responses[] = $this->submitTransfer('concurrent-'.$i, 10_000, 'concurrent-ref-'.$i);
        }

        $successes = array_filter($responses, fn ($r) => $r->status() === 201);
        $insufficient = array_filter($responses, fn ($r) => $r->status() === 422);

        $this->assertCount(1, $successes, 'Exactly one transfer must succeed.');
        $this->assertCount(9, $insufficient, 'Nine must be rejected as INSUFFICIENT_AVAILABLE_FUNDS.');

        $srcBalance = \Domain\Accounts\Models\AccountBalance::query()
            ->where('account_id', $this->source->id)
            ->firstOrFail();

        $this->assertSame(0, $srcBalance->posted_minor);
    }
        public function test_concurrent_same_key_requests_yield_single_journal(): void
    {
        $responses = [];

        for ($i = 0; $i < 20; $i++) {
            $responses[] = $this->submitTransfer('same-key-shared', 1_000, 'ref-shared');
        }

        $journalCount = Journal::query()->where('posting_kind', 'PT-01')->count();
        $this->assertSame(1, $journalCount, 'Only one journal must be posted.');

        $firstBody = $responses[0]->json();
        foreach ($responses as $r) {
            $this->assertSame(201, $r->status());
            $this->assertSame($firstBody['id'], $r->json('id'));
        }

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $dstBalance = AccountBalance::query()->where('account_id', $this->destination->id)->firstOrFail();

        $this->assertSame(499_000, $srcBalance->posted_minor);
        $this->assertSame(1_000, $dstBalance->posted_minor);
    }
}
