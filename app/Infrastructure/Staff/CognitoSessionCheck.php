<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Domain\Staff\ValueObjects\VerifiedCognitoIdentity;
use Infrastructure\Staff\Contracts\CognitoUserApi;
use Throwable;

/** Each resolution checks Cognito; no positive or negative result cache. */
final readonly class CognitoSessionCheck
{
    public function __construct(private CognitoUserApi $api, private bool $enabled = false) {}

    public function accepts(#[\SensitiveParameter] string $token, VerifiedCognitoIdentity $identity): bool
    {
        if (! $this->enabled || $identity->expiresAt <= time()) {
            return false;
        }
        try {
            $result = $this->api->getUser($token);
            $attributes = $result['UserAttributes'] ?? null;
            if (! is_array($attributes) || ! array_is_list($attributes)) {
                return false;
            }
            $subjects = [];
            foreach ($attributes as $attribute) {
                if (! is_array($attribute) || ! isset($attribute['Name']) || ! is_string($attribute['Name'])) {
                    return false;
                }
                if ($attribute['Name'] === 'sub') {
                    $subjects[] = $attribute['Value'] ?? null;
                }
            }

            // The token can expire while the bounded network request is running.
            return $subjects === [$identity->subject] && $identity->expiresAt > time();
        } catch (Throwable) {
            // Never log the bearer token or SDK exception request/response payload.
            return false;
        }
    }
}
