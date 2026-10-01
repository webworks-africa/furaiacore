<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Database\Seeders\StaffRoleSeeder;
use Domain\Governance\Exceptions\MoneyWritesDisabledException;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffRolePermission;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerExecutor;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ExecutionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    private string $le = '22222222-2222-7000-8000-000000000002';

    private StaffUser $maker;

    private StaffUser $checker;

    private int $effectCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(StaffRoleSeeder::class);
        $this->maker = $this->staff('Maker');
        $this->checker = $this->staff('Checker');
        $this->grant($this->maker, 'FINANCE_CONTROLLER');
        $this->grant($this->maker, 'RECONCILIATION_ANALYST');
        $this->grant($this->checker, 'OPERATIONS_APPROVER');
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
    }

    private function staff(string $name): StaffUser
    {
        return StaffUser::query()->create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => $name,
            'email_ref' => $name.'-'.Uuid::v7().'@example.test',
            'status' => 'ACTIVE',
        ]);
    }

    private function grant(StaffUser $staff, string $role): StaffGrant
    {
        return StaffGrant::query()->create([
            'staff_user_id' => $staff->id,
            'role_code' => $role,
            'tenant_id' => $this->tenant,
            'legal_entity_id' => $this->le,
            'granted_at' => now(),
        ]);
    }

    private function principal(StaffUser $staff): StaffPrincipal
    {
        return new StaffPrincipal($staff->id, 'test-credential');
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

    private function approvedCase(string $kind = 'KYC_TRANSITION', string $resource = 'kyc_transition'): MakerCheckerCase
    {
        $service = app(MakerCheckerService::class);
        // Proposal uses current scoped permissions; approval/execution use runtime.
        $case = $service->propose(
            principal: $this->principal($this->maker),
            kind: $kind,
            resourceKind: $resource,
            resourceId: Uuid::v7()->toRfc4122(),
            tenantId: $this->tenant,
            legalEntityId: $this->le,
            payload: ['test' => true],
            ttlHours: 24,
        );

        return $this->asRuntime(fn (): MakerCheckerCase => $service->approve(
            $this->principal($this->checker), $case->id, 'reviewed', $case->version,
        ));
    }

    /** @return array{execution: MakerCheckerExecution, replayed: bool} */
    private function execute(MakerCheckerCase $case, ?StaffUser $staff = null, string $key = 'execute'): array
    {
        return $this->asRuntime(fn (): array => app(MakerCheckerExecutor::class)->execute(
            principal: $this->principal($staff ?? $this->checker),
            caseId: $case->id,
            idempotencyKey: $key,
            effect: function (array $payload): array {
                $this->effectCalls++;

                return ['committed' => true];
            },
        ));
    }

    private function assertDenied(MakerCheckerCase $case, string $reason, ?StaffUser $staff = null, string $key = 'execute'): void
    {
        $beforeCalls = $this->effectCalls;
        $beforeExecutions = DB::table('maker_checker_executions')->orderBy('id')->get()->toJson();
        $beforeAudit = DB::table('audit_events')->count();
        try {
            $this->execute($case, $staff, $key);
            $this->fail('Execution must be denied.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Authorization denied: '.$reason, $e->getMessage());
        }
        $this->assertSame($beforeCalls, $this->effectCalls);
        $this->assertSame($beforeExecutions, DB::table('maker_checker_executions')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('audit_events', $beforeAudit);
    }

    /** @return array<string, array{string, string}> */
    public static function supportedCases(): array
    {
        return [
            'KYC' => ['KYC_TRANSITION', 'kyc_transition'],
            'PT15' => ['MANUAL_ADJUSTMENT', 'adjustment_template'],
            'generic adjustment' => ['ADJUSTMENT', 'adjustment'],
            'resolution' => ['RECONCILIATION_EXCEPTION_RESOLUTION', 'reconciliation_exception'],
        ];
    }

    #[DataProvider('supportedCases')]
    public function test_checker_can_execute_and_replay_supported_case(string $kind, string $resource): void
    {
        $case = $this->approvedCase($kind, $resource);
        $first = $this->execute($case);
        $second = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first['execution']->state);
        $this->assertSame($this->checker->id, $first['execution']->executed_by);
        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['execution']->id, $second['execution']->id);
        $this->assertSame(1, $this->effectCalls);
    }

    public function test_revoked_grant_denies_execution_and_same_key_can_be_used_after_restoration(): void
    {
        $case = $this->approvedCase();
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update(['revoked_at' => now()]);
        $this->assertDenied($case, 'NO_GRANT_IN_SCOPE');
        $this->assertDatabaseMissing('maker_checker_executions', ['case_id' => $case->id, 'idempotency_key' => 'execute']);
        $this->grant($this->checker, 'OPERATIONS_APPROVER');
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $this->execute($case)['execution']->state);
    }

    public function test_suspended_and_disabled_staff_cannot_execute(): void
    {
        $case = $this->approvedCase();
        foreach (['SUSPENDED', 'DISABLED'] as $status) {
            $this->checker->status = $status;
            $this->checker->save();
            $this->assertDenied($case, 'STAFF_NOT_ACTIVE');
        }
    }

    public function test_missing_staff_cannot_execute(): void
    {
        $case = $this->approvedCase();
        $missing = new StaffUser;
        $missing->id = Uuid::v7()->toRfc4122();
        $this->assertDenied($case, 'STAFF_NOT_FOUND', $missing);
    }

    public function test_changed_tenant_or_legal_entity_grant_cannot_execute(): void
    {
        $case = $this->approvedCase();
        foreach (['tenant_id', 'legal_entity_id'] as $column) {
            StaffGrant::query()->where('staff_user_id', $this->checker->id)->update([$column => Uuid::v7()->toRfc4122()]);
            $this->assertDenied($case, 'NO_GRANT_IN_SCOPE');
            StaffGrant::query()->where('staff_user_id', $this->checker->id)->update([$column => $column === 'tenant_id' ? $this->tenant : $this->le]);
        }
    }

    public function test_read_only_staff_and_admin_have_no_execution_permission(): void
    {
        $case = $this->approvedCase();
        foreach (['AUDITOR', 'ADMIN'] as $role) {
            $staff = $this->staff($role);
            $this->grant($staff, $role);
            $this->assertDenied($case, 'NO_ROLE_PERMISSION', $staff);
        }
    }

    public function test_removed_role_permission_denies_execution(): void
    {
        $case = $this->approvedCase();
        StaffRolePermission::query()->where('role_code', 'OPERATIONS_APPROVER')
            ->where('resource_kind', 'kyc_transition')->where('action', 'APPROVE')->delete();
        $this->assertDenied($case, 'NO_ROLE_PERMISSION');
    }

    public function test_proposer_cannot_execute_even_with_current_permission(): void
    {
        $case = $this->approvedCase();
        $this->assertDenied($case, 'SELF_APPROVAL_FORBIDDEN', $this->maker);
    }

    public function test_resource_bound_grant_must_match_case_resource(): void
    {
        $case = $this->approvedCase();
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update([
            'resource_kind' => 'kyc_transition', 'resource_id' => Uuid::v7()->toRfc4122(),
        ]);
        $this->assertDenied($case, 'NO_ROLE_PERMISSION');
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update(['resource_id' => $case->resource_id]);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $this->execute($case)['execution']->state);
    }

    public function test_resolution_requires_resolve_permission_not_just_approval(): void
    {
        $case = $this->approvedCase('RECONCILIATION_EXCEPTION_RESOLUTION', 'reconciliation_exception');
        StaffRolePermission::query()->where('role_code', 'OPERATIONS_APPROVER')
            ->where('resource_kind', 'reconciliation_exception')->where('action', 'RESOLVE')->delete();
        $this->assertDenied($case, 'NO_ROLE_PERMISSION');
    }

    public function test_unknown_kind_or_mismatched_resource_fails_closed(): void
    {
        $case = $this->approvedCase();
        foreach ([['UNKNOWN', 'kyc_transition'], ['KYC_TRANSITION', 'adjustment_template']] as [$kind, $resource]) {
            $case->kind = $kind;
            $case->resource_kind = $resource;
            $case->save();
            $this->assertDenied($case, 'UNSUPPORTED_EXECUTION_CASE');
        }
    }

    public function test_revocation_denies_terminal_replay_without_mutating_result(): void
    {
        $case = $this->approvedCase();
        $first = $this->execute($case);
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update(['revoked_at' => now()]);
        $this->assertDenied($case, 'NO_GRANT_IN_SCOPE');
        $this->assertSame(1, $this->effectCalls);
        $this->assertDatabaseHas('maker_checker_executions', ['id' => $first['execution']->id, 'state' => 'SUCCEEDED']);
    }

    public function test_blocked_attempt_is_not_retried_by_revoked_staff(): void
    {
        $case = $this->approvedCase();
        $first = $this->asRuntime(fn (): array => app(MakerCheckerExecutor::class)->execute(
            $this->principal($this->checker), $case->id, 'execute',
            static fn (array $payload): array => throw new MoneyWritesDisabledException,
        ));
        $this->assertSame(MakerCheckerExecutionState::BLOCKED, $first['execution']->state);
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update(['revoked_at' => now()]);
        $this->assertDenied($case, 'NO_GRANT_IN_SCOPE');
        $this->grant($this->checker, 'OPERATIONS_APPROVER');
        $retry = $this->execute($case);
        $this->assertSame($first['execution']->id, $retry['execution']->id);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $retry['execution']->state);
    }

    public function test_revocation_denies_failed_terminal_replay(): void
    {
        $case = $this->approvedCase();
        $first = $this->asRuntime(fn (): array => app(MakerCheckerExecutor::class)->execute(
            $this->principal($this->checker), $case->id, 'execute',
            static fn (array $payload): array => throw new \RuntimeException('EFFECT_FAILED'),
        ));
        $this->assertSame(MakerCheckerExecutionState::FAILED, $first['execution']->state);
        StaffGrant::query()->where('staff_user_id', $this->checker->id)->update(['revoked_at' => now()]);
        $this->assertDenied($case, 'NO_GRANT_IN_SCOPE');
    }
}
