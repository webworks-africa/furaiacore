<?php

declare(strict_types=1);

namespace Domain\Onboarding\Exceptions;

use Domain\Errors\DomainException;

final class OnboardingException extends DomainException
{
    public function code(): string
    {
        return $this->getMessage();
    }

    public function httpStatus(): int
    {
        return 422;
    }

    public static function policyUnavailable(): self
    {
        return new self('ONBOARDING_POLICY_UNAVAILABLE');
    }

    public static function productNotAvailable(): self
    {
        return new self('PRODUCT_NOT_AVAILABLE');
    }

    public static function kycRequired(): self
    {
        return new self('KYC_REQUIRED');
    }

    public static function productAlreadyOpened(): self
    {
        return new self('PRODUCT_ALREADY_OPENED');
    }

    public static function accountAlreadyExists(): self
    {
        return new self('ACCOUNT_ALREADY_EXISTS');
    }

    public static function customerNotFound(): self
    {
        return new self('CUSTOMER_NOT_FOUND');
    }
}
