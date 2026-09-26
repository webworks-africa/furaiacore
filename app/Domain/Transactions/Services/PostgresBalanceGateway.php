<?php

declare(strict_types=1);

namespace Domain\Transactions\Services;

use Domain\Accounts\Enums\AccountClass;
use Domain\Accounts\Enums\AccountState;
use Domain\Accounts\Models\Account;
use Domain\Transactions\Contracts\BalanceGateway;

final class PostgresBalanceGateway implements BalanceGateway
{
    public function resolveSpendable(
        string $accountId,
        string $legalEntityId,
        string $currency,
        string $ownerId,
    ): ?Account {
        return Account::query()
            ->where('id', $accountId)
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('owner_id', $ownerId)
            ->where('class', AccountClass::LIABILITY->value)
            ->where('spendable', true)
            ->where('state', AccountState::OPEN->value)
            ->first();
    }
}
