<?php

declare(strict_types=1);

namespace Domain\Transactions\Contracts;

use Domain\Accounts\Models\Account;
use Domain\Transactions\Models\Hold;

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

    /**
     * Reserve amount on the source account by incrementing
     * reserved_minor atomically and creating a Hold row.
     * Fails if available < amount.
     */
    public function reserve(
        string $accountId,
        string $operationId,
        string $currency,
        int $amountMinor,
        \DateTimeImmutable $expiresAt,
    ): Hold;

    /**
     * Capture a hold by decrementing reserved_minor. Caller must post the
     * corresponding journal via PostingGateway in the same DB transaction.
     */
    public function capture(Hold $hold): void;

    /**
     * Release a hold by decrementing reserved_minor. Used on definitive
     * non-execution. Must not be called on UNKNOWN.
     */
    public function release(Hold $hold, string $reason): void;
}
