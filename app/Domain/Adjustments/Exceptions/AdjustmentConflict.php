<?php

declare(strict_types=1);

namespace Domain\Adjustments\Exceptions;

final class AdjustmentConflict extends \RuntimeException
{
    public static function templateNotFound(): self
    {
        return new self('TEMPLATE_NOT_FOUND');
    }

    public static function templateNotActive(): self
    {
        return new self('TEMPLATE_NOT_ACTIVE');
    }

    public static function templateOutOfScope(): self
    {
        return new self('TEMPLATE_OUT_OF_SCOPE');
    }

    public static function reasonCodeNotPermitted(string $code): self
    {
        return new self('REASON_CODE_NOT_PERMITTED:'.$code);
    }

    public static function evidenceRequired(): self
    {
        return new self('EVIDENCE_REQUIRED');
    }

    public static function accountCodeNotFound(string $code): self
    {
        return new self('ACCOUNT_CODE_NOT_FOUND:'.$code);
    }

    public static function postFailed(string $message): self
    {
        return new self('POST_FAILED:'.$message);
    }
}
