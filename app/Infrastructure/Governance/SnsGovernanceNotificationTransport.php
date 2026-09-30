<?php

declare(strict_types=1);

namespace Infrastructure\Governance;

use Domain\Governance\Contracts\GovernanceNotificationTransport;
use Infrastructure\Governance\Contracts\AwsSnsApi;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SnsGovernanceNotificationTransport implements GovernanceNotificationTransport
{
    public function __construct(
        private readonly AwsSnsApi $api,
        private readonly string $topicArn,
        private readonly string $region,
    ) {
        $pattern = '/\Aarn:aws:sns:'.preg_quote($region, '/').':[0-9]{12}:[A-Za-z0-9_-]{1,256}\z/';

        if (preg_match($pattern, $topicArn) !== 1) {
            throw new InvalidArgumentException('Configure a standard SNS topic ARN in the configured region.');
        }
    }

    public function hasConfirmedEmail(string $email): bool
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $args = ['TopicArn' => $this->topicArn];
        $seen = [];

        try {
            // A malformed pagination response must never create an unbounded loop.
            for ($page = 0; $page < 100; $page++) {
                $result = $this->api->listSubscriptionsByTopic($args);
                $subscriptions = $result['Subscriptions'] ?? null;

                if (! is_array($subscriptions)) {
                    throw new RuntimeException('Invalid SNS subscriptions response.');
                }

                foreach ($subscriptions as $subscription) {
                    if (! is_array($subscription)) {
                        throw new RuntimeException('Invalid SNS subscription.');
                    }

                    $endpoint = $subscription['Endpoint'] ?? null;
                    $arn = $subscription['SubscriptionArn'] ?? null;

                    if (($subscription['Protocol'] ?? null) === 'email'
                        && ($subscription['TopicArn'] ?? null) === $this->topicArn
                        && is_string($endpoint)
                        && strcasecmp($endpoint, $email) === 0
                        && is_string($arn)
                        && str_starts_with($arn, $this->topicArn.':')
                        && strlen($arn) > strlen($this->topicArn) + 1
                    ) {
                        return true;
                    }
                }

                $next = $result['NextToken'] ?? null;

                if ($next === null || $next === '') {
                    return false;
                }

                if (! is_string($next) || isset($seen[$next])) {
                    throw new RuntimeException('Invalid SNS pagination token.');
                }

                $seen[$next] = true;
                $args['NextToken'] = $next;
            }

            throw new RuntimeException('SNS subscription pagination limit exceeded.');
        } catch (Throwable $e) {
            throw new RuntimeException('SNS subscription verification failed.', 0, $e);
        }
    }

    public function sendProbe(string $reference): string
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $reference) !== 1) {
            throw new InvalidArgumentException('Probe reference must be 1-64 letters, digits, underscores or hyphens.');
        }

        try {
            $result = $this->api->publish([
                'TopicArn' => $this->topicArn,
                'Subject' => 'Furaia staging governance notification probe',
                'Message' => json_encode([
                    'event' => 'governance.notification.staging_probe',
                    'reference' => $reference,
                    'environment' => 'staging',
                    'occurred_at' => gmdate(DATE_ATOM),
                    'synthetic' => true,
                ], JSON_THROW_ON_ERROR),
            ]);

            $messageId = $result['MessageId'] ?? null;

            if (! is_string($messageId) || $messageId === '') {
                throw new RuntimeException('SNS did not return a message ID.');
            }

            return $messageId;
        } catch (Throwable $e) {
            // No fallback-to-log success. Acceptance remains unverified on error.
            throw new RuntimeException('SNS notification publication failed.', 0, $e);
        }
    }
}
