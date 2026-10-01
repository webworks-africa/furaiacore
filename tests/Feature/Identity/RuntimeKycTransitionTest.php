<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\StaffRoleSeeder;
use Domain\Governance\Contracts\FlagSource;
use Domain\Identity\Enums\CustomerState;
use Domain\Identity\Enums\KycTransitionReasonCode;
use Domain\Identity\Models\Customer;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\Services\ExecuteKycTransition;
use Domain\Identity\Services\ProposeKycTransition;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class RuntimeKycTransitionTest extends TestCase
{
    use RefreshDatabase;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    private string $otherTenant = '99999999-9999-7000-8000-000000000099';

    private string $le;

    private string $evidenceA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $evidenceB = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(StaffRoleSeeder::class);

        $this->le = LegalEntity::query()->firstOrFail()->id;
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
    }

    private function makeStaff(string $name): StaffUser
    {
        return StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => $name,
            'email_ref' => strtolower($name).'-'.Uuid::v7()->toRfc4122().'@example.test',
            'status' => 'ACTIVE',
        ]);
    }

    private function grant(string $staffId, string $role, ?string $tenantId = null): void
    {
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $staffId,
            'role_code' => $role,
            'tenant_id' => $tenantId ?? $this->tenant,
            'legal_entity_id' => $this->le,
            'granted_at' => now(),
        ]);
    }

    private function principal(StaffUser $staff): StaffPrincipal
    {
        return new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());
    }

    private function makeCustomer(CustomerState $state, ?string $tenantId = null): Customer
    {
        return Customer::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => $this->le,
            'tenant_id' => $tenantId ?? $this->tenant,
            'identity_ref' => 'kyc-test-'.Uuid::v7()->toRfc4122(),
            'state' => $state->value,
            'risk_tier' => 'UNASSESSED',
            'kyc_version' => 'v0',
        ]);
    }

    private function proposer(): StaffUser
    {
        $staff = $this->makeStaff('Proposer');
        $this->grant($staff->id, 'RECONCILIATION_ANALYST');

        return $staff;
    }

    private function checker(): StaffUser
    {
        $staff = $this->makeStaff('Checker');
        $this->grant($staff->id, 'OPERATIONS_APPROVER');

        return $staff;
    }

    private function propose(
        StaffUser $proposer,
        Customer $customer,
        KycTransitionReasonCode $reason,
        ?string $evidence = null,
    ): MakerCheckerCase {
        return $this->asRuntime(fn (): MakerCheckerCase => app(ProposeKycTransition::class)->propose(
            principal: $this->principal($proposer),
            customerId: $customer->id,
            reasonCode: $reason,
            evidenceUri: 's3://evidence/'.Uuid::v7()->toRfc4122(),
            evidenceSha256: $evidence ?? $this->evidenceA,
            reasonText: 'test',
        ));
    }

    private function approve(StaffUser $checker, string $caseId): void
    {
        $case = MakerCheckerCase::query()->findOrFail($caseId);

        $this->asRuntime(fn () => app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'reviewed',
            expectedVersion: $case->version,
        ));
    }

    private function execute(
        StaffUser $checker,
        string $caseId,
        string $key = 'kyc-exec-1',
    ): MakerCheckerExecution {
        return $this->asRuntime(fn (): MakerCheckerExecution => app(ExecuteKycTransition::class)->execute(
            principal: $this->principal($checker),
            caseId: $caseId,
            idempotencyKey: $key,
        ));
    }

    private function happyPath(
        CustomerState $from,
        KycTransitionReasonCode $reason,
        CustomerState $to,
    ): void {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer($from);

        $case = $this->propose($proposer, $customer, $reason);
        $this->approve($checker, $case->id);
        $execution = $this->execute($checker, $case->id);

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);

        $customer->refresh();
        $this->assertSame($to, $customer->state);
        $this->assertSame(1, (int) $customer->kyc_lock_version);
        $this->assertSame($this->evidenceA, $customer->kyc_evidence_sha256);
        $this->assertSame('v0', $customer->kyc_version);
        $this->assertSame('UNASSESSED', $customer->risk_tier);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'kyc_transition.committed', 'resource_id' => $customer->id]);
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

    public function test_happy_path_evidence_accepted_from_review(): void
    {
        $this->happyPath(CustomerState::REVIEW, KycTransitionReasonCode::EVIDENCE_ACCEPTED, CustomerState::VERIFIED);
    }

    public function test_happy_path_evidence_rejected_from_review(): void
    {
        $this->happyPath(CustomerState::REVIEW, KycTransitionReasonCode::EVIDENCE_REJECTED, CustomerState::REJECTED);
    }

    public function test_happy_path_operator_suspension_from_verified(): void
    {
        $this->happyPath(CustomerState::VERIFIED, KycTransitionReasonCode::OPERATOR_SUSPENSION, CustomerState::SUSPENDED);
    }

    public function test_proposer_cannot_approve_own_case(): void
    {
        $staff = $this->makeStaff('Solo');
        $this->grant($staff->id, 'RECONCILIATION_ANALYST');
        $this->grant($staff->id, 'OPERATIONS_APPROVER');

        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);
        $case = $this->propose($staff, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorization denied: SELF_APPROVAL_FORBIDDEN');

        $this->approve($staff, $case->id);
    }

    public function test_tampered_payload_rejected_at_execution(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
        $this->approve($checker, $case->id);

        MakerCheckerCase::query()->whereKey($case->id)->update([
            'payload' => json_encode([
                'customer_id' => $customer->id,
                'expected_customer_state' => CustomerState::EVIDENCE_PENDING->value,
                'expected_kyc_version' => 0,
                'target_state' => CustomerState::VERIFIED->value,
                'evidence_uri' => 's3://tampered',
                'evidence_sha256' => $this->evidenceB,
                'reason_code' => KycTransitionReasonCode::EVIDENCE_ACCEPTED->value,
                'reason_text' => 'tampered',
            ]),
        ]);

        $this->expectException(CaseStateConflictException::class);
        $this->expectExceptionMessage('Case payload has changed since approval.');

        $this->execute($checker, $case->id, 'kyc-tampered');
    }

    public function test_kyc_state_changed_rejected_at_execution(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
        $this->approve($checker, $case->id);

        DB::table('customers')->where('id', $customer->id)->update([
            'state' => CustomerState::REVIEW->value,
        ]);

        $execution = $this->execute($checker, $case->id, 'kyc-state-changed');

        $this->assertSame(MakerCheckerExecutionState::FAILED, $execution->state);
        $this->assertSame(
            'KYC_STATE_CHANGED:expected='.CustomerState::EVIDENCE_PENDING->value.':actual='.CustomerState::REVIEW->value,
            $execution->failure_reason,
        );

        $customer->refresh();
        $this->assertSame(CustomerState::REVIEW, $customer->state);
        $this->assertSame(0, (int) $customer->kyc_lock_version);
        $this->assertNull($customer->kyc_evidence_sha256);
    }

    public function test_kyc_lock_version_changed_rejected_at_execution(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
        $this->approve($checker, $case->id);

        DB::table('customers')->where('id', $customer->id)->update([
            'kyc_lock_version' => DB::raw('kyc_lock_version + 1'),
        ]);

        $execution = $this->execute($checker, $case->id, 'kyc-lock-changed');

        $this->assertSame(MakerCheckerExecutionState::FAILED, $execution->state);
        $this->assertSame(
            'KYC_LOCK_VERSION_CHANGED:expected=0:actual=1',
            $execution->failure_reason,
        );

        $customer->refresh();
        $this->assertSame(CustomerState::EVIDENCE_PENDING, $customer->state);
        $this->assertSame(1, (int) $customer->kyc_lock_version);
        $this->assertNull($customer->kyc_evidence_sha256);
    }

    public function test_kyc_evidence_changed_rejected_at_execution(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED, $this->evidenceA);
        $this->approve($checker, $case->id);

        DB::table('customers')->where('id', $customer->id)->update([
            'kyc_evidence_sha256' => $this->evidenceB,
        ]);

        $execution = $this->execute($checker, $case->id, 'kyc-evidence-changed');

        $this->assertSame(MakerCheckerExecutionState::FAILED, $execution->state);
        $this->assertSame('KYC_EVIDENCE_CHANGED', $execution->failure_reason);

        $customer->refresh();
        $this->assertSame(CustomerState::EVIDENCE_PENDING, $customer->state);
        $this->assertSame(0, (int) $customer->kyc_lock_version);
        $this->assertSame($this->evidenceB, $customer->kyc_evidence_sha256);
    }

    public function test_repeated_execution_does_not_transition_twice(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
        $this->approve($checker, $case->id);

        $first = $this->execute($checker, $case->id, 'kyc-replay');
        $second = $this->execute($checker, $case->id, 'kyc-replay');

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first->state);
        $this->assertSame($first->id, $second->id);

        $customer->refresh();
        $this->assertSame(CustomerState::VERIFIED, $customer->state);
        $this->assertSame(1, (int) $customer->kyc_lock_version);
    }

    public function test_propose_cross_tenant_denied(): void
    {
        $proposer = $this->proposer();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING, $this->otherTenant);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorization denied: NO_GRANT_IN_SCOPE');

        $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
    }

    public function test_approve_cross_tenant_denied(): void
    {
        $proposer = $this->proposer();
        $checker = $this->makeStaff('OtherTenantChecker');
        $this->grant($checker->id, 'OPERATIONS_APPROVER', $this->otherTenant);

        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorization denied: NO_GRANT_IN_SCOPE');

        $this->approve($checker, $case->id);
    }

    public function test_propose_rejects_unreachable_transition(): void
    {
        $proposer = $this->proposer();
        $customer = $this->makeCustomer(CustomerState::NOT_STARTED);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'KYC_GUARD_REJECTED:'.KycTransitionReasonCode::EVIDENCE_ACCEPTED->value.':'.CustomerState::NOT_STARTED->value,
        );

        $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
    }

    public function test_kyc_remains_available_while_money_writes_disabled(): void
    {
        $flags = new FakeFlagSource;
        $flags->setFresh(false);
        $this->app->instance(FlagSource::class, $flags);
        $this->happyPath(CustomerState::REVIEW, KycTransitionReasonCode::EVIDENCE_ACCEPTED, CustomerState::VERIFIED);
        $this->assertDatabaseCount('journals', 0);
    }

    public function test_outer_rollback_restores_customer_execution_and_audit(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::REVIEW);
        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);
        $this->approve($checker, $case->id);
        $auditCount = DB::table('audit_events')->count();
        try {
            $this->asRuntime(function () use ($checker, $case): void {
                $execution = $this->execute($checker, $case->id, 'rollback');
                $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);
                throw new \RuntimeException('ROLLBACK_TEST');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('ROLLBACK_TEST', $e->getMessage());
        }
        $customer->refresh();
        $this->assertSame(CustomerState::REVIEW, $customer->state);
        $this->assertSame(0, $customer->kyc_lock_version);
        $this->assertNull($customer->kyc_evidence_sha256);
        $this->assertDatabaseMissing('maker_checker_executions', ['case_id' => $case->id, 'idempotency_key' => 'rollback']);
        $this->assertDatabaseCount('audit_events', $auditCount);
    }

    public function test_customer_identity_scope_and_delete_remain_denied(): void
    {
        $customer = $this->makeCustomer(CustomerState::REVIEW);
        foreach (['tenant_id' => $this->otherTenant, 'legal_entity_id' => Uuid::v7()->toRfc4122(), 'identity_ref' => 'TAMPER', 'id' => Uuid::v7()->toRfc4122()] as $column => $value) {
            try {
                $this->asRuntime(fn () => DB::table('customers')->where('id', $customer->id)->update([$column => $value]));
                $this->fail('Runtime identity/scope UPDATE must be denied.');
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->errorInfo[0] ?? null);
            }
        }
        try {
            $this->asRuntime(fn () => DB::table('customers')->where('id', $customer->id)->delete());
            $this->fail('Runtime customer DELETE must be denied.');
        } catch (QueryException $e) {
            $this->assertSame('42501', $e->errorInfo[0] ?? null);
        }
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'tenant_id' => $this->tenant, 'legal_entity_id' => $this->le, 'identity_ref' => $customer->identity_ref]);
    }
}
