<?php

declare(strict_types=1);

namespace Domain\Onboarding\Services;

use Domain\Identity\Enums\CustomerState;
use Domain\Identity\Models\Customer;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Onboarding\Exceptions\OnboardingException;
use Illuminate\Support\Facades\DB;

final class SandboxVerifyCustomer
{
    public function verify(
        SandboxPrincipal $principal,
        string $customerId,
    ): Customer {
        return DB::transaction(function () use ($principal, $customerId): Customer {
            /** @var Customer|null $customer */
            $customer = Customer::query()
                ->where('id', $customerId)
                ->where('tenant_id', $principal->tenantId)
                ->lockForUpdate()
                ->first();

            if ($customer === null) {
                throw OnboardingException::customerNotFound();
            }

            if ($customer->state === CustomerState::VERIFIED) {
                return $customer;
            }

            $allowed = [
                CustomerState::NOT_STARTED,
                CustomerState::EVIDENCE_PENDING,
                CustomerState::PROVIDER_PENDING,
                CustomerState::REVIEW,
            ];

            if (! in_array($customer->state, $allowed, true)) {
                throw OnboardingException::kycRequired();
            }

            $customer->state = CustomerState::VERIFIED;
            $customer->risk_tier = 'LOW';
            $customer->kyc_version = 'sandbox';
            $customer->save();

            return $customer;
        });
    }
}
