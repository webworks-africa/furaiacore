<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Database\Seeders\StaffRoleSeeder;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\DTO\SeparationContext;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class SeparationOfDutiesTest extends TestCase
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

    public function test_proposer_cannot_approve_their_own_proposal(): void
    {
        $staff = $this->makeStaff('Proposer');
        $this->grant($staff->id, 'FINANCE_CONTROLLER');
        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('adjustment', null, $this->tenant, $this->le),
            StaffAction::APPROVE,
            new SeparationContext(proposerId: $staff->id),
        );

        $this->assertFalse($decision->allowed);
        $this->assertSame('SELF_APPROVAL_FORBIDDEN', $decision->reason);
    }

    public function test_different_staff_can_approve(): void
    {
        $proposer = $this->makeStaff('Proposer');
        $approver = $this->makeStaff('Approver');
        $this->grant($approver->id, 'FINANCE_CONTROLLER');
        $principal = new StaffPrincipal($approver->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('adjustment', null, $this->tenant, $this->le),
            StaffAction::APPROVE,
            new SeparationContext(proposerId: $proposer->id),
        );

        $this->assertTrue($decision->allowed);
    }

    public function test_prior_actor_cannot_approve(): void
    {
        $prior = $this->makeStaff('Prior');
        $approver = $this->makeStaff('Approver');
        $this->grant($approver->id, 'FINANCE_CONTROLLER');
        $principal = new StaffPrincipal($approver->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('adjustment', null, $this->tenant, $this->le),
            StaffAction::APPROVE,
            new SeparationContext(priorActorIds: [$approver->id]),
        );

        $this->assertFalse($decision->allowed);
        $this->assertSame('PRIOR_ACTOR_CANNOT_APPROVE', $decision->reason);
    }

    public function test_view_action_ignores_separation(): void
    {
        $staff = $this->makeStaff('Viewer');
        $this->grant($staff->id, 'FINANCE_CONTROLLER');
        $principal = new StaffPrincipal($staff->id, 'cred-'.Uuid::v7());

        $decision = app(StaffAuthorizationService::class)->authorize(
            $principal,
            new ResourceRef('adjustment', null, $this->tenant, $this->le),
            StaffAction::VIEW,
            new SeparationContext(proposerId: $staff->id),
        );

        $this->assertTrue($decision->allowed);
    }
}
