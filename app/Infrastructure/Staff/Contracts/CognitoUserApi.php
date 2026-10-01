<?php

declare(strict_types=1);

namespace Infrastructure\Staff\Contracts;

interface CognitoUserApi
{
    /** @return array<string, mixed> */
    public function getUser(#[\SensitiveParameter] string $accessToken): array;
}
