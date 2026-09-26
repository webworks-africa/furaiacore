<?php

declare(strict_types=1);

namespace Domain\Errors;

abstract class DomainException extends \RuntimeException
{
    abstract public function code(): string;

    public function retryable(): bool
    {
        return false;
    }

    public function httpStatus(): int
    {
        return 422;
    }

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return [];
    }
}
