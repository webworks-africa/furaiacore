<?php

declare(strict_types=1);

namespace Infrastructure\Governance\Contracts;

interface AwsSnsApi
{
    /**
     * @param  array{TopicArn: string, Subject: string, Message: string}  $args
     * @return array<string, mixed>
     */
    public function publish(array $args): array;

    /**
     * @param  array{TopicArn: string, NextToken?: string}  $args
     * @return array<string, mixed>
     */
    public function listSubscriptionsByTopic(array $args): array;
}
