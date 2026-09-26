<?php

declare(strict_types=1);

namespace Domain\Rail\Services;

use Domain\Rail\Contracts\CallbackVerifier;
use Domain\Rail\DTO\RawCallback;
use Domain\Rail\Exceptions\CallbackVerificationException;

final class HmacCallbackVerifier implements CallbackVerifier
{
    /**
     * @param  array<string, string>  $keys  kid => secret
     */
    public function __construct(
        private readonly array $keys,
        private readonly int $maxSkewSeconds = 300,
    ) {}

    public function verify(string $provider, RawCallback $callback): string
    {
        $kid = $callback->headers['X-Fake-Signature-Kid'] ?? null;
        $sig = $callback->headers['X-Fake-Signature'] ?? null;
        $tsHeader = $callback->headers['X-Fake-Timestamp'] ?? null;

        if (! is_string($kid) || ! is_string($sig) || ! is_string($tsHeader)) {
            throw CallbackVerificationException::malformed();
        }

        if (! isset($this->keys[$kid])) {
            throw CallbackVerificationException::unknownKey();
        }

        $ts = (int) $tsHeader;
        if (abs(time() - $ts) > $this->maxSkewSeconds) {
            throw CallbackVerificationException::signatureMismatch();
        }

        $expected = hash_hmac('sha256', $tsHeader.'.'.$callback->body, $this->keys[$kid]);

        if (! hash_equals($expected, $sig)) {
            throw CallbackVerificationException::signatureMismatch();
        }

        return $kid;
    }
}
