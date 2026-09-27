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
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Reconciliation\Models\ReconciliationRun;
use Domain\Reconciliation\Services\FakeStatementSource;
use Domain\Reconciliation\Services\ReconciliationRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ReconciliationRunnerTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $source;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->token = $this->authenticateAsCustomer();
        app(FakeStatementSource::class)->clear();

        $this->le = LegalEntity::query()->firstOrFail();
        $this->source = $this->makeCustomerAccount('src', $this->testPrincipalId);
        $this->fund($this->source, 500_000);
    }

    private function makeCustomerAccount(string $code, string $ownerId): Account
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
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $reference]))->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);
    }

    public function test_no_statement_produces_a_completed_run_with_zero_counts(): void
    {
        $result = app(ReconciliationRunner::class)->run(
            $this->le->id,
            'KES',
            new \DateTimeImmutable('2026-09-26'),
        );

        $this->assertSame('NO_STATEMENT', $result['outcome']);
        $this->assertSame('COMPLETED', $result['run']->state);
        $this->assertSame(0, $result['run']->ingested_count);
    }

    public function test_exact_match_completes_with_ok_threshold(): void
    {
        $this->submitPayout('rec-run-1', 10_000);
        $instruction = RailInstruction::query()->firstOrFail();

        /** @var FakeStatementSource $source */
        $source = app(FakeStatementSource::class);
        $source->register(
            $this->le->id,
            'KES',
            '2026-09-26',
            [[
                'row_number' => 1,
                'provider_reference' => $instruction->provider_reference,
                'currency' => 'KES',
                'amount_minor' => 10_000,
                'direction' => 'OUT',
                'occurred_at' => '2026-09-26T10:00:00+00:00',
                'settlement_date' => '2026-09-26',
            ]],
            'file://statements/2026-09-26.txt',
        );

        $result = app(ReconciliationRunner::class)->run(
            $this->le->id,
            'KES',
            new \DateTimeImmutable('2026-09-26'),
        );

        $this->assertSame('COMPLETED', $result['outcome']);
        $this->assertSame('OK', $result['run']->threshold_decision);
        $this->assertSame(1, $result['run']->ingested_count);
        $this->assertSame(1, $result['run']->matched_count);
        $this->assertSame(0, $result['run']->exception_count);
    }

    public function test_rerunning_same_file_is_idempotent(): void
    {
        /** @var FakeStatementSource $source */
        $source = app(FakeStatementSource::class);
        $source->register(
            $this->le->id,
            'KES',
            '2026-09-26',
            [[
                'row_number' => 1,
                'provider_reference' => 'orphan-1',
                'currency' => 'KES',
                'amount_minor' => 5_000,
                'direction' => 'OUT',
                'occurred_at' => '2026-09-26T10:00:00+00:00',
                'settlement_date' => '2026-09-26',
            ]],
            'file://statements/2026-09-26.txt',
        );

        $runner = app(ReconciliationRunner::class);

        $first = $runner->run($this->le->id, 'KES', new \DateTimeImmutable('2026-09-26'));
        $second = $runner->run($this->le->id, 'KES', new \DateTimeImmutable('2026-09-26'));

        $this->assertSame('COMPLETED', $first['outcome']);
        $this->assertSame('IDEMPOTENT_REPLAY', $second['outcome']);
        $this->assertSame($first['run']->id, $second['run']->id);
        $this->assertSame(1, ReconciliationRun::query()->count());
    }

    public function test_changed_file_for_same_period_opens_amended_exception(): void
    {
        /** @var FakeStatementSource $source */
        $source = app(FakeStatementSource::class);

        $source->register(
            $this->le->id,
            'KES',
            '2026-09-26',
            [[
                'row_number' => 1,
                'provider_reference' => 'orphan-1',
                'currency' => 'KES',
                'amount_minor' => 5_000,
                'direction' => 'OUT',
                'occurred_at' => '2026-09-26T10:00:00+00:00',
                'settlement_date' => '2026-09-26',
            ]],
            'file://statements/2026-09-26.txt',
        );

        $runner = app(ReconciliationRunner::class);
        $runner->run($this->le->id, 'KES', new \DateTimeImmutable('2026-09-26'));

        // A changed file arrives for the same period.
        $source->register(
            $this->le->id,
            'KES',
            '2026-09-26',
            [[
                'row_number' => 1,
                'provider_reference' => 'orphan-1',
                'currency' => 'KES',
                'amount_minor' => 5_000,
                'direction' => 'OUT',
                'occurred_at' => '2026-09-26T10:00:00+00:00',
                'settlement_date' => '2026-09-26',
                'note' => 'amended',
            ]],
            'file://statements/2026-09-26-amended.txt',
        );

        $second = $runner->run($this->le->id, 'KES', new \DateTimeImmutable('2026-09-26'));

        $this->assertSame('AMENDED_FILE', $second['outcome']);
        $this->assertSame('AMENDED', $second['run']->state);
        $this->assertSame(1, ReconciliationException::query()->where('category', 'AMENDED_FILE')->count());

        // Original completed run remains intact.
        $this->assertSame(1, ReconciliationRun::query()->where('state', 'COMPLETED')->count());
    }

    public function test_breach_threshold_triggers_alert_and_records_delivery(): void
    {
        config(['reconciliation.breach_threshold_minor' => 1]);

        /** @var FakeStatementSource $source */
        $source = app(FakeStatementSource::class);
        $source->register(
            $this->le->id,
            'KES',
            '2026-09-26',
            [[
                'row_number' => 1,
                'provider_reference' => 'orphan-breach',
                'currency' => 'KES',
                'amount_minor' => 100_000,
                'direction' => 'OUT',
                'occurred_at' => '2026-09-26T10:00:00+00:00',
                'settlement_date' => '2026-09-26',
            ]],
            'file://statements/2026-09-26.txt',
        );

        // Force the runner to see the new threshold.
        $this->app->forgetInstance(ReconciliationRunner::class);

        $result = app(ReconciliationRunner::class)->run(
            $this->le->id,
            'KES',
            new \DateTimeImmutable('2026-09-26'),
        );

        $run = $result['run'];
        $this->assertSame('BREACH', $run->threshold_decision);
        $this->assertSame('DELIVERED', $run->alert_state);
    }

    public function test_failed_ingestion_leaves_previous_completed_run_intact(): void
    {
        /** @var FakeStatementSource $source */
        $source = app(FakeStatementSource::class);
        $source->register(
            $this->le->id,
            'KES',
            '2026-09-26',
            [[
                'row_number' => 1,
                'provider_reference' => 'orphan-1',
                'currency' => 'KES',
                'amount_minor' => 5_000,
                'direction' => 'OUT',
                'occurred_at' => '2026-09-26T10:00:00+00:00',
                'settlement_date' => '2026-09-26',
            ]],
            'file://statements/2026-09-26.txt',
        );

        $runner = app(ReconciliationRunner::class);
        $runner->run($this->le->id, 'KES', new \DateTimeImmutable('2026-09-26'));

        $completedCountBefore = ReconciliationRun::query()->where('state', 'COMPLETED')->count();

        // Force a broken row that fails ingestion.
        $source->register(
            $this->le->id,
            'KES',
            '2026-09-27',
            [[
                'row_number' => 1,
                'provider_reference' => 'broken',
                'currency' => 'KES',
                'amount_minor' => 5_000,
                'direction' => 'INVALID',   // fails the direction check
                'occurred_at' => '2026-09-27T10:00:00+00:00',
                'settlement_date' => '2026-09-27',
            ]],
            'file://statements/2026-09-27.txt',
        );

        $result = $runner->run($this->le->id, 'KES', new \DateTimeImmutable('2026-09-27'));

        $this->assertSame('FAILED', $result['outcome']);
        $this->assertSame('FAILED', $result['run']->state);
        $this->assertSame($completedCountBefore, ReconciliationRun::query()->where('state', 'COMPLETED')->count());
    }
}
