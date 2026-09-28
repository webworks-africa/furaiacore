<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Database\Seeders\AdjustmentTemplateSeeder;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\StaffRoleSeeder;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Adjustments\Services\ExecuteAdjustmentCase;
use Domain\Adjustments\Services\ProposeAdjustment;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Services\DefaultMoneyWritesGate;
use Domain\Identity\Enums\KycTransitionReasonCode;
use Domain\Identity\Models\Customer;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\Services\ExecuteKycTransition;
use Domain\Identity\Services\ProposeKycTransition;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Ledger\Models\Journal;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Domain\Transactions\Models\Hold;
use Domain\Transactions\Models\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class MoneyWritesGateIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private LegalEntity $le;

    private Account $source;

    private Account $destination;

    private string $principalId = '00000000-0000-7000-8000-000000000001';

    // Must match TestCase::$testTenantId. The sandbox token issued by
    // TestCase::authenticateAsCustomer() is bound to that tenant, and
    // PostgresBalanceGateway::resolveSpendable filters accounts on the
    // principal's tenant. A mismatch makes the source account
    // unresolvable and the handler throws Source account not usable.
    private string $tenantId = '00000000-0000-7000-8000-000000000002';

    private string $token;

    private FakeFlagSource $flagSource;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->seed(StaffRoleSeeder::class);
        $this->seed(AdjustmentTemplateSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail();

        // Bind the gate with a controllable source. Default is fresh-true.
        $this->flagSource = new FakeFlagSource;
        $this->flagSource->setFresh(true);
        $this->app->singleton(
            MoneyWritesGate::class,
            fn () => new DefaultMoneyWritesGate(
                source: $this->flagSource,
                maxAgeSeconds: 90,
            ),
        );

        $this->token = $this->authenticateAsCustomer();

        $this->source = $this->makeAccount('src', $this->principalId, $this->tenantId);
        $this->destination = $this->makeAccount('dst', $this->principalId, $this->tenantId);

        $this->fund($this->source, 500_000);
    }

    private function makeAccount(string $code, string $ownerId, string $tenantId): Account
    {
        $account = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
            'tenant_id' => $tenantId,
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
    private function submitTransfer(string $key, int $amountMinor): TestResponse
    {
        return $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => $this->source->id,
            'destination_account_id' => $this->destination->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => $amountMinor],
            'reference' => 'ref-'.$key,
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => $key]));
    }

    public function test_internal_transfer_denied_when_gate_is_fresh_false(): void
    {
        $this->flagSource->setFresh(false);

        $response = $this->submitTransfer('gate-deny-1', 10_000);

        $response->assertStatus(503);
        $response->assertJsonPath('error.code', 'MONEY_WRITES_DISABLED');

        $this->assertSame(0, Operation::query()->count());
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-01')->count());
        $this->assertSame(0, DB::table('idempotency')->count());

        $srcBalance = AccountBalance::query()->where('account_id', $this->source->id)->firstOrFail();
        $this->assertSame(500_000, $srcBalance->posted_minor);
    }

    public function test_internal_transfer_denied_when_gate_is_unavailable(): void
    {
        $this->flagSource->setStale(true, 200);
        $this->flagSource->failRefresh();

        $response = $this->submitTransfer('gate-deny-2', 10_000);

        $response->assertStatus(503);
        $response->assertJsonPath('error.code', 'MONEY_WRITES_GATE_UNAVAILABLE');

        $this->assertSame(0, Operation::query()->count());
        $this->assertSame(0, DB::table('idempotency')->count());
    }

    public function test_exact_replay_succeeds_while_gate_is_fresh_false(): void
    {
        // First request under fresh-true. It should succeed and finalize.
        $first = $this->submitTransfer('replay-key', 10_000);
        $first->assertStatus(201);
        $firstBody = $first->json();

        // Gate goes false. Replay of the finalized request must still
        // return the stored body. An exact replay does not consume a
        // new claim and must not be blocked by the gate.
        $this->flagSource->setFresh(false);

        $second = $this->submitTransfer('replay-key', 10_000);
        $second->assertStatus(201);
        $second->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($firstBody['id'], $second->json('id'));

        // Only one operation and one journal.
        $this->assertSame(1, Operation::query()->count());
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_conflicting_fingerprint_replays_as_409_while_gate_is_fresh_false(): void
    {
        $this->submitTransfer('conflict-key', 10_000)->assertStatus(201);

        $this->flagSource->setFresh(false);

        // Same key, different amount -> fingerprint mismatch.
        $response = $this->submitTransfer('conflict-key', 20_000);

        $response->assertStatus(409);
        $response->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        $this->assertSame(1, Operation::query()->count());
    }

    public function test_retry_after_gate_returns_to_true_completes_with_same_key(): void
    {
        $this->flagSource->setFresh(false);

        $denied = $this->submitTransfer('retry-key', 10_000);
        $denied->assertStatus(503);
        $denied->assertJsonPath('error.code', 'MONEY_WRITES_DISABLED');

        // No operation, no idempotency row.
        $this->assertSame(0, Operation::query()->count());
        $this->assertSame(0, DB::table('idempotency')->count());

        // Gate returns to true. Same key succeeds.
        $this->flagSource->setFresh(true);

        $response = $this->submitTransfer('retry-key', 10_000);
        $response->assertStatus(201);
        $response->assertJsonPath('state', 'SUCCEEDED');

        $this->assertSame(1, Operation::query()->count());
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-01')->count());
    }

    public function test_payout_denied_when_gate_is_fresh_false(): void
    {
        $this->flagSource->setFresh(false);

        $response = $this->postJson('/api/v1/payouts', [
            'source_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 10_000],
            'beneficiary_reference' => 'ben-1',
            'reference' => 'payout-denied',
            'destination' => [
                'kind' => 'MOBILE',
                'account_number' => '254700000000',
                'account_name' => 'Ben',
            ],
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'payout-denied']));

        $response->assertStatus(503);
        $response->assertJsonPath('error.code', 'MONEY_WRITES_DISABLED');

        $this->assertSame(0, Operation::query()->count());
        $this->assertSame(0, Hold::query()->count());
        $this->assertSame(0, DB::table('idempotency')->count());
    }

    public function test_collection_denied_when_gate_is_fresh_false(): void
    {
        $this->flagSource->setFresh(false);

        $response = $this->postJson('/api/v1/collections', [
            'destination_account_id' => $this->source->id,
            'amount' => ['currency' => 'KES', 'amount_minor' => 10_000],
            'payer_reference' => '254700111111',
            'reference' => 'collection-denied',
        ], array_merge($this->bearer($this->token), ['Idempotency-Key' => 'collection-denied']));

        $response->assertStatus(503);
        $response->assertJsonPath('error.code', 'MONEY_WRITES_DISABLED');

        $this->assertSame(0, Operation::query()->count());
        $this->assertSame(0, DB::table('idempotency')->count());
    }

    public function test_pt15_execution_blocked_retryably_when_gate_is_fresh_false(): void
    {
        [$maker, $checker] = $this->makeAdjustmentStaff();

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenantId,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 's3://evidence/1.pdf',
            caseReference: 'OPS-1',
        );

        $this->approveAdjustment($checker, $case->id);

        // Gate goes false. Execute must return BLOCKED, not FAILED.
        $this->flagSource->setFresh(false);

        $execution = app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-blocked-1',
        );

        $this->assertSame(MakerCheckerExecutionState::BLOCKED, $execution->state);
        $this->assertSame('MONEY_WRITES_DISABLED', $execution->failure_reason);
        $this->assertNull($execution->completed_at);

        // No journal posted.
        $this->assertSame(0, Journal::query()->where('posting_kind', 'PT-15')->count());

        // The case is still APPROVED.
        $case->refresh();
        $this->assertSame(MakerCheckerState::APPROVED, $case->state);

        // Retry with the same key once the gate returns to true.
        $this->flagSource->setFresh(true);

        $retry = app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-blocked-1',
        );

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $retry->state);
        $this->assertSame($execution->id, $retry->id);
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-15')->count());
    }

    public function test_pt15_execution_blocked_with_unavailable_gate_then_retried(): void
    {
        [$maker, $checker] = $this->makeAdjustmentStaff();

        $template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();

        $case = app(ProposeAdjustment::class)->propose(
            principal: $this->principal($maker),
            tenantId: $this->tenantId,
            templateId: $template->id,
            legalEntityId: $this->le->id,
            currency: 'KES',
            amountMinor: 5_000,
            reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'test',
            evidenceUri: 's3://evidence/2.pdf',
            caseReference: 'OPS-2',
        );

        $this->approveAdjustment($checker, $case->id);

        // Stale snapshot and failing refresh -> BLOCKED with
        // MONEY_WRITES_GATE_UNAVAILABLE.
        $this->flagSource->setStale(true, 200);
        $this->flagSource->failRefresh();

        $execution = app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-blocked-2',
        );

        $this->assertSame(MakerCheckerExecutionState::BLOCKED, $execution->state);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $execution->failure_reason);

        // Refresh succeeds and returns true.
        $this->flagSource->setFresh(true);

        $retry = app(ExecuteAdjustmentCase::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'adj-blocked-2',
        );

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $retry->state);
        $this->assertSame(1, Journal::query()->where('posting_kind', 'PT-15')->count());
    }

    public function test_kyc_transition_succeeds_while_gate_is_fresh_false(): void
    {
        // KYC transitions are not money writes. They must remain
        // available when furaia.money_writes_enabled is false.
        $this->flagSource->setFresh(false);

        $proposer = StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => 'KycProposer',
            'email_ref' => 'kyc-proposer-'.Uuid::v7()->toRfc4122().'@example.test',
            'status' => 'ACTIVE',
        ]);
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $proposer->id,
            'role_code' => 'RECONCILIATION_ANALYST',
            'tenant_id' => $this->tenantId,
            'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);

        $checker = StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => 'KycChecker',
            'email_ref' => 'kyc-checker-'.Uuid::v7()->toRfc4122().'@example.test',
            'status' => 'ACTIVE',
        ]);
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $checker->id,
            'role_code' => 'OPERATIONS_APPROVER',
            'tenant_id' => $this->tenantId,
            'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);

        $customer = Customer::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le->id,
            'tenant_id' => $this->tenantId,
            'identity_ref' => 'kyc-gate-test-'.Uuid::v7()->toRfc4122(),
            'state' => 'EVIDENCE_PENDING',
            'risk_tier' => 'UNASSESSED',
            'kyc_version' => 'v0',
        ]);

        $case = app(ProposeKycTransition::class)->propose(
            principal: $this->principal($proposer),
            customerId: $customer->id,
            reasonCode: KycTransitionReasonCode::EVIDENCE_ACCEPTED,
            evidenceUri: 's3://evidence/kyc.pdf',
            evidenceSha256: str_repeat('a', 64),
            reasonText: 'evidence accepted',
        );

        $approved = MakerCheckerCase::query()->findOrFail($case->id);
        app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $approved->id,
            reason: 'reviewed',
            expectedVersion: $approved->version,
        );

        $execution = app(ExecuteKycTransition::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'kyc-under-flag-off',
        );

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);
    }

    private function principal(StaffUser $staff): StaffPrincipal
    {
        return new StaffPrincipal($staff->id, 'cred-'.Str::uuid());
    }

    /**
     * @return array{0: StaffUser, 1: StaffUser}
     */
    private function makeAdjustmentStaff(): array
    {
        $maker = StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => 'AdjMaker',
            'email_ref' => 'adj-maker-'.Uuid::v7()->toRfc4122().'@example.test',
            'status' => 'ACTIVE',
        ]);
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $maker->id,
            'role_code' => 'FINANCE_CONTROLLER',
            'tenant_id' => $this->tenantId,
            'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);

        $checker = StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => 'AdjChecker',
            'email_ref' => 'adj-checker-'.Uuid::v7()->toRfc4122().'@example.test',
            'status' => 'ACTIVE',
        ]);
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $checker->id,
            'role_code' => 'OPERATIONS_APPROVER',
            'tenant_id' => $this->tenantId,
            'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);

        return [$maker, $checker];
    }

    private function approveAdjustment(StaffUser $checker, string $caseId): void
    {
        $case = MakerCheckerCase::query()->findOrFail($caseId);

        app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'reviewed',
            expectedVersion: $case->version,
        );
    }
}
