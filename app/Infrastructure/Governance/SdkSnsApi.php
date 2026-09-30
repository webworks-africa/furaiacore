<?php

declare(strict_types=1);

namespace Infrastructure\Governance;

use Aws\Sns\SnsClient;
use Infrastructure\Governance\Contracts\AwsSnsApi;

final class SdkSnsApi implements AwsSnsApi
{
    public function __construct(private readonly SnsClient $client) {}

    public function publish(array $args): array
    {
        return $this->client->publish($args)->toArray();
    }

    public function listSubscriptionsByTopic(array $args): array
    {
        return $this->client->listSubscriptionsByTopic($args)->toArray();
    }
}
