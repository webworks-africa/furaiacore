<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Aws\MockHandler;
use Aws\Result;
use Aws\Sns\SnsClient;
use Infrastructure\Governance\SdkSnsApi;
use Infrastructure\Governance\SnsGovernanceNotificationTransport;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\FakeSnsApi;
use Tests\TestCase;

final class SnsNotificationTransportTest extends TestCase
{
    private string $topic = 'arn:aws:sns:af-south-1:123456789012:furaia-staging';

    private function transport(FakeSnsApi $api): SnsGovernanceNotificationTransport
    {
        return new SnsGovernanceNotificationTransport($api, $this->topic, 'af-south-1');
    }

    /** @return array<string, string> */
    private function subscription(string $arn): array
    {
        return [
            'Protocol' => 'email',
            'Endpoint' => 'ops@example.test',
            'TopicArn' => $this->topic,
            'SubscriptionArn' => $arn,
        ];
    }

    public function test_publish_uses_configured_topic_and_returns_acceptance_id(): void
    {
        $api = new FakeSnsApi;
        $this->assertSame('test-message-id', $this->transport($api)->sendProbe('C32_001'));
        $this->assertCount(1, $api->publishes);
        $this->assertSame($this->topic, $api->publishes[0]['TopicArn']);
        $this->assertStringContainsString('C32_001', $api->publishes[0]['Message']);
        $this->assertStringNotContainsString('ops@example.test', $api->publishes[0]['Message']);
    }

    public function test_publish_failure_is_not_reported_as_success(): void
    {
        $api = new FakeSnsApi;
        $api->failPublish = true;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SNS notification publication failed.');
        $this->transport($api)->sendProbe('C32_002');
    }

    public function test_missing_message_id_fails(): void
    {
        $api = new FakeSnsApi;
        $api->publishResult = [];
        $this->expectException(RuntimeException::class);
        $this->transport($api)->sendProbe('C32_003');
    }

    public function test_invalid_reference_makes_no_publish_call(): void
    {
        $api = new FakeSnsApi;

        try {
            $this->transport($api)->sendProbe("bad\nreference");
            $this->fail('Invalid reference was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $api->publishes);
        }
    }

    public function test_pending_confirmation_is_not_confirmed(): void
    {
        $api = new FakeSnsApi;
        $api->pages = [['Subscriptions' => [$this->subscription('PendingConfirmation')]]];
        $this->assertFalse($this->transport($api)->hasConfirmedEmail('ops@example.test'));
        $this->assertSame([], $api->publishes);
    }

    public function test_matching_confirmed_email_is_found_on_second_page(): void
    {
        $api = new FakeSnsApi;
        $api->pages = [
            ['Subscriptions' => [], 'NextToken' => 'page-2'],
            ['Subscriptions' => [$this->subscription($this->topic.':subscription-id')]],
        ];
        $this->assertTrue($this->transport($api)->hasConfirmedEmail('ops@example.test'));
        $this->assertCount(2, $api->lists);
        $this->assertSame('page-2', $api->lists[1]['NextToken'] ?? null);
    }

    public function test_another_topic_or_endpoint_is_not_confirmation(): void
    {
        $api = new FakeSnsApi;
        $other = $this->subscription($this->topic.':subscription-id');
        $other['TopicArn'] = 'arn:aws:sns:af-south-1:123456789012:other';
        $api->pages = [['Subscriptions' => [$other]]];
        $this->assertFalse($this->transport($api)->hasConfirmedEmail('ops@example.test'));
        $api->pages = [['Subscriptions' => [$this->subscription($this->topic.':subscription-id')]]];
        $this->assertFalse($this->transport($api)->hasConfirmedEmail('different@example.test'));
    }

    public function test_repeated_pagination_token_is_bounded(): void
    {
        $api = new FakeSnsApi;
        $api->pages = [
            ['Subscriptions' => [], 'NextToken' => 'repeat'],
            ['Subscriptions' => [], 'NextToken' => 'repeat'],
        ];

        try {
            $this->transport($api)->hasConfirmedEmail('ops@example.test');
            $this->fail('Repeated pagination token accepted.');
        } catch (RuntimeException) {
            $this->assertCount(2, $api->lists);
        }
    }

    public function test_malformed_subscription_response_fails(): void
    {
        $api = new FakeSnsApi;
        $api->pages = [['Subscriptions' => 'invalid']];
        $this->expectException(RuntimeException::class);
        $this->transport($api)->hasConfirmedEmail('ops@example.test');
    }

    public function test_fifo_topic_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SnsGovernanceNotificationTransport(new FakeSnsApi, $this->topic.'.fifo', 'af-south-1');
    }

    public function test_region_mismatch_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SnsGovernanceNotificationTransport(new FakeSnsApi, $this->topic, 'eu-west-1');
    }

    public function test_sdk_wrapper_uses_mock_handler_without_network(): void
    {
        $handler = new MockHandler;
        $handler->append(new Result(['MessageId' => 'sdk-mock-id']));
        $handler->append(new Result(['Subscriptions' => []]));
        $client = new SnsClient([
            'region' => 'af-south-1',
            'version' => '2010-03-31',
            'credentials' => ['key' => 'test-only', 'secret' => 'test-only'],
            'handler' => $handler,
        ]);
        $api = new SdkSnsApi($client);
        $this->assertSame('sdk-mock-id', $api->publish([
            'TopicArn' => $this->topic,
            'Subject' => 'test',
            'Message' => 'test',
        ])['MessageId']);
        $this->assertSame([], $api->listSubscriptionsByTopic(['TopicArn' => $this->topic])['Subscriptions']);
    }
}
