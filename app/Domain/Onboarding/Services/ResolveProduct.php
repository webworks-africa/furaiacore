<?php

declare(strict_types=1);

namespace Domain\Onboarding\Services;

use Domain\Onboarding\Exceptions\OnboardingException;
use Domain\Onboarding\Models\ProductRegistryEntry;

final class ResolveProduct
{
    public function for(
        string $legalEntityId,
        string $currency,
        string $productCode,
        ?\DateTimeInterface $at = null,
    ): ProductRegistryEntry {
        $at ??= now();

        /** @var ProductRegistryEntry|null $product */
        $product = ProductRegistryEntry::query()
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('code', $productCode)
            ->where('status', 'ACTIVE')
            ->where('effective_from', '<=', $at)
            ->where(function ($q) use ($at): void {
                $q->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->orderByDesc('effective_from')
            ->first();

        if ($product === null) {
            throw OnboardingException::productNotAvailable();
        }

        return $product;
    }
}
