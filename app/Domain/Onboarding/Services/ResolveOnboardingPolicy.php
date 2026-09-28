<?php

declare(strict_types=1);

namespace Domain\Onboarding\Services;

use Domain\Onboarding\Exceptions\OnboardingException;
use Domain\Onboarding\Models\CustomerOnboardingPolicy;

final class ResolveOnboardingPolicy
{
    public function for(
        string $tenantId,
        string $currency,
        string $productCode,
        ?\DateTimeInterface $at = null,
    ): CustomerOnboardingPolicy {
        $at ??= now();

        /** @var CustomerOnboardingPolicy|null $policy */
        $policy = CustomerOnboardingPolicy::query()
            ->where('tenant_id', $tenantId)
            ->where('currency', $currency)
            ->where('product_code', $productCode)
            ->where('status', 'ACTIVE')
            ->where('effective_from', '<=', $at)
            ->where(function ($q) use ($at): void {
                $q->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->orderByDesc('effective_from')
            ->first();

        if ($policy === null || ! $policy->allowed) {
            throw OnboardingException::policyUnavailable();
        }

        return $policy;
    }
}
