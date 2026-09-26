<?php

declare(strict_types=1);

namespace Tests\Feature\Reconciliation;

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

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();
        $this->safeguarding = Account::query()->where('code', '1000')->firstOrFail();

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
        $gateway = app(PostingGateway::class);
        $gateway->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $this->le->id,
            currency: 'KES',
            postingKind: 'FUND',
            reasonCode: 'SEED',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($this->safeguarding->id, Side::DEBIT, $amount, 1),
                new JournalDraftLine($this->customer->id, Side::CREDIT, $amount, 2),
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
