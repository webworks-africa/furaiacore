<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffRole;
use Illuminate\Console\Command;
use Symfony\Component\Uid\Uuid;

final class StaffGrantRoleCommand extends Command
{
    protected $signature = 'furaia:staff-grant-role
        {--staff= : Staff user UUID}
        {--role= : Role code}
        {--tenant= : Tenant UUID}
        {--legal-entity= : Legal entity UUID}
        {--resource-kind= : Optional resource kind for a narrow grant}
        {--resource-id= : Optional resource id for a narrow grant}';

    protected $description = 'Grant a role to a staff user within a tenant and legal entity scope.';

    public function handle(): int
    {
        $staffId = (string) $this->option('staff');
        $roleCode = (string) $this->option('role');
        $tenantId = (string) $this->option('tenant');
        $legalEntityId = (string) $this->option('legal-entity');
        $resourceKind = $this->option('resource-kind');
        $resourceId = $this->option('resource-id');

        if ($staffId === '' || $roleCode === '' || $tenantId === '' || $legalEntityId === '') {
            $this->error('--staff, --role, --tenant and --legal-entity are required.');

            return self::FAILURE;
        }

        if (! StaffRole::query()->whereKey($roleCode)->exists()) {
            $this->error("Role not found: {$roleCode}");

            return self::FAILURE;
        }

        if (($resourceKind === null) !== ($resourceId === null)) {
            $this->error('--resource-kind and --resource-id must be provided together.');

            return self::FAILURE;
        }

        StaffGrant::create([
            'id' => Uuid::v7()->toRfc4122(),
            'staff_user_id' => $staffId,
            'role_code' => $roleCode,
            'tenant_id' => $tenantId,
            'legal_entity_id' => $legalEntityId,
            'resource_kind' => $resourceKind,
            'resource_id' => $resourceId,
            'granted_at' => now(),
        ]);

        $this->info("Granted {$roleCode} to {$staffId}.");

        return self::SUCCESS;
    }
}
