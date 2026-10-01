<?php

declare(strict_types=1);

namespace Infrastructure\Staff\Contracts;

interface CognitoKeyBundleSource
{
    /** Download original publisher bytes; never restamp fetched_at. */
    public function fetch(): string;
}
