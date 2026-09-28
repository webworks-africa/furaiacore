<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Identity\Models\LegalEntity;
use Domain\Onboarding\Models\CustomerOnboardingPolicy;
use Domain\Onboarding\Models\ProductRegistryEntry;
use Illuminate\Database\Seeder;

class OnboardingPolicySeeder extends Seeder
{
    public function run(): void
    {
        $le = LegalEntity::query()->first();

        if ($le === null) {
            return;
        }

        ProductRegistryEntry::updateOrCreate(
            [
                'code' => 'CUSTOMER_WALLET_KES',
                'legal_entity_id' => $le->id,
                'currency' => 'KES',
            ],
            [
                'label' => 'Customer wallet (KES)',
                'account_class' => 'LIABILITY',
                'normal_side' => 'CREDIT',
                'spendable' => true,
                'allows_negative' => false,
                'status' => 'ACTIVE',
                'effective_from' => now()->subDay(),
                'effective_to' => null,
            ],
        );

        CustomerOnboardingPolicy::updateOrCreate(
            [
                'tenant_id' => '00000000-0000-7000-8000-000000000002',
                'legal_entity_id' => $le->id,
                'currency' => 'KES',
                'product_code' => 'CUSTOMER_WALLET_KES',
                'policy_version' => 'v1',
            ],
            [
                'allowed' => true,
                'requires_kyc' => true,
                'min_kyc_tier' => 'BASIC',
                'status' => 'ACTIVE',
                'effective_from' => now()->subDay(),
                'effective_to' => null,
            ],
        );
    }
}
