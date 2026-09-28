<?php

declare(strict_types=1);

namespace Domain\Onboarding\Services;

use Domain\Identity\Enums\CustomerState;
use Domain\Identity\Models\Customer;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Support\Facades\DB;

final class CreateCustomer
{
    public function __construct(
        private readonly ResolveOnboardingPolicy $policies,
    ) {}

    public function create(
        SandboxPrincipal $principal,
        string $identityRef,
        string $currency,
        string $productCode,
        string $idempotencyKey,
    ): Customer {
        $policy = $this->policies->for(
            tenantId: $principal->tenantId,
            currency: $currency,
            productCode: $productCode,
        );

        return DB::transaction(function () use ($principal, $identityRef, $policy, $idempotencyKey): Customer {
            $existing = Customer::query()
                ->where('id', $principal->subjectId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            return Customer::create([
                'id' => $principal->subjectId,
                'legal_entity_id' => $policy->legal_entity_id,
                'tenant_id' => $principal->tenantId,
                'identity_ref' => $identityRef,
                'state' => CustomerState::NOT_STARTED,
                'risk_tier' => 'UNASSESSED',
                'kyc_version' => 'none',
                'idempotency_key' => $idempotencyKey,
            ]);
        });
    }
}
