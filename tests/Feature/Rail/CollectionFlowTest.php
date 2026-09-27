<?php

declare(strict_types=1);

namespace Tests\Feature\Rail;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Identity\Models\LegalEntity;
use Domain\Ledger\Models\Journal;
use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Enums\OperationState;
use Domain\Transactions\Models\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class CollectionFlowTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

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
        $this->destination = $this->makeCustomerAccount('dst', $this->testPrincipalId);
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

    /**
     * @return TestResponse<Response>
     */
    private function submitCollection(string $reference, int $amountMinor): TestResponse
    {
        return $this->postJson('/api/v1/collections', [
            'destination_account_id' => $this->destination->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => $amountMinor],
            'payer_reference' => '254700111111',
            'reference' => $reference,
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $reference]));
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

    public function test_collection_creates_operation_and_instruction(): void
    {
        $this->submitCollection('c-1', 50_000)->assertStatus(202);

        $this->assertSame(1, RailInstruction::query()->where('state', InstructionState::PENDING->value)->count());
        $operation = Operation::query()->firstOrFail();
        $this->assertSame(OperationState::RECEIVED->value, $operation->state->value);
    }

    public function test_collection_received_posts_pt03(): void
    {
        $this->submitCollection('c-2', 50_000)->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();

        $payload = [
            'event_id' => (string) Uuid::v7(),
            'reference' => $instruction->provider_reference,
            'event_type' => 'collection.received',
            'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
        ];
        $signed = $this->signCallback($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/fake',
            [],
            [],
            [],
            $this->transformHeadersToServerVars($signed['headers']),
            $signed['body'],
        )->assertStatus(202);

        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-03')->count());

        $balance = AccountBalance::query()->where('account_id', $this->destination->id)->firstOrFail();
        $this->assertSame(50_000, $balance->posted_minor);

        $operation = Operation::query()->firstOrFail();
        $this->assertSame(OperationState::SUBMITTED->value, $operation->state->value);
    }

    public function test_collection_settled_posts_pt04_and_marks_succeeded(): void
    {
        $this->submitCollection('c-3', 50_000)->assertStatus(202);

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $worker->runOnce(batchSize: 10, maxAttempts: 3);

        $instruction = RailInstruction::query()->firstOrFail();

        foreach (['collection.received', 'collection.settled'] as $eventType) {
            $payload = [
                'event_id' => (string) Uuid::v7(),
                'reference' => $instruction->provider_reference,
                'event_type' => $eventType,
                'occurred_at' => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
            ];
            $signed = $this->signCallback($payload);
            $this->call(
                'POST',
                '/api/v1/webhooks/fake',
                [],
                [],
                [],
                $this->transformHeadersToServerVars($signed['headers']),
                $signed['body'],
            )->assertStatus(202);
        }

        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-03')->count());
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-04')->count());

        $operation = Operation::query()->firstOrFail();
        $this->assertSame(OperationState::SUCCEEDED->value, $operation->state->value);
    }
}
