<?php

declare(strict_types=1);

namespace Tests\Support;

use Infrastructure\Staff\Contracts\CognitoUserApi;
use Throwable;

final class FakeCognitoUserApi implements CognitoUserApi
{
    public int $calls = 0;

    /** @var array<string, mixed> */
    public array $response = ['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]];

    public ?Throwable $failure = null;

    public function getUser(#[\SensitiveParameter] string $accessToken): array
    {
        $this->calls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->response;
    }
}
