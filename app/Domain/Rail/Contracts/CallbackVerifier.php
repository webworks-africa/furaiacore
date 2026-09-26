<?php

declare(strict_types=1);

namespace Domain\Rail\Contracts;

use Domain\Rail\DTO\RawCallback;
use Domain\Rail\Exceptions\CallbackVerificationException;

interface CallbackVerifier
{
    /**
     * Verify the signature over the raw bytes and return the key id.
     *
     * @throws CallbackVerificationException
     */
    public function verify(string $provider, RawCallback $callback): string;
}
