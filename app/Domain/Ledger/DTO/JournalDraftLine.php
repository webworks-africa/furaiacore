<?php

declare(strict_types=1);

namespace Domain\Ledger\DTO;

use Domain\Accounts\Enums\Side;

final readonly class JournalDraftLine
{
    public function __construct(
        public string $accountId,
        public Side $side,
        public int $amountMinor,
        public int $lineNo,
    ) {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('Line amount must be positive.');
        }
        if ($lineNo <= 0) {
            throw new \InvalidArgumentException('Line number must be positive.');
        }
    }
}
