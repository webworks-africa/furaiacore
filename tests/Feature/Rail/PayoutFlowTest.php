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
use Domain\Rail\Models\RailInstruction;
use Domain\Rail\Scenarios\RailScenarioStore;
use Domain\Transactions\Enums\HoldState;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Models\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class PayoutFlowTest extends TestCase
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

        // Ensure the FakeRailAdapter is used with a clean scenario store.
        $this->app->forgetInstance(RailScenarioStore::class);
        $this->app->singleton(RailScenarioStore::class);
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

    public function test_payout_reserves_hold_and_enqueues_rail_submit(): void
    {
        $response = $this->submitPayout('po-1', 10_000);

        $response->assertStatus(202);
        $response->assertJsonPath('state', 'RESERVED');

        $this->assertSame(1, Hold::query()->where('state', HoldState::ACTIVE->value)->count());
        $this->assertSame(1, RailInstruction::query()->where('state', InstructionState::PENDING->value)->count());

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame(500_000, $srcBalance->posted_minor);
        $this->assertSame(10_000, $srcBalance->reserved_minor);
    }

    public function test_outbox_worker_submits_instruction_to_fake_rail(): void
    {
        $this->submitPayout('po-2', 10_000)->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();
        $this->assertSame(InstructionState::SUBMITTED->value, $instruction->state->value);
        $this->assertSame('ACCEPTED', $instruction->last_provider_state);
    }

    public function test_success_callback_posts_pt06_and_captures_hold(): void
    {
        $this->submitPayout('po-3', 10_000)->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();

        $signed = $this->signCallback([
            'event_id' => (string) Uuid::v7(),
            'reference' => $instruction->provider_reference,
            'event_type' => 'payout.succeeded',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
        ]);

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

        $instruction->refresh();
        $this->assertSame(InstructionState::CONFIRMED_SUCCESS->value, $instruction->state->value);

        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-06')->count());

        $hold = Hold::query()->firstOrFail();
        $this->assertSame(HoldState::CAPTURED->value, $hold->state->value);

        $operation = Operation::query()->firstOrFail();
        $this->assertSame(OperationState::SUCCEEDED->value, $operation->state->value);
    }

    public function test_duplicate_callback_is_idempotent(): void
    {
        $this->submitPayout('po-4', 10_000)->assertStatus(202);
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

    public function test_invalid_signature_is_rejected(): void
    {
        $this->submitPayout('po-5', 10_000)->assertStatus(202);
        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();

        $signed = $this->signCallback([
            'event_id' => (string) Uuid::v7(),
            'reference' => $instruction->provider_reference,
            'event_type' => 'payout.succeeded',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
        ]);

        // Corrupt the signature.
        $headers = $signed['headers'];
        $headers['X-Fake-Signature'] = 'deadbeef';

        $response = $this->call(
            'POST',
            '/api/v1/webhooks/fake',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($headers),
            $signed['body'],
        );

        $response->assertStatus(401);
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-06')->count());
    }
}
