<?php

declare(strict_types=1);

namespace Domain\Staff\Exceptions;

final class CaseStateConflictException extends \RuntimeException
{
    public static function notProposed(string $currentState): self
    {
        return new self("Case is not in PROPOSED state (currently {$currentState}).");
    }

    public static function concurrentDecision(): self
    {
        return new self('Case was decided concurrently by another approver.');
    }

    public static function payloadChanged(): self
    {
        return new self('Case payload has changed since approval.');
    }
}
