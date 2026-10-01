<?php

declare(strict_types=1);

namespace Tests\Support;

use Infrastructure\Staff\Contracts\CognitoKeyBundleSource;
use RuntimeException;

final class FakeCognitoKeyBundleSource implements CognitoKeyBundleSource
{
    public int $calls = 0;

    public bool $fail = false;

    public function __construct(public string $raw) {}

    public function fetch(): string
    {
        $this->calls++;
        if ($this->fail) {
            throw new RuntimeException('Test-only simulated S3 failure');
        }

        return $this->raw;
    }
}
