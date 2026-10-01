<?php

declare(strict_types=1);

namespace Tests\Feature\Reconciliation;

use Database\Seeders\StaffRoleSeeder;
use Domain\Rail\Models\RailInstruction;
use Domain\Reconciliation\Models\ExternalObservation;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Reconciliation\Services\ExecuteExceptionResolution;
use Domain\Reconciliation\Services\ProposeExceptionResolution;
use Domain\Staff\Enums\MakerCheckerExecutionState;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\MakerCheckerExecution;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Domain\Transactions\Models\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ExceptionScopeTest extends TestCase
{
    use RefreshDatabase;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    private string $le = '22222222-2222-7000-8000-000000000002';

    private StaffUser $maker;

    private StaffUser $checker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(StaffRoleSeeder::class);
        $this->maker = $this->makeStaff('Maker');
        $this->checker = $this->makeStaff('Checker');
        $this->grant($this->maker->id, 'RECONCILIATION_ANALYST');
        $this->grant($this->checker->id, 'OPERATIONS_APPROVER');
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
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

        $this->asRuntime(fn () => app(MakerCheckerService::class)->approve(
            principal: $this->principal($checker),
            caseId: $case->id,
            reason: 'reviewed',
            expectedVersion: $case->version,
        ));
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

    private function propose(ReconciliationException $exception, ?string $tenant = null, ?string $le = null): MakerCheckerCase
    {
        return $this->asRuntime(fn (): MakerCheckerCase => app(ProposeExceptionResolution::class)->propose(
            $this->principal($this->maker), $exception->id, 'ACCEPT_AS_VALID', 'Verified',
            $tenant ?? $this->tenant, $le ?? $this->le,
        ));
    }

    private function execute(MakerCheckerCase $case): MakerCheckerExecution
    {
        return $this->asRuntime(fn () => app(ExecuteExceptionResolution::class)->execute(
            $this->principal($this->checker), $case->id, 'resolution',
        ));
    }

    /** @param callable(): mixed $callback */
    private function deny(callable $callback, string $reason): void
    {
        $before = DB::table('maker_checker_executions')->orderBy('id')->get()->toJson();
        $audits = DB::table('audit_events')->count();
        try {
            $callback();
            $this->fail('Scope guard must reject.');
        } catch (\RuntimeException $e) {
            $this->assertSame($reason, $e->getMessage());
        }
        $this->assertSame($before, DB::table('maker_checker_executions')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('audit_events', $audits);
    }

    public function test_operation_scope_is_frozen_and_runtime_resolution_replays_once(): void
    {
        $exception = $this->makeException();
        $case = $this->propose($exception);
        $this->assertSame($exception->operation_id, $case->payload['expected_operation_id']);
        $this->assertSame($this->tenant, $case->payload['expected_tenant_id']);
        $this->assertSame($this->le, $case->payload['expected_legal_entity_id']);
        $this->approveCase($this->checker, $case->id);
        $first = $this->execute($case);
        $second = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first->state);
        $this->assertSame($first->id, $second->id);
        $exception->refresh();
        $this->assertSame('RESOLVED', $exception->state);
        $this->assertSame(1, $exception->version);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'reconciliation_exception.resolved')->count());
    }

    public function test_caller_cannot_choose_foreign_tenant_or_legal_entity(): void
    {
        $exception = $this->makeException();
        $this->deny(fn () => $this->propose($exception, tenant: Uuid::v7()->toRfc4122()), 'EXCEPTION_SCOPE_MISMATCH');
        $this->deny(fn () => $this->propose($exception, le: Uuid::v7()->toRfc4122()), 'EXCEPTION_SCOPE_MISMATCH');
        $this->assertDatabaseCount('maker_checker_cases', 0);
    }

    public function test_orphan_and_amended_exceptions_fail_closed(): void
    {
        $exception = $this->makeException();
        $exception->operation_id = null;
        foreach (['UNMATCHED_OBSERVATION', 'AMENDED_FILE'] as $category) {
            $exception->category = $category;
            $exception->save();
            $this->deny(fn () => $this->propose($exception), 'EXCEPTION_SCOPE_UNAVAILABLE');
        }
        $this->assertDatabaseCount('maker_checker_cases', 0);
        $this->assertSame('OPEN', $exception->refresh()->state);
    }

    public function test_missing_operation_fails_closed(): void
    {
        $exception = $this->makeException();
        $exception->operation_id = Uuid::v7()->toRfc4122();
        $exception->save();
        $this->deny(fn () => $this->propose($exception), 'EXCEPTION_SCOPE_UNAVAILABLE');
    }

    public function test_scope_drift_denies_new_execution_and_terminal_replay(): void
    {
        $exception = $this->makeException();
        $case = $this->propose($exception);
        $this->approveCase($this->checker, $case->id);
        foreach (['tenant_id', 'legal_entity_id'] as $column) {
            Operation::query()->where('id', $exception->operation_id)->update([$column => Uuid::v7()->toRfc4122()]);
            $this->deny(fn () => $this->execute($case), 'EXCEPTION_SCOPE_CHANGED');
            Operation::query()->where('id', $exception->operation_id)->update([$column => $column === 'tenant_id' ? $this->tenant : $this->le]);
        }
        $first = $this->execute($case);
        $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $first->state);
        Operation::query()->where('id', $exception->operation_id)->update(['tenant_id' => Uuid::v7()->toRfc4122()]);
        $this->deny(fn () => $this->execute($case), 'EXCEPTION_SCOPE_CHANGED');
    }

    public function test_exception_relink_after_approval_is_rejected(): void
    {
        $exception = $this->makeException();
        $other = $this->makeException();
        $case = $this->propose($exception);
        $this->approveCase($this->checker, $case->id);
        $exception->operation_id = $other->operation_id;
        $exception->save();
        $this->deny(fn () => $this->execute($case), 'EXCEPTION_SCOPE_CHANGED');
        $this->assertSame('OPEN', $exception->refresh()->state);
    }

    public function test_case_resource_and_payload_must_identify_same_exception(): void
    {
        $exception = $this->makeException();
        $case = $this->propose($exception);
        $this->approveCase($this->checker, $case->id);
        $case->resource_id = Uuid::v7()->toRfc4122();
        $case->save();
        $this->deny(fn () => $this->execute($case), 'EXCEPTION_CASE_RESOURCE_MISMATCH');
    }

    public function test_old_unbound_approved_payload_is_rejected_without_rewriting_it(): void
    {
        $exception = $this->makeException();
        $case = $this->propose($exception);
        $payload = $case->payload;
        unset($payload['expected_operation_id'], $payload['expected_tenant_id'], $payload['expected_legal_entity_id']);
        ksort($payload);
        $case->payload = $payload;
        $case->payload_sha256 = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $case->save();
        $this->approveCase($this->checker, $case->id);
        $this->deny(fn () => $this->execute($case), 'EXCEPTION_SCOPE_CHANGED');
        $persisted = $case->refresh()->payload;
        ksort($persisted);
        $this->assertSame($payload, $persisted);
    }

    public function test_outer_rollback_restores_exception_execution_and_audit(): void
    {
        $exception = $this->makeException();
        $case = $this->propose($exception);
        $this->approveCase($this->checker, $case->id);
        $audits = DB::table('audit_events')->count();
        try {
            $this->asRuntime(function () use ($case): void {
                $execution = $this->execute($case);
                $this->assertSame(MakerCheckerExecutionState::SUCCEEDED, $execution->state);
                throw new \RuntimeException('ROLLBACK_TEST');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('ROLLBACK_TEST', $e->getMessage());
        }
        $this->assertSame('OPEN', $exception->refresh()->state);
        $this->assertSame(0, $exception->version);
        $this->assertDatabaseCount('maker_checker_executions', 0);
        $this->assertDatabaseCount('audit_events', $audits);
    }

    private function instruction(string $operationId, string $reference): RailInstruction
    {
        return RailInstruction::query()->create([
            'operation_id' => $operationId, 'provider' => 'fake', 'provider_reference' => $reference,
            'currency' => 'KES', 'amount_minor' => 5_000, 'fee_minor' => 0,
            'direction' => 'OUT', 'state' => 'SUBMITTED', 'destination_payload' => [],
        ]);
    }

    public function test_instruction_link_must_agree_with_operation(): void
    {
        $exception = $this->makeException();
        $other = $this->makeException();
        $instruction = $this->instruction((string) $other->operation_id, 'mismatched-link');
        $exception->instruction_id = $instruction->id;
        $exception->save();
        $this->deny(fn () => $this->propose($exception), 'EXCEPTION_SCOPE_LINK_MISMATCH');
    }

    public function test_duplicate_observation_conflicting_operation_is_rejected(): void
    {
        $exception = $this->makeException();
        $other = $this->makeException();
        $instruction = $this->instruction((string) $exception->operation_id, 'chosen-instruction');
        $this->instruction((string) $other->operation_id, 'ambiguous');
        $observation = ExternalObservation::query()->create([
            'provider' => 'fake', 'source_sha256' => str_repeat('c', 64), 'row_number' => 1,
            'provider_reference' => 'ambiguous', 'currency' => 'KES', 'amount_minor' => 5_000,
            'direction' => 'OUT', 'occurred_at' => now(), 'settlement_date' => now()->toDateString(),
            'raw_evidence_uri' => 's3://test-evidence/ambiguous', 'match_state' => 'EXCEPTION',
        ]);
        $exception->category = 'DUPLICATE_OBSERVATION';
        $exception->observation_id = $observation->id;
        $exception->instruction_id = $instruction->id;
        $exception->save();
        $this->deny(fn () => $this->propose($exception), 'EXCEPTION_SCOPE_AMBIGUOUS');
    }

    public function test_generic_case_in_staff_scope_cannot_resolve_foreign_exception(): void
    {
        $exception = $this->makeException();
        $original = $this->propose($exception);
        $foreignTenant = Uuid::v7()->toRfc4122();
        Operation::query()->where('id', $exception->operation_id)->update(['tenant_id' => $foreignTenant]);
        $payload = $original->payload;
        $payload['expected_tenant_id'] = $foreignTenant;
        $case = $this->asRuntime(fn (): MakerCheckerCase => app(MakerCheckerService::class)->propose(
            principal: $this->principal($this->maker),
            kind: 'RECONCILIATION_EXCEPTION_RESOLUTION', resourceKind: 'reconciliation_exception',
            resourceId: $exception->id, tenantId: $this->tenant, legalEntityId: $this->le,
            payload: $payload, ttlHours: 24,
        ));
        $this->approveCase($this->checker, $case->id);
        $this->deny(fn () => $this->execute($case), 'EXCEPTION_SCOPE_CHANGED');
        $this->assertSame('OPEN', $exception->refresh()->state);
    }
}
