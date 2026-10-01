<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Database\Seeders\AdjustmentTemplateSeeder;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Database\Seeders\StaffRoleSeeder;
use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Adjustments\Services\ProposeAdjustment;
use Domain\Identity\Models\LegalEntity;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffRolePermission;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class ProposalAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private string $tenant = '11111111-1111-7000-8000-000000000001';

    private LegalEntity $le;

    private StaffUser $maker;

    private AdjustmentTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->seed(StaffRoleSeeder::class);
        $this->seed(AdjustmentTemplateSeeder::class);
        $this->le = LegalEntity::query()->firstOrFail();
        $this->template = AdjustmentTemplate::query()->where('code', 'OP_CORR_CASH_TO_SUSPENSE')->firstOrFail();
        $this->maker = $this->staff('Maker', 'FINANCE_CONTROLLER');
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
    }

    private function staff(string $name, string $role): StaffUser
    {
        $staff = StaffUser::query()->create([
            'display_name' => $name, 'email_ref' => $name.'@example.test', 'status' => 'ACTIVE',
        ]);
        StaffGrant::query()->create([
            'staff_user_id' => $staff->id, 'role_code' => $role,
            'tenant_id' => $this->tenant, 'legal_entity_id' => $this->le->id,
            'granted_at' => now(),
        ]);

        return $staff;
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

    private function proposeAdjustment(?StaffUser $staff = null): MakerCheckerCase
    {
        return $this->asRuntime(fn (): MakerCheckerCase => app(ProposeAdjustment::class)->propose(
            principal: $this->principal($staff ?? $this->maker), tenantId: $this->tenant,
            templateId: $this->template->id, legalEntityId: $this->le->id,
            currency: 'KES', amountMinor: 5_000, reasonCode: 'OPERATOR_CORRECTION',
            reasonText: 'Test correction', evidenceUri: 's3://test-evidence/correction',
            caseReference: 'TEST-PROPOSAL',
        ));
    }

    private function proposeGeneric(string $kind = 'MANUAL_ADJUSTMENT', string $resource = 'adjustment_template', ?string $tenant = null, ?string $le = null): MakerCheckerCase
    {
        return $this->asRuntime(fn (): MakerCheckerCase => app(MakerCheckerService::class)->propose(
            principal: $this->principal($this->maker), kind: $kind,
            resourceKind: $resource, resourceId: $this->template->id,
            tenantId: $tenant ?? $this->tenant, legalEntityId: $le ?? $this->le->id,
            payload: ['test' => true], ttlHours: 24,
        ));
    }

    /** @param callable(): MakerCheckerCase $callback */
    private function assertDenied(callable $callback, string $reason): void
    {
        $auditCount = DB::table('audit_events')->count();
        try {
            $callback();
            $this->fail('Proposal must be denied.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Authorization denied: '.$reason, $e->getMessage());
        }
        $this->assertDatabaseCount('maker_checker_cases', 0);
        $this->assertDatabaseCount('maker_checker_executions', 0);
        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('audit_events', $auditCount);
    }

    /** @return array<string, array{string, string}> */
    public static function proposalKinds(): array
    {
        return [
            'KYC' => ['KYC_TRANSITION', 'kyc_transition'],
            'PT15' => ['MANUAL_ADJUSTMENT', 'adjustment_template'],
            'generic adjustment' => ['ADJUSTMENT', 'adjustment'],
            'resolution' => ['RECONCILIATION_EXCEPTION_RESOLUTION', 'reconciliation_exception'],
        ];
    }

    #[DataProvider('proposalKinds')]
    public function test_generic_service_requires_and_accepts_current_propose_permission(string $kind, string $resource): void
    {
        StaffGrant::query()->create([
            'staff_user_id' => $this->maker->id, 'role_code' => 'RECONCILIATION_ANALYST',
            'tenant_id' => $this->tenant, 'legal_entity_id' => $this->le->id, 'granted_at' => now(),
        ]);
        $case = $this->proposeGeneric($kind, $resource);
        $this->assertSame($this->maker->id, $case->proposed_by);
        $this->assertSame('PROPOSED', $case->state->value);
        $this->assertSame($resource, $case->resource_kind);
        $this->assertDatabaseCount('maker_checker_cases', 1);
    }

    public function test_actual_adjustment_wrapper_creates_authorized_frozen_case(): void
    {
        $case = $this->proposeAdjustment();
        $this->assertSame('MANUAL_ADJUSTMENT', $case->kind);
        $this->assertSame($this->template->id, $case->resource_id);
        $this->assertSame(5_000, $case->payload['amount_minor']);
        $this->assertSame($this->maker->id, $case->proposed_by);
    }

    public function test_actual_adjustment_wrapper_denies_revoked_grant_and_can_retry(): void
    {
        StaffGrant::query()->where('staff_user_id', $this->maker->id)->update(['revoked_at' => now()]);
        $this->assertDenied(fn () => $this->proposeAdjustment(), 'NO_GRANT_IN_SCOPE');
        StaffGrant::query()->where('staff_user_id', $this->maker->id)->update(['revoked_at' => null]);
        $this->assertSame('PROPOSED', $this->proposeAdjustment()->state->value);
    }

    public function test_suspended_and_disabled_proposer_are_denied(): void
    {
        foreach (['SUSPENDED', 'DISABLED'] as $status) {
            $this->maker->status = $status;
            $this->maker->save();
            $this->assertDenied(fn () => $this->proposeAdjustment(), 'STAFF_NOT_ACTIVE');
        }
    }

    public function test_missing_proposer_is_denied(): void
    {
        $staff = new StaffUser;
        $staff->id = Uuid::v7()->toRfc4122();
        $this->assertDenied(fn () => $this->proposeAdjustment($staff), 'STAFF_NOT_FOUND');
    }

    public function test_scope_changes_are_denied_before_generic_case_creation(): void
    {
        $this->assertDenied(fn () => $this->proposeGeneric(tenant: Uuid::v7()->toRfc4122()), 'NO_GRANT_IN_SCOPE');
        $this->assertDenied(fn () => $this->proposeGeneric(le: Uuid::v7()->toRfc4122()), 'NO_GRANT_IN_SCOPE');
    }

    public function test_auditor_and_admin_cannot_propose_adjustment(): void
    {
        foreach (['AUDITOR', 'ADMIN'] as $role) {
            $staff = $this->staff($role, $role);
            $this->assertDenied(fn () => $this->proposeAdjustment($staff), 'NO_ROLE_PERMISSION');
        }
    }

    public function test_removed_propose_permission_is_denied(): void
    {
        StaffRolePermission::query()->where('role_code', 'FINANCE_CONTROLLER')
            ->where('resource_kind', 'adjustment_template')->where('action', 'PROPOSE')->delete();
        $this->assertDenied(fn () => $this->proposeAdjustment(), 'NO_ROLE_PERMISSION');
    }

    public function test_resource_grant_must_match_kind_and_id(): void
    {
        StaffGrant::query()->where('staff_user_id', $this->maker->id)->update([
            'resource_kind' => 'adjustment_template', 'resource_id' => Uuid::v7()->toRfc4122(),
        ]);
        $this->assertDenied(fn () => $this->proposeAdjustment(), 'NO_ROLE_PERMISSION');
        StaffGrant::query()->where('staff_user_id', $this->maker->id)->update([
            'resource_kind' => 'kyc_transition', 'resource_id' => $this->template->id,
        ]);
        $this->assertDenied(fn () => $this->proposeAdjustment(), 'NO_ROLE_PERMISSION');
        StaffGrant::query()->where('staff_user_id', $this->maker->id)->update(['resource_kind' => 'adjustment_template']);
        $this->assertSame('PROPOSED', $this->proposeAdjustment()->state->value);
    }
}
