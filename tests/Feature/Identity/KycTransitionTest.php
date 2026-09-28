<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\StaffRoleSeeder;
use Domain\Identity\Enums\CustomerState;
use Domain\Identity\Enums\KycTransitionReasonCode;
use Domain\Identity\Models\Customer;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\Services\ExecuteKycTransition;
use Domain\Identity\Services\ProposeKycTransition;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

/**
 * Governed KYC transitions via maker-checker.
 *
 * NOT_STARTED has no governed entry into the evidence pipeline in this
 * batch. The only governed transitions from NOT_STARTED are
 * SANCTIONS_HIT, OPERATOR_SUSPENSION, and CUSTOMER_WITHDRAWN.
 *
 * Two "rejected" concepts appear below and are named distinctly:
 *   $caseRejected     a maker-checker case in MakerCheckerState::REJECTED
 *   $customerRejected a customer in CustomerState::REJECTED
 *
 * The prior-actor separation branch is covered by
 * Tests\Feature\Staff\SeparationOfDutiesTest::test_prior_actor_cannot_approve,
 * which exercises PostgresStaffAuthorizationService::enforceSeparation
 * directly. This file does not duplicate that test because the KYC
 * maker-checker flow cannot reach the branch: a case in state PROPOSED
 * can never carry a non-null decided_by, enforced by the check
 * constraint mc_cases_decided_check.
 */
final class KycTransitionTest extends TestCase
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
        return app(ProposeKycTransition::class)->propose(
            principal: $this->principal($proposer),
            customerId: $customer->id,
            reasonCode: $reason,
            evidenceUri: 's3://evidence/'.Uuid::v7()->toRfc4122(),
            evidenceSha256: $evidence ?? $this->evidenceA,
            reasonText: 'test',
        );
    }

    private function approve(StaffUser $checker, string $caseId): void
    {
        $case = MakerCheckerCase::query()->findOrFail($caseId);

        app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'reviewed',
            expectedVersion: $case->version,
        );
    }

    private function execute(
        StaffUser $checker,
        string $caseId,
        string $key = 'kyc-exec-1',
    ): MakerCheckerExecution {
        return app(ExecuteKycTransition::class)->execute(
            principal: $this->principal($checker),
            caseId: $caseId,
            idempotencyKey: $key,
        );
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
    }

    public function test_happy_path_evidence_accepted_from_evidence_pending(): void
    {
        $this->happyPath(CustomerState::EVIDENCE_PENDING, KycTransitionReasonCode::EVIDENCE_ACCEPTED, CustomerState::VERIFIED);
    }

    public function test_happy_path_evidence_accepted_from_provider_pending(): void
    {
        $this->happyPath(CustomerState::PROVIDER_PENDING, KycTransitionReasonCode::EVIDENCE_ACCEPTED, CustomerState::VERIFIED);
    }

    public function test_happy_path_evidence_accepted_from_review(): void
    {
        $this->happyPath(CustomerState::REVIEW, KycTransitionReasonCode::EVIDENCE_ACCEPTED, CustomerState::VERIFIED);
    }

    public function test_happy_path_evidence_rejected_from_evidence_pending(): void
    {
        $this->happyPath(CustomerState::EVIDENCE_PENDING, KycTransitionReasonCode::EVIDENCE_REJECTED, CustomerState::REJECTED);
    }

    public function test_happy_path_evidence_rejected_from_provider_pending(): void
    {
        $this->happyPath(CustomerState::PROVIDER_PENDING, KycTransitionReasonCode::EVIDENCE_REJECTED, CustomerState::REJECTED);
    }

    public function test_happy_path_evidence_rejected_from_review(): void
    {
        $this->happyPath(CustomerState::REVIEW, KycTransitionReasonCode::EVIDENCE_REJECTED, CustomerState::REJECTED);
    }

    public function test_happy_path_manual_review_required_from_evidence_pending(): void
    {
        $this->happyPath(CustomerState::EVIDENCE_PENDING, KycTransitionReasonCode::MANUAL_REVIEW_REQUIRED, CustomerState::REVIEW);
    }

    public function test_happy_path_manual_review_required_from_provider_pending(): void
    {
        $this->happyPath(CustomerState::PROVIDER_PENDING, KycTransitionReasonCode::MANUAL_REVIEW_REQUIRED, CustomerState::REVIEW);
    }

    public function test_happy_path_sanctions_hit_from_not_started(): void
    {
        $this->happyPath(CustomerState::NOT_STARTED, KycTransitionReasonCode::SANCTIONS_HIT, CustomerState::SUSPENDED);
    }

    public function test_happy_path_sanctions_hit_from_verified(): void
    {
        $this->happyPath(CustomerState::VERIFIED, KycTransitionReasonCode::SANCTIONS_HIT, CustomerState::SUSPENDED);
    }

    public function test_happy_path_customer_withdrawn_from_not_started(): void
    {
        $this->happyPath(CustomerState::NOT_STARTED, KycTransitionReasonCode::CUSTOMER_WITHDRAWN, CustomerState::EXPIRED);
    }

    public function test_happy_path_customer_withdrawn_from_review(): void
    {
        $this->happyPath(CustomerState::REVIEW, KycTransitionReasonCode::CUSTOMER_WITHDRAWN, CustomerState::EXPIRED);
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

    public function test_concurrent_approvals_only_one_wins(): void
    {
        $proposer = $this->proposer();
        $c1 = $this->checker();
        $c2 = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);

        $this->approve($c1, $case->id);

        $this->expectException(CaseStateConflictException::class);

        $this->approve($c2, $case->id);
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

    public function test_kyc_evidence_unchanged_when_prior_transition_committed_same_hash(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED, $this->evidenceA);
        $this->approve($checker, $case->id);

        DB::table('customers')->where('id', $customer->id)->update([
            'kyc_evidence_sha256' => $this->evidenceA,
        ]);

        $execution = $this->execute($checker, $case->id, 'kyc-evidence-same');

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);

        $customer->refresh();
        $this->assertSame(CustomerState::VERIFIED, $customer->state);
        $this->assertSame(1, (int) $customer->kyc_lock_version);
        $this->assertSame($this->evidenceA, $customer->kyc_evidence_sha256);
    }

    public function test_rejected_case_cannot_execute(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);

        app(MakerCheckerService::class)->reject(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'not this one',
            expectedVersion: $case->version,
        );

        $caseRejected = MakerCheckerCase::query()->findOrFail($case->id);
        $this->assertSame(MakerCheckerState::REJECTED, $caseRejected->state);

        $customerRejected = $customer->refresh();
        $this->assertSame(CustomerState::EVIDENCE_PENDING, $customerRejected->state);

        $this->expectException(CaseStateConflictException::class);

        $this->execute($checker, $case->id, 'kyc-rejected');
    }

    public function test_expired_case_cannot_execute(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);

        MakerCheckerCase::query()->whereKey($case->id)->update([
            'expires_at' => now()->subMinute(),
        ]);

        app(MakerCheckerService::class)->expireDueCases();

        $case->refresh();
        $this->assertSame(MakerCheckerState::EXPIRED, $case->state);

        $this->expectException(CaseStateConflictException::class);

        $this->execute($checker, $case->id, 'kyc-expired');
    }

    public function test_cancelled_case_cannot_execute(): void
    {
        $proposer = $this->proposer();
        $checker = $this->checker();
        $customer = $this->makeCustomer(CustomerState::EVIDENCE_PENDING);

        $case = $this->propose($proposer, $customer, KycTransitionReasonCode::EVIDENCE_ACCEPTED);

        app(MakerCheckerService::class)->cancel(
            principal: $this->principal($proposer),
            caseId: $case->id,
            reason: 'changed mind',
            expectedVersion: $case->version,
        );

        $case->refresh();
        $this->assertSame(MakerCheckerState::CANCELLED, $case->state);

        $this->expectException(CaseStateConflictException::class);

        $this->execute($checker, $case->id, 'kyc-cancelled');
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
}
