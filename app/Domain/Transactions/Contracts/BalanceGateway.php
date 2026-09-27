<?php

declare(strict_types=1);

namespace Domain\Transactions\Contracts;

use Domain\Accounts\Models\Account;
use Domain\Transactions\Models\Hold;

interface BalanceGateway
{
    public function resolveSpendable(
        string $accountId,
        string $legalEntityId,
        string $currency,
        string $ownerId,
        string $tenantId,
    ): ?Account;

    public function resolveCounterparty(
        string $accountId,
        string $legalEntityId,
        string $currency,
        string $tenantId,
    ): ?Account;

    public function reserve(
        string $accountId,
        string $operationId,
        string $currency,
        int $amountMinor,
        \DateTimeImmutable $expiresAt,
    ): Hold;

    public function capture(Hold $hold): void;

    public function release(Hold $hold, string $reason): void;
}
