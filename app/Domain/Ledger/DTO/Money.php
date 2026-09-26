<?php

declare(strict_types=1);

namespace Domain\Ledger\DTO;

final readonly class Money
{
    public function __construct(
        public string $currency,
        public int $amountMinor,
    ) {
        if ($currency === '' || strlen($currency) !== 3) {
            throw new \InvalidArgumentException('Currency must be a 3-character ISO code.');
        }
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('Amount must be a positive integer in minor units.');
        }
    }
}
