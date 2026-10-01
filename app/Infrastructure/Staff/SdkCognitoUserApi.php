<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Infrastructure\Staff\Contracts\CognitoUserApi;

final readonly class SdkCognitoUserApi implements CognitoUserApi
{
    public function __construct(private CognitoIdentityProviderClient $client) {}

    public function getUser(#[\SensitiveParameter] string $accessToken): array
    {
        return $this->client->getUser(['AccessToken' => $accessToken])->toArray();
    }
}
