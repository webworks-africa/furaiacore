<?php

declare(strict_types=1);

namespace Tests\Feature\Reconciliation;

use Database\Seeders\StaffRoleSeeder;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Reconciliation\Services\ExecuteExceptionResolution;
use Domain\Reconciliation\Services\ProposeExceptionResolution;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Domain\Transactions\Models\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ExceptionResolutionTest extends TestCase
{
    use RefreshDatabase;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    private string $le = '22222222-2222-7000-8000-000000000002';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(StaffRoleSeeder::class);
    }

    private function makeStaff(string $name): StaffUser
    {
        return StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => $name,
            'email_ref' => strtolower($name).'@example.test',
            'status' => 'ACTIVE',
        ]);
    }

    private function grant(string $staffId, string $role): void
    {
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $staffId,
            'role_code' => $role,
            'tenant_id' => $this->tenant,
            'legal_entity_id' => $this->le,
            'granted_at' => now(),
        ]);
    }

    private function principal(StaffUser $staff): StaffPrincipal
    {
        return new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());
    }

    private function makeException(): ReconciliationException
    {
        $operation = Operation::query()->create([
            'kind' => 'PAYOUT', 'principal_id' => Uuid::v7()->toRfc4122(),
            'tenant_id' => $this->tenant, 'legal_entity_id' => $this->le,
            'currency' => 'KES', 'amount_minor' => 5_000, 'state' => 'EXCEPTION',
            'business_reference' => Uuid::v7()->toRfc4122(),
        ]);

        return ReconciliationException::create([
            'id' => Uuid::v7()->toRfc4122(),
            'category' => 'MISSING_OBSERVATION',
            'severity' => 'HIGH',
            'operation_id' => $operation->id,
            'observation_id' => null,
            'instruction_id' => null,
            'state' => 'OPEN',
            'reason' => 'No rail instruction matches this observation exactly.',
            'evidence' => [
                'provider' => 'fake',
                'provider_reference' => 'orphan-1',
                'amount_minor' => 5_000,
                'currency' => 'KES',
                'direction' => 'OUT',
                'settlement_date' => '2026-09-26',
                'source_sha256' => str_repeat('a', 64),
                'row_number' => 1,
            ],
            'version' => 0,
            'opened_at' => now(),
        ]);
    }

    private function approveCase(StaffUser $checker, string $caseId): void
    {
        $case = MakerCheckerCase::query()->findOrFail($caseId);

        app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'reviewed',
            expectedVersion: $case->version,
        );
    }

    public function test_happy_path_resolves_exception(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'RECONCILIATION_ANALYST');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $exception = $this->makeException();

        $case = app(ProposeExceptionResolution::class)->propose(
            principal: $this->principal($maker),
            exceptionId: $exception->id,
            resolutionAction: 'ACCEPT_AS_VALID',
            resolutionNote: 'Verified against provider statement.',
            tenantId: $this->tenant,
            legalEntityId: $this->le,
        );

        $this->assertSame(MakerCheckerState::PROPOSED, $case->state);

        $this->approveCase($checker, $case->id);

        $execution = app(ExecuteExceptionResolution::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'resolve-'.$exception->id,
        );

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);

        $exception->refresh();
        $this->assertSame('RESOLVED', $exception->state);
        $this->assertSame(1, $exception->version);
        $this->assertSame($checker->id, $exception->resolved_by);
        $this->assertSame('Verified against provider statement.', $exception->resolution_note);
        $this->assertNotNull($exception->closed_at);

        $resolutions = $exception->evidence['resolutions'] ?? [];
        $this->assertCount(1, $resolutions);
        $this->assertSame('ACCEPT_AS_VALID', $resolutions[0]['action']);
    }

    public function test_cross_tenant_denial(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'RECONCILIATION_ANALYST');
        // Grant the checker in a different tenant only.
        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $checker->id,
            'role_code' => 'OPERATIONS_APPROVER',
            'tenant_id' => '99999999-9999-7000-8000-000000000099',
            'legal_entity_id' => $this->le,
            'granted_at' => now(),
        ]);

        $exception = $this->makeException();

        $case = app(ProposeExceptionResolution::class)->propose(
            principal: $this->principal($maker),
            exceptionId: $exception->id,
            resolutionAction: 'ACCEPT_AS_VALID',
            resolutionNote: 'ok',
            tenantId: $this->tenant,
            legalEntityId: $this->le,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorization denied: NO_GRANT_IN_SCOPE');

        $this->approveCase($checker, $case->id);
    }

    public function test_changed_evidence_fails_execution(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'RECONCILIATION_ANALYST');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $exception = $this->makeException();

        $case = app(ProposeExceptionResolution::class)->propose(
            principal: $this->principal($maker),
            exceptionId: $exception->id,
            resolutionAction: 'ACCEPT_AS_VALID',
            resolutionNote: 'ok',
            tenantId: $this->tenant,
            legalEntityId: $this->le,
        );

        $this->approveCase($checker, $case->id);

        // Change evidence after approval.
        $evidence = $exception->evidence;
        $evidence['amount_minor'] = 99_999;
        ReconciliationException::query()->whereKey($exception->id)->update([
            'evidence' => json_encode($evidence),
        ]);

        $execution = app(ExecuteExceptionResolution::class)->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'resolve-changed-'.$exception->id,
        );

        $this->assertSame(MakerCheckerExecutionState::FAILED, $execution->state);
        $this->assertSame('EXCEPTION_EVIDENCE_CHANGED', $execution->failure_reason);

        $exception->refresh();
        $this->assertSame('OPEN', $exception->state);
    }

    public function test_repeated_execution_does_not_resolve_twice(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'RECONCILIATION_ANALYST');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $exception = $this->makeException();

        $case = app(ProposeExceptionResolution::class)->propose(
            principal: $this->principal($maker),
            exceptionId: $exception->id,
            resolutionAction: 'ACCEPT_AS_VALID',
            resolutionNote: 'ok',
            tenantId: $this->tenant,
            legalEntityId: $this->le,
        );

        $this->approveCase($checker, $case->id);

        $executor = app(ExecuteExceptionResolution::class);

        $first = $executor->execute($this->principal($checker), $case->id, 'resolve-key-1');
        $second = $executor->execute($this->principal($checker), $case->id, 'resolve-key-1');

        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first->state);
        $this->assertSame($first->id, $second->id);

        $exception->refresh();
        $this->assertSame(1, $exception->version);
    }

    public function test_second_execution_with_new_key_fails_when_already_resolved(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'RECONCILIATION_ANALYST');
        $this->grant($checker->id, 'OPERATIONS_APPROVER');

        $exception = $this->makeException();

        $case = app(ProposeExceptionResolution::class)->propose(
            principal: $this->principal($maker),
            exceptionId: $exception->id,
            resolutionAction: 'ACCEPT_AS_VALID',
            resolutionNote: 'ok',
            tenantId: $this->tenant,
            legalEntityId: $this->le,
        );

        $this->approveCase($checker, $case->id);

        $executor = app(ExecuteExceptionResolution::class);
        $executor->execute($this->principal($checker), $case->id, 'resolve-key-1');

        $second = $executor->execute($this->principal($checker), $case->id, 'resolve-key-2');

        $this->assertSame(MakerCheckerExecutionState::FAILED, $second->state);
        $this->assertStringContainsString('EXCEPTION_STATE_CHANGED', (string) $second->failure_reason);
    }

    public function test_concurrent_approvals_only_one_wins(): void
    {
        $maker = $this->makeStaff('Maker');
        $c1 = $this->makeStaff('C1');
        $c2 = $this->makeStaff('C2');
        $this->grant($maker->id, 'RECONCILIATION_ANALYST');
        $this->grant($c1->id, 'OPERATIONS_APPROVER');
        $this->grant($c2->id, 'OPERATIONS_APPROVER');

        $exception = $this->makeException();

        $case = app(ProposeExceptionResolution::class)->propose(
            principal: $this->principal($maker),
            exceptionId: $exception->id,
            resolutionAction: 'ACCEPT_AS_VALID',
            resolutionNote: 'ok',
            tenantId: $this->tenant,
            legalEntityId: $this->le,
        );

        $this->approveCase($c1, $case->id);

        $this->expectException(CaseStateConflictException::class);

        $this->approveCase($c2, $case->id);
    }
}
