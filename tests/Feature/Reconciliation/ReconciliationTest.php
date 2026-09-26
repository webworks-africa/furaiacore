<?php

declare(strict_types=1);

namespace Tests\Feature\Reconciliation;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Rail\Models\RailInstruction;
use Domain\Reconciliation\Contracts\ReconciliationEngine;
use Domain\Reconciliation\Models\ExternalObservation;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Reconciliation\Models\ReconciliationMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $source;

    private string $principalId = '00000000-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();
        $this->source = $this->makeCustomerAccount('src', $this->principalId);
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

    private function submitPayout(string $reference, int $amountMinor): void
    {
        $this->postJson('/api/v1/payouts', [
            'source_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => $amountMinor],
            'beneficiary_reference' => 'ben-'.$reference,
            'reference' => $reference,
            'destination' => [
                'kind' => 'MOBILE',
                'account_number' => '254700000000',
                'account_name' => 'Ben',
            ],
        ], ['Idempotency-Key' => $reference])->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);
    }

    public function test_exact_match_creates_reconciliation_match_and_no_exception(): void
    {
        $this->submitPayout('rec-1', 10_000);

        $instruction = RailInstruction::query()->firstOrFail();

        $result = app(ReconciliationEngine::class)->ingest(
            provider: 'fake',
            sourceSha256: hash('sha256', 'statement-1'),
            rawEvidenceUri: 'file://statements/2026-09-26.txt',
            rows: [[
                'row_number' => 1,
                'provider_reference' => $instruction->provider_reference,
                'currency' => 'KES',
                'amount_minor' => 10_000,
                'direction' => 'OUT',
                'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
                'settlement_date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
            ]],
        );

        $this->assertSame(1, $result['ingested']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame(0, $result['exceptions']);

        $this->assertSame(1, ReconciliationMatch::query()->count());
        $this->assertSame(0, ReconciliationException::query()->count());
    }

    public function test_unmatched_observation_creates_exception_and_stays_visible(): void
    {
        $result = app(ReconciliationEngine::class)->ingest(
            provider: 'fake',
            sourceSha256: hash('sha256', 'statement-2'),
            rawEvidenceUri: 'file://statements/2026-09-26b.txt',
            rows: [[
                'row_number' => 1,
                'provider_reference' => 'not-ours',
                'currency' => 'KES',
                'amount_minor' => 5_000,
                'direction' => 'OUT',
                'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
                'settlement_date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
            ]],
        );

        $this->assertSame(1, $result['exceptions']);

        $observation = ExternalObservation::query()->firstOrFail();
        $this->assertSame('EXCEPTION', $observation->match_state);

        $exception = ReconciliationException::query()->firstOrFail();
        $this->assertSame('UNMATCHED_OBSERVATION', $exception->category);
        $this->assertSame('OPEN', $exception->state);
    }

    public function test_amount_mismatch_creates_exception_not_auto_balance(): void
    {
        $this->submitPayout('rec-3', 10_000);
        $instruction = RailInstruction::query()->firstOrFail();

        $result = app(ReconciliationEngine::class)->ingest(
            provider: 'fake',
            sourceSha256: hash('sha256', 'statement-3'),
            rawEvidenceUri: 'file://statements/2026-09-26c.txt',
            rows: [[
                'row_number' => 1,
                'provider_reference' => $instruction->provider_reference,
                'currency' => 'KES',
                'amount_minor' => 9_999, // mismatch
                'direction' => 'OUT',
                'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
                'settlement_date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
            ]],
        );

        $this->assertSame(1, $result['exceptions']);
        $this->assertSame(0, $result['matched']);

        $this->assertSame(0, ReconciliationMatch::query()->count());
        $exception = ReconciliationException::query()->firstOrFail();
        $this->assertSame('UNMATCHED_OBSERVATION', $exception->category);
    }

    public function test_duplicate_observation_of_matched_instruction_creates_duplicate_exception(): void
    {
        $this->submitPayout('rec-4', 10_000);
        $instruction = RailInstruction::query()->firstOrFail();

        $engine = app(ReconciliationEngine::class);

        // First observation matches.
        $engine->ingest(
            provider: 'fake',
            sourceSha256: hash('sha256', 'statement-4'),
            rawEvidenceUri: 'file://statements/2026-09-26d.txt',
            rows: [[
                'row_number' => 1,
                'provider_reference' => $instruction->provider_reference,
                'currency' => 'KES',
                'amount_minor' => 10_000,
                'direction' => 'OUT',
                'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
                'settlement_date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
            ]],
        );

        // Second observation from a different file, same attributes.
        $result = $engine->ingest(
            provider: 'fake',
            sourceSha256: hash('sha256', 'statement-4b'),
            rawEvidenceUri: 'file://statements/2026-09-26e.txt',
            rows: [[
                'row_number' => 1,
                'provider_reference' => $instruction->provider_reference,
                'currency' => 'KES',
                'amount_minor' => 10_000,
                'direction' => 'OUT',
                'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
                'settlement_date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
            ]],
        );

        $this->assertSame(1, $result['exceptions']);
        $this->assertSame(1, ReconciliationMatch::query()->count());
        $this->assertSame(1, ReconciliationException::query()->where('category', 'DUPLICATE_OBSERVATION')->count());

        // Both observations remain visible.
        $this->assertSame(2, ExternalObservation::query()->count());
    }

    public function test_reingesting_same_file_is_idempotent(): void
    {
        $this->submitPayout('rec-5', 10_000);
        $instruction = RailInstruction::query()->firstOrFail();

        $rows = [[
            'row_number' => 1,
            'provider_reference' => $instruction->provider_reference,
            'currency' => 'KES',
            'amount_minor' => 10_000,
            'direction' => 'OUT',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
            'settlement_date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
        ]];

        $engine = app(ReconciliationEngine::class);
        $sha = hash('sha256', 'statement-5');

        $first = $engine->ingest('fake', $sha, 'file://s5.txt', $rows);
        $second = $engine->ingest('fake', $sha, 'file://s5.txt', $rows);

        $this->assertSame(1, $first['ingested']);
        $this->assertSame(0, $second['ingested']);

        $this->assertSame(1, ExternalObservation::query()->count());
        $this->assertSame(1, ReconciliationMatch::query()->count());
        $this->assertSame(0, ReconciliationException::query()->count());
    }
}
