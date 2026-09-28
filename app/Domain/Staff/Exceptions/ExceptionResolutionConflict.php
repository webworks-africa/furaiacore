<?php

declare(strict_types=1);

namespace Domain\Staff\Exceptions;

final class ExceptionResolutionConflict extends \RuntimeException
{
    public static function evidenceChanged(): self
    {
        return new self('EXCEPTION_EVIDENCE_CHANGED');
    }

    public static function stateChanged(string $current): self
    {
        return new self('EXCEPTION_STATE_CHANGED:'.$current);
    }

    public static function versionChanged(int $expected, int $actual): self
    {
        return new self("EXCEPTION_VERSION_CHANGED:expected={$expected}:actual={$actual}");
    }

    public static function financialsChanged(): self
    {
        return new self('EXCEPTION_FINANCIALS_CHANGED');
    }
}
