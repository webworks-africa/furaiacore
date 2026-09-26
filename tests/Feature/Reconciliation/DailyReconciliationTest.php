<?php

declare(strict_types=1);

namespace Tests\Feature\Reconciliation;

use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Identity\Models\LegalEntity;
use Domain\Reconciliation\Contracts\DailyReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class DailyReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $customer;

    private Account $safeguarding;

    private Account $revenue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\CurrencySeeder::class);
        $this->seed(\Database\Seeders\LegalEntitySeeder::class);
        $this->seed(\Database\Seeders\ChartOfAccountsSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();
        $this->safeguarding = Account::query()->where('code', '1000')->firstOrFail();
        $this->revenue = Account::query()->where('code', '4000')->firstOrFail();

        $this->customer = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
            'currency' => 'KES',
            'code' => 'cust-1',
            'owner_kind' => 'CUSTOMER',
            'owner_id' => '00000000-0000-7000-8000-000000000001',
            'class' => 'LIABILITY',
            'normal_side' => 'CREDIT',
            'spendable' => true,
            'allows_negative' => false,
            'state' => 'OPEN',
        ]);

        AccountBalance::create([
            'account_id' => $this->customer->id,
            'posted_minor' => 0,
            'reserved_minor' => 0,
            'version' => 0,
        ]);
    }

    private function postFiat(int $amount): void
    {
        $gateway = app(\Domain\Ledger\Contracts\PostingGateway::class);
        $gateway->post(new \Domain\Ledger\DTO\JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $this->le->id,
            currency: 'KES',
            postingKind: 'FUND',
            reasonCode: 'SEED',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new \Domain\Ledger\DTO\JournalDraftLine($this->safeguarding->id, \Domain\Accounts\Enums\Side::DEBIT, $amount, 1),
                new \Domain\Ledger\DTO\JournalDraftLine($this->customer->id, \Domain\Accounts\Enums\Side::CREDIT, $amount, 2),
            ],
        ));
    }

    public function test_daily_equation_reconciles_when_safeguarding_matches_customer_liabilities(): void
    {
        $this->postFiat(100_000);

        $result = app(DailyReconciliationService::class)->compute(
            $this->le->id,
            'KES',
            now()->toDateString(),
        );

        $this->assertTrue($result['reconciled']);
        $this->assertSame(100_000, $result['customer_liabilities_minor']);
        $this->assertSame(100_000, $result['safeguarding_minor']);
        $this->assertSame(0, $result['safeguarding_variance_minor']);
    }
}