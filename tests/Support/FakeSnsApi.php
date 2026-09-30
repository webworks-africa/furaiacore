<?php

declare(strict_types=1);

namespace Tests\Support;

use Infrastructure\Governance\Contracts\AwsSnsApi;
use RuntimeException;

final class FakeSnsApi implements AwsSnsApi
{
    /** @var list<array<string, mixed>> */
    public array $pages = [];

    /** @var list<array{TopicArn: string, Subject: string, Message: string}> */
    public array $publishes = [];

    /** @var list<array{TopicArn: string, NextToken?: string}> */
    public array $lists = [];

    /** @var array<string, mixed> */
    public array $publishResult = ['MessageId' => 'test-message-id'];

    public bool $failPublish = false;

    public function publish(array $args): array
    {
        $this->publishes[] = $args;

        if ($this->failPublish) {
            throw new RuntimeException('simulated failure');
        }

        return $this->publishResult;
    }

    public function listSubscriptionsByTopic(array $args): array
    {
        $this->lists[] = $args;

        return array_shift($this->pages) ?? ['Subscriptions' => []];
    }
}
