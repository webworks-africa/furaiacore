<?php

declare(strict_types=1);

namespace Domain\Staff\Contracts;

use Domain\Staff\DTO\AuthorizationDecision;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\DTO\SeparationContext;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\ValueObjects\StaffPrincipal;

interface StaffAuthorizationService
{
    public function authorize(
        StaffPrincipal $principal,
        ResourceRef $resource,
        StaffAction $action,
        ?SeparationContext $separation = null,
    ): AuthorizationDecision;
}
