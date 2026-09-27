<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Database\Seeders\StaffRoleSeeder;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class StaffAuthorizationTest extends TestCase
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

    public function test_staff_without_grant_is_denied(): void
    {
        $staff = $this->makeStaff('NoGrant');
        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('adjustment', null, $this->tenant, $this->le),
            StaffAction::PROPOSE,
        );

        $this->assertFalse($decision->allowed);
        $this->assertSame('NO_GRANT_IN_SCOPE', $decision->reason);
    }

    public function test_reviewer_can_view_but_not_approve(): void
    {
        $staff = $this->makeStaff('Reviewer');
        $this->grant($staff->id, 'OPERATIONS_REVIEWER');
        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $view = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('reconciliation_exception', null, $this->tenant, $this->le),
            StaffAction::VIEW,
        );
        $approve = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('reconciliation_exception', null, $this->tenant, $this->le),
            StaffAction::RESOLVE,
        );

        $this->assertTrue($view->allowed);
        $this->assertFalse($approve->allowed);
        $this->assertSame('NO_ROLE_PERMISSION', $approve->reason);
    }

    public function test_approver_can_resolve(): void
    {
        $staff = $this->makeStaff('Approver');
        $this->grant($staff->id, 'OPERATIONS_APPROVER');
        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('reconciliation_exception', null, $this->tenant, $this->le),
            StaffAction::RESOLVE,
        );

        $this->assertTrue($decision->allowed);
    }

    public function test_grant_in_other_tenant_does_not_apply(): void
    {
        $staff = $this->makeStaff('OtherTenant');
        $this->grant($staff->id, 'OPERATIONS_APPROVER');
        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('reconciliation_exception', null, '99999999-9999-7000-8000-000000000099', $this->le),
            StaffAction::RESOLVE,
        );

        $this->assertFalse($decision->allowed);
        $this->assertSame('NO_GRANT_IN_SCOPE', $decision->reason);
    }

    public function test_narrow_resource_grant_does_not_apply_to_other_ids(): void
    {
        $staff = $this->makeStaff('Narrow');
        $specificId = (string) Uuid::v7();

        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $staff->id,
            'role_code' => 'OPERATIONS_APPROVER',
            'tenant_id' => $this->tenant,
            'legal_entity_id' => $this->le,
            'resource_kind' => 'reconciliation_exception',
            'resource_id' => $specificId,
            'granted_at' => now(),
        ]);

        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $allowed = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('reconciliation_exception', $specificId, $this->tenant, $this->le),
            StaffAction::RESOLVE,
        );
        $denied = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('reconciliation_exception', (string) Uuid::v7(), $this->tenant, $this->le),
            StaffAction::RESOLVE,
        );

        $this->assertTrue($allowed->allowed);
        $this->assertFalse($denied->allowed);
    }
}
