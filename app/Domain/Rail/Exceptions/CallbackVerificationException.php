<?php

declare(strict_types=1);

namespace Domain\Rail\Exceptions;

final class CallbackVerificationException extends \RuntimeException
{
    public static function signatureMismatch(): self
    {
        return new self('Callback signature mismatch.');
    }

    public static function unknownKey(): self
    {
        return new self('Callback key unknown or expired.');
    }

    public static function malformed(): self
    {
        return new self('Callback payload malformed.');
    }
}
