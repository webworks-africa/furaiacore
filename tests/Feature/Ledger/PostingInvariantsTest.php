<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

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
use Domain\Ledger\Exceptions\JournalPostException;
use Domain\Ledger\Models\Journal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class PostingInvariantsTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $customerA;

    private Account $customerB;

    private Account $revenue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();

        $this->customerA = $this->makeCustomerAccount('cust-a');
        $this->customerB = $this->makeCustomerAccount('cust-b');

        $this->revenue = Account::query()
            ->where('code', '4000')
            ->firstOrFail();
    }

    private function makeCustomerAccount(string $code): Account
    {
        $account = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
            'currency' => 'KES',
            'code' => $code,
            'owner_kind' => 'CUSTOMER',
            'owner_id' => null,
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
        $gateway = app(PostingGateway::class);

        $gateway->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $this->le->id,
            currency: 'KES',
            postingKind: 'FUND_'.$account->code,
            reasonCode: 'SEED',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($this->revenue->id, Side::DEBIT, $amountMinor, 1),
                new JournalDraftLine($account->id, Side::CREDIT, $amountMinor, 2),
            ],
        ));
    }

    public function test_l01_every_posted_journal_balances_by_currency(): void
    {
        $this->fund($this->customerA, 100_000);

        $unbalanced = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'POSTED')
            ->selectRaw('j.id, sum(case when l.side = ? then l.amount_minor else -l.amount_minor end) as net', ['DEBIT'])
            ->groupBy('j.id')
            ->havingRaw('sum(case when l.side = ? then l.amount_minor else -l.amount_minor end) <> 0', ['DEBIT'])
            ->get();

        $this->assertCount(0, $unbalanced, 'Every posted journal must balance.');

        $projection = AccountBalance::query()->where('account_id', $this->customerA->id)->firstOrFail();

        $replay = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'POSTED')
            ->where('l.account_id', $this->customerA->id)
            ->selectRaw("coalesce(sum(case when l.side = 'CREDIT' then l.amount_minor else -l.amount_minor end), 0) as total")
            ->value('total');

        $this->assertSame((int) $replay, $projection->posted_minor);
    }

    public function test_l02_unbalanced_or_mismatched_journal_rolls_back(): void
    {
        $gateway = app(PostingGateway::class);

        $this->expectException(JournalPostException::class);

        $gateway->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $this->le->id,
            currency: 'KES',
            postingKind: 'BAD',
            reasonCode: 'TEST',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($this->customerA->id, Side::DEBIT, 500, 1),
                new JournalDraftLine($this->customerB->id, Side::CREDIT, 1000, 2),
            ],
        ));

        $this->assertSame(0, Journal::query()->count());
        $this->assertSame(0, DB::table('journal_lines')->count());
    }

    public function test_l03_overflow_amounts_rejected(): void
    {
        $gateway = app(PostingGateway::class);

        $this->expectException(JournalPostException::class);

        $gateway->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $this->le->id,
            currency: 'KES',
            postingKind: 'OVERFLOW',
            reasonCode: 'TEST',
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($this->customerA->id, Side::DEBIT, PHP_INT_MAX, 1),
                new JournalDraftLine($this->customerA->id, Side::DEBIT, PHP_INT_MAX, 2),
                new JournalDraftLine($this->customerB->id, Side::CREDIT, PHP_INT_MAX, 3),
                new JournalDraftLine($this->customerB->id, Side::CREDIT, PHP_INT_MAX, 4),
            ],
        ));
    }

    public function test_l04_direct_dml_on_posted_journal_lines_is_denied_for_app_role(): void
    {
        $this->fund($this->customerA, 100_000);

        $appConn = DB::connection('pgsql_app');

        $this->expectException(QueryException::class);

        $appConn->table('journal_lines')->update(['amount_minor' => 9999]);
    }

    public function test_l04b_direct_dml_on_journals_is_denied_for_app_role(): void
    {
        $this->fund($this->customerA, 100_000);

        $appConn = DB::connection('pgsql_app');

        $this->expectException(QueryException::class);

        $appConn->table('journals')->update(['status' => 'DRAFT']);
    }

    public function test_l04c_app_role_cannot_write_account_balances_directly(): void
    {
        $this->fund($this->customerA, 100_000);

        $appConn = DB::connection('pgsql_app');

        $this->expectException(QueryException::class);

        $appConn->table('account_balances')->update(['posted_minor' => 0]);
    }

    public function test_l05_second_reversal_denied(): void
    {
        $gateway = app(PostingGateway::class);

        $this->fund($this->customerA, 100_000);

        $original = Journal::query()
            ->where('posting_kind', 'FUND_'.$this->customerA->code)
            ->firstOrFail();

        $gateway->reverse($original, 'REVERSAL', 'TEST', new \DateTimeImmutable('now'));

        $this->expectException(JournalPostException::class);
        $gateway->reverse($original, 'REVERSAL', 'TEST', new \DateTimeImmutable('now'));
    }
}
