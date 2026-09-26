<?php

declare(strict_types=1);

namespace Domain\Ledger\Exceptions;

final class JournalPostException extends \RuntimeException
{
    public static function fromPostgres(string $message): self
    {
        return new self($message);
    }
}
