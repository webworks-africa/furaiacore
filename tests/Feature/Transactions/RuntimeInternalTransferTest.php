<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Governance\Contracts\FlagSource;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Ledger\Models\Journal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class RuntimeInternalTransferTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $source;

    private Account $destination;

    private string $token;

    private FakeFlagSource $flags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->token = $this->authenticateAsCustomer();

        $this->le = LegalEntity::query()->firstOrFail();
        $this->source = $this->makeCustomerAccount('src', $this->testPrincipalId);
        $this->destination = $this->makeCustomerAccount('dst', $this->testPrincipalId);

        $this->fund($this->source, 500_000);
        $this->flags = new FakeFlagSource;
        $this->flags->setFresh(true);
        $this->app->instance(FlagSource::class, $this->flags);
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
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
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $key]));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asRuntime(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback): mixed {
                DB::statement('SET LOCAL ROLE furaia_app');
                $row = DB::selectOne('SELECT current_user AS role');
                $this->assertNotNull($row);
                $this->assertSame('furaia_app', $row->role);

                return $callback();
            });
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    public function test_runtime_transfer_posts_linked_journal_atomically(): void
    {
        $response = $this->asRuntime(fn () => $this->submitTransfer('linked', 500_000));
        $response->assertStatus(201)->assertJsonPath('state', 'SUCCEEDED');
        $journal = Journal::query()->where('id', $response->json('journal_id'))->firstOrFail();
        $this->assertSame($response->json('id'), $journal->operation_id);
        $this->assertSame('POSTED', $journal->status->value);
        $this->assertDatabaseHas('journals', ['posting_kind' => 'FUND_src', 'operation_id' => null]);
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->source->id, 'posted_minor' => 0]);
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->destination->id, 'posted_minor' => 500_000]);
        $this->assertDatabaseHas('outbox', ['aggregate_id' => $response->json('id'), 'event_type' => 'operation.succeeded']);
        $this->assertDatabaseHas('audit_events', ['resource_id' => $response->json('id'), 'event_type' => 'operation.succeeded']);
    }

    public function test_final_replay_survives_disabled_gate_and_new_key_is_not_consumed(): void
    {
        $first = $this->asRuntime(fn () => $this->submitTransfer('replay', 10_000))->assertStatus(201)->json();
        $this->flags->setFresh(false);
        $response = $this->asRuntime(fn () => $this->submitTransfer('replay', 10_000));
        $response->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');
        $second = $response->json();
        ksort($first);
        ksort($second);
        $this->assertSame($first, $second);
        $this->asRuntime(fn () => $this->submitTransfer('denied', 10_000))->assertStatus(503);
        $this->assertDatabaseMissing('idempotency', ['key' => 'denied']);
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-01')->count());
        $this->flags->setFresh(true);
        $this->asRuntime(fn () => $this->submitTransfer('denied', 10_000))->assertStatus(201);
    }

    public function test_final_conflicting_payload_is_rejected_while_gate_disabled(): void
    {
        $this->asRuntime(fn () => $this->submitTransfer('conflict', 10_000))->assertStatus(201);
        $this->flags->setFresh(false);
        $this->asRuntime(fn () => $this->submitTransfer('conflict', 20_000))->assertStatus(409);
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_unavailable_governance_does_not_claim_key(): void
    {
        $this->flags->setUnavailable();
        $this->flags->failRefresh();
        $this->asRuntime(fn () => $this->submitTransfer('unavailable', 10_000))->assertStatus(503);
        $this->assertDatabaseMissing('idempotency', ['key' => 'unavailable']);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_insufficient_funds_rolls_back_operation_journal_and_claim(): void
    {
        $this->asRuntime(fn () => $this->submitTransfer('insufficient', 500_001))
            ->assertStatus(422)->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_FUNDS');
        $this->assertDatabaseMissing('idempotency', ['key' => 'insufficient']);
        $this->assertDatabaseMissing('operations', ['business_reference' => 'ref-insufficient']);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-01')->count());
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->source->id, 'posted_minor' => 500_000]);
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->destination->id, 'posted_minor' => 0]);
    }

    public function test_source_ownership_denial_does_not_post_or_claim(): void
    {
        $this->source->owner_id = Uuid::v7()->toRfc4122();
        $this->source->save();
        $this->asRuntime(fn () => $this->submitTransfer('ownership', 10_000))->assertStatus(404);
        $this->assertDatabaseMissing('idempotency', ['key' => 'ownership']);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_outer_rollback_restores_posting_and_side_effects(): void
    {
        try {
            $this->asRuntime(function (): void {
                $this->submitTransfer('rollback', 10_000)->assertStatus(201);
                throw new \RuntimeException('ROLLBACK_TEST');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('ROLLBACK_TEST', $e->getMessage());
        }
        $this->assertDatabaseMissing('operations', ['business_reference' => 'ref-rollback']);
        $this->assertDatabaseMissing('idempotency', ['key' => 'rollback']);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-01')->count());
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->source->id, 'posted_minor' => 500_000]);
        $this->assertDatabaseHas('account_balances', ['account_id' => $this->destination->id, 'posted_minor' => 0]);
        $this->assertDatabaseCount('outbox', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_direct_posted_journal_updates_remain_denied(): void
    {
        $response = $this->asRuntime(fn () => $this->submitTransfer('immutable', 10_000))->assertStatus(201);
        foreach (['operation_id' => Uuid::v7()->toRfc4122(), 'reason_code' => 'TAMPER'] as $column => $value) {
            try {
                $this->asRuntime(fn () => DB::table('journals')->where('id', $response->json('journal_id'))->update([$column => $value]));
                $this->fail('Runtime journal UPDATE must be denied.');
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->errorInfo[0] ?? null);
            }
        }
        $this->assertDatabaseHas('journals', ['id' => $response->json('journal_id'), 'operation_id' => $response->json('id'), 'reason_code' => 'INTERNAL_TRANSFER']);
    }
}
