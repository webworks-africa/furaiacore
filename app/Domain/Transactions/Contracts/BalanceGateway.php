<?php

declare(strict_types=1);

namespace Domain\Transactions\Contracts;

use Domain\Accounts\Models\Account;

interface BalanceGateway
{
    /**
     * Return the account if it exists, is OPEN, belongs to the given
     * legal entity and currency, and the owner matches the principal.
     * Returns null otherwise. No balance read is done here; funds checks
     * are owned by post_journal.
     */
    public function resolveSpendable(
        string $accountId,
        string $legalEntityId,
        string $currency,
        string $ownerId,
    ): ?Account;
}
