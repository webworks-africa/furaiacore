<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Contracts;

use Domain\Reconciliation\DTO\StatementPayload;

interface StatementSource
{
    public function provider(): string;

    /**
     * Pull a statement for the given legal entity, currency, and date.
     * Returns null if no statement is available for that period.
     */
    public function pull(
        string $legalEntityId,
        string $currency,
        \DateTimeInterface $statementDate,
    ): ?StatementPayload;
}
