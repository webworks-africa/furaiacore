<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Database\Seeders\StaffRoleSeeder;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Enums\MakerCheckerState;
use Domain\Staff\Exceptions\CaseStateConflictException;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerExecutor;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class MakerCheckerTest extends TestCase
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

    public function test_propose_then_approve_by_distinct_checker(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000, 'currency' => 'KES', 'reason' => 'test'],
            ttlHours: 24,
        );

        $this->assertSame(MakerCheckerState::PROPOSED, $case->state);

        $approved = $service->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'checked',
            expectedVersion: $case->version,
        );

        $this->assertSame(MakerCheckerState::APPROVED, $approved->state);
        $this->assertSame($checker->id, $approved->decided_by);
        $this->assertSame('checked', $approved->decision_reason);
    }

    public function test_proposer_cannot_approve_their_own_case(): void
    {
        $staff = $this->makeStaff('Solo');
        $this->grant($staff->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);

        $case = $service->propose(
            principal: $this->principal($staff),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 24,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorization denied: SELF_APPROVAL_FORBIDDEN');

        $service->approve(
            principal: $this->principal($staff),
            caseId: $case->id,
            reason: 'self',
            expectedVersion: $case->version,
        );
    }

    public function test_two_checkers_racing_only_one_succeeds(): void
    {
        $maker = $this->makeStaff('Maker');
        $c1 = $this->makeStaff('C1');
        $c2 = $this->makeStaff('C2');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($c1->id, 'FINANCE_CONTROLLER');
        $this->grant($c2->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 24,
        );

        // Both attempt with the same expected version; only one can affect a row.
        $service->approve($this->principal($c1), $case->id, 'first', $case->version);

        $this->expectException(CaseStateConflictException::class);

        $service->approve($this->principal($c2), $case->id, 'second', $case->version);
    }

    public function test_cancel_only_by_proposer(): void
    {
        $maker = $this->makeStaff('Maker');
        $other = $this->makeStaff('Other');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($other->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 24,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Only the proposer may cancel this case.');

        $service->cancel($this->principal($other), $case->id, 'not mine', $case->version);
    }

    public function test_expired_case_cannot_be_approved(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 1,
        );

        MakerCheckerCase::query()->update(['expires_at' => now()->subMinute()]);

        $expired = $service->expireDueCases();
        $this->assertSame(1, $expired);

        $case->refresh();
        $this->assertSame(MakerCheckerState::EXPIRED, $case->state);

        $this->expectException(CaseStateConflictException::class);
        $this->expectExceptionMessageMatches('/not in PROPOSED state/');

        $service->approve($this->principal($checker), $case->id, 'late', $case->version);
    }

    public function test_cancelled_case_cannot_be_executed(): void
    {
        $maker = $this->makeStaff('Maker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);
        $executor = app(MakerCheckerExecutor::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 24,
        );

        $cancelled = $service->cancel(
            principal: $this->principal($maker),
            caseId: $case->id,
            reason: 'changed my mind',
            expectedVersion: $case->version,
        );

        $this->assertSame(MakerCheckerState::CANCELLED, $cancelled->state);

        $this->expectException(CaseStateConflictException::class);

        $executor->execute(
            principal: $this->principal($maker),
            caseId: $case->id,
            idempotencyKey: 'exec-1',
            effect: fn (array $payload): array => ['posted' => true],
        );
    }

    public function test_repeated_execution_does_not_post_twice(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);
        $executor = app(MakerCheckerExecutor::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 24,
        );

        $service->approve($this->principal($checker), $case->id, 'ok', $case->version);

        $calls = 0;
        $effect = function (array $payload) use (&$calls): array {
            $calls++;

            return ['posted' => true];
        };

        $first = $executor->execute($this->principal($checker), $case->id, 'exec-key-1', $effect);
        $second = $executor->execute($this->principal($checker), $case->id, 'exec-key-1', $effect);

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame(1, $calls);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first['execution']->state);
        $this->assertSame($first['execution']->id, $second['execution']->id);
    }

    public function test_modified_payload_is_rejected_at_execution(): void
    {
        $maker = $this->makeStaff('Maker');
        $checker = $this->makeStaff('Checker');
        $this->grant($maker->id, 'FINANCE_CONTROLLER');
        $this->grant($checker->id, 'FINANCE_CONTROLLER');

        $service = app(MakerCheckerService::class);
        $executor = app(MakerCheckerExecutor::class);

        $case = $service->propose(
            principal: $this->principal($maker),
            kind: 'ADJUSTMENT',
            resourceKind: 'adjustment',
            resourceId: null,
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['amount_minor' => 10_000],
            ttlHours: 24,
        );

        $service->approve($this->principal($checker), $case->id, 'ok', $case->version);

        // Tamper with the payload directly, simulating a corrupted or
        // manipulated row after approval.
        MakerCheckerCase::query()->whereKey($case->id)->update(['payload' => json_encode(['amount_minor' => 20_000])]);

        $this->expectException(CaseStateConflictException::class);
        $this->expectExceptionMessage('Case payload has changed since approval.');

        $executor->execute(
            principal: $this->principal($checker),
            caseId: $case->id,
            idempotencyKey: 'exec-tampered',
            effect: fn (array $payload): array => ['posted' => true],
        );
    }
}
