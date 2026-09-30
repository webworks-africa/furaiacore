<?php

declare(strict_types=1);

namespace Domain\Onboarding\Services;

use Domain\Accounts\Models\Account;
use Domain\Identity\Models\Customer;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Domain\Onboarding\Exceptions\OnboardingException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class OpenAccount
{
    public function __construct(
        private readonly ResolveOnboardingPolicy $policies,
        private readonly ResolveProduct $products,
    ) {}

    public function open(
        SandboxPrincipal $principal,
        string $productCode,
        string $currency,
    ): Account {
        $policy = $this->policies->for(
            tenantId: $principal->tenantId,
            currency: $currency,
            productCode: $productCode,
        );

        return DB::transaction(function () use ($principal, $policy, $productCode, $currency): Account {
            /** @var Customer|null $customer */
            $customer = Customer::query()
                ->where('id', $principal->subjectId)
                ->where('tenant_id', $principal->tenantId)
                ->lockForUpdate()
                ->first();

            if ($customer === null) {
                throw OnboardingException::customerNotFound();
            }

            if ($policy->requires_kyc && $customer->state->value !== 'VERIFIED') {
                throw OnboardingException::kycRequired();
            }

            $product = $this->products->for(
                legalEntityId: $policy->legal_entity_id,
                currency: $currency,
                productCode: $productCode,
            );

            $existing = Account::query()
                ->where('tenant_id', $principal->tenantId)
                ->where('owner_kind', 'CUSTOMER')
                ->where('owner_id', $principal->subjectId)
                ->where('product_code', $productCode)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $account = Account::create([
                'id' => Uuid::v7()->toRfc4122(),
                'legal_entity_id' => $policy->legal_entity_id,
                'tenant_id' => $principal->tenantId,
                'currency' => $currency,
                'code' => 'CUST-'.$principal->subjectId.'-'.$productCode,
                'owner_kind' => 'CUSTOMER',
                'owner_id' => $principal->subjectId,
                'product_code' => $productCode,
                'class' => $product->account_class,
                'normal_side' => $product->normal_side,
                'spendable' => $product->spendable,
                'allows_negative' => $product->allows_negative,
                'state' => 'OPEN',
            ]);

            // The locked customer serializes account opening for this owner.
            // Runtime cannot insert or update the balance projection directly.
            DB::select('SELECT public.initialize_customer_account_balance(?, ?, ?)', [
                $account->id,
                $principal->tenantId,
                $principal->subjectId,
            ]);

            return $account;
        });
    }
}
