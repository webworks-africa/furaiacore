<?php

declare(strict_types=1);

namespace Domain\Staff\Services;

use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\AuthorizationDecision;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\DTO\SeparationContext;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffRolePermission;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\ValueObjects\StaffPrincipal;

final class PostgresStaffAuthorizationService implements StaffAuthorizationService
{
    public function authorize(
        StaffPrincipal $principal,
        ResourceRef $resource,
        StaffAction $action,
        ?SeparationContext $separation = null,
    ): AuthorizationDecision {
        $user = StaffUser::query()->find($principal->staffUserId);

        if ($user === null) {
            return AuthorizationDecision::deny('STAFF_NOT_FOUND');
        }

        if ($user->status !== 'ACTIVE') {
            return AuthorizationDecision::deny('STAFF_NOT_ACTIVE');
        }

        $grants = StaffGrant::query()
            ->where('staff_user_id', $principal->staffUserId)
            ->whereNull('revoked_at')
            ->where('tenant_id', $resource->tenantId)
            ->where('legal_entity_id', $resource->legalEntityId)
            ->get();

        if ($grants->isEmpty()) {
            return AuthorizationDecision::deny('NO_GRANT_IN_SCOPE');
        }

        $hasPermission = false;
        foreach ($grants as $grant) {
            if ($grant->resource_kind !== null) {
                if ($grant->resource_kind !== $resource->resourceKind) {
                    continue;
                }
                if ($grant->resource_id !== null && $grant->resource_id !== $resource->resourceId) {
                    continue;
                }
            }

            $permitted = StaffRolePermission::query()
                ->where('role_code', $grant->role_code)
                ->where('resource_kind', $resource->resourceKind)
                ->where('action', $action->value)
                ->exists();

            if ($permitted) {
                $hasPermission = true;
                break;
            }
        }

        if (! $hasPermission) {
            return AuthorizationDecision::deny('NO_ROLE_PERMISSION');
        }

        if ($separation !== null) {
            $separationDecision = $this->enforceSeparation($principal, $action, $separation);
            if (! $separationDecision->allowed) {
                return $separationDecision;
            }
        }

        return AuthorizationDecision::allow();
    }

    private function enforceSeparation(
        StaffPrincipal $principal,
        StaffAction $action,
        SeparationContext $separation,
    ): AuthorizationDecision {
        if (! in_array($action, [StaffAction::APPROVE, StaffAction::REJECT, StaffAction::RESOLVE, StaffAction::OVERRIDE, StaffAction::ADJUST], true)) {
            return AuthorizationDecision::allow();
        }

        if ($separation->proposerId !== null && $separation->proposerId === $principal->staffUserId) {
            return AuthorizationDecision::deny('SELF_APPROVAL_FORBIDDEN');
        }

        if (in_array($principal->staffUserId, $separation->priorActorIds, true)) {
            return AuthorizationDecision::deny('PRIOR_ACTOR_CANNOT_APPROVE');
        }

        return AuthorizationDecision::allow();
    }
}
