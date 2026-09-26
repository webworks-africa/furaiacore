<?php

declare(strict_types=1);

namespace Tests\Feature\Rail;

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
use Domain\Ledger\Models\Journal;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Models\ProviderEvent;
use Domain\Rail\Models\RailInstruction;
use Domain\Rail\Scenarios\RailScenario;
use Domain\Rail\Scenarios\RailScenarioStore;
use Domain\Transactions\Enums\HoldState;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Services\HoldExpiryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class HoldAndCallbackInvariantsTest extends TestCase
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

    /**
     * @return TestResponse<Response>
     */
    private function submitPayout(string $reference, int $amountMinor): TestResponse
    {
        return $this->postJson('/api/v1/payouts', [
            'source_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => $amountMinor],
            'beneficiary_reference' => 'ben-'.$reference,
            'reference' => $reference,
            'destination' => [
                'kind' => 'MOBILE',
                'account_number' => '254700000000',
                'account_name' => 'Test Beneficiary',
            ],
        ], ['Idempotency-Key' => $reference]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{body: string, headers: array<string, string>}
     */
    private function signCallback(array $payload): array
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $ts = (string) time();
        $kid = 'fake-k1';
        $secret = (string) config('rail.fake_keys.'.$kid);
        $sig = hash_hmac('sha256', $ts.'.'.$body, $secret);

        return [
            'body' => $body,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Fake-Signature-Kid' => $kid,
                'X-Fake-Signature' => $sig,
                'X-Fake-Timestamp' => $ts,
            ],
        ];
    }

    public function test_h02_unknown_instruction_blocks_hold_expiry(): void
    {
        // Submit a payout with a scenario that returns UNKNOWN on submit.
        $this->app->singleton(RailScenarioStore::class);
        /** @var RailScenarioStore $store */
        $store = $this->app->make(RailScenarioStore::class);

        $this->submitPayout('h02', 10_000)->assertStatus(202);

        $instruction = RailInstruction::query()->firstOrFail();
        $store->put($instruction->provider_reference, RailScenario::acceptedThenTimeout());

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction->refresh();
        $this->assertSame(InstructionState::UNKNOWN->value, $instruction->state->value);

        // Force the hold past its due date.
        Hold::query()->update(['expires_at' => now()->subMinute()]);

        $expired = app(HoldExpiryService::class)->expireDue();
        $this->assertSame(0, $expired);

        $hold = Hold::query()->firstOrFail();
        $this->assertSame(HoldState::ACTIVE->value, $hold->state->value);

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame(10_000, $srcBalance->reserved_minor);
    }

    public function test_h02_rejected_instruction_lets_hold_expire_after_timer(): void
    {
        // Simulate an instruction that never dispatches (PENDING), then
        // force its hold past expiry. The HoldExpiryService releases it.
        $this->submitPayout('h02b', 10_000)->assertStatus(202);

        Hold::query()->update(['expires_at' => now()->subMinute()]);

        $expired = app(HoldExpiryService::class)->expireDue();
        $this->assertSame(1, $expired);

        $hold = Hold::query()->firstOrFail();
        $this->assertSame(HoldState::EXPIRED->value, $hold->state->value);

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame(0, $srcBalance->reserved_minor);
    }

    public function test_p01_provider_timeout_keeps_operation_in_unknown(): void
    {
        $this->submitPayout('p01', 10_000)->assertStatus(202);

        /** @var RailScenarioStore $store */
        $store = $this->app->make(RailScenarioStore::class);
        $instruction = RailInstruction::query()->firstOrFail();
        $store->put($instruction->provider_reference, RailScenario::acceptedThenTimeout());

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction->refresh();
        $this->assertSame(InstructionState::UNKNOWN->value, $instruction->state->value);

        // No PT-05 posted because we never got ACCEPTED.
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-05')->count());
    }

    public function test_p02_duplicate_event_id_is_deduped(): void
    {
        $this->submitPayout('p02', 10_000)->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();

        $payload = [
            'event_id' => (string) Uuid::v7(),
            'reference' => $instruction->provider_reference,
            'event_type' => 'payout.succeeded',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
        ];

        $signed = $this->signCallback($payload);

        for ($i = 0; $i < 3; $i++) {
            $response = $this->call(
                'POST',
                '/api/v1/webhooks/fake',
                [],
                [],
                [],
                $this->transformHeadersToServerVars($signed['headers']),
                $signed['body'],
            );
            $response->assertStatus(202);
        }

        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-06')->count());
    }

    public function test_p03_conflicting_after_success_opens_exception(): void
    {
        $this->submitPayout('p03', 10_000)->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();

        // First: success.
        $successPayload = [
            'event_id' => (string) Uuid::v7(),
            'reference' => $instruction->provider_reference,
            'event_type' => 'payout.succeeded',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
        ];
        $signedSuccess = $this->signCallback($successPayload);
        $this->call(
            'POST',
            '/api/v1/webhooks/fake',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($signedSuccess['headers']),
            $signedSuccess['body'],
        )->assertStatus(202);

        $instruction->refresh();
        $this->assertSame(InstructionState::CONFIRMED_SUCCESS->value, $instruction->state->value);

        // Then: conflicting failure.
        $failPayload = [
            'event_id' => (string) Uuid::v7(),
            'reference' => $instruction->provider_reference,
            'event_type' => 'payout.failed',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
        ];
        $signedFail = $this->signCallback($failPayload);
        $this->call(
            'POST',
            '/api/v1/webhooks/fake',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($signedFail['headers']),
            $signedFail['body'],
        )->assertStatus(202);

        $instruction->refresh();
        $this->assertSame(InstructionState::EXCEPTION->value, $instruction->state->value);

        // Both events preserved in provider_events.
        $this->assertSame(2, ProviderEvent::query()->count());

        // No PT-07 posted on the conflicting failure.
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-07')->count());
    }
}
