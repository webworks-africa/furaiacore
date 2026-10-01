<?php

declare(strict_types=1);

namespace Tests\Unit\Staff;

use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Infrastructure\Staff\S3CognitoKeyBundleSource;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class S3CognitoKeyBundleSourceTest extends TestCase
{
    private function source(MockHandler $handler, string $bucket = 'furaia-staging-staff-keys', string $owner = '123456789012'): S3CognitoKeyBundleSource
    {
        return new S3CognitoKeyBundleSource(new S3Client([
            'region' => 'af-south-1', 'version' => '2006-03-01',
            // Test-only credentials; mock handler makes no network request.
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'retries' => 0, 'handler' => $handler,
        ]), $bucket, $owner);
    }

    public function test_sdk_fetch_is_bounded_owner_pinned_and_reads_exact_publisher_bytes(): void
    {
        $handler = new MockHandler;
        $body = Utils::streamFor('{"original":"bytes"}');
        $handler->append(new Result(['Body' => $body]));
        $this->assertSame('{"original":"bytes"}', $this->source($handler)->fetch());
        $command = $handler->getLastCommand();
        $this->assertSame('GetObject', $command->getName());
        $this->assertSame('staff/cognito-jwks.json', $command['Key']);
        $this->assertSame('123456789012', $command['ExpectedBucketOwner']);
        $this->assertSame('bytes=0-65536', $command['Range']);
        $this->assertFalse($body->isReadable());
    }

    public function test_oversized_response_is_rejected_and_closed(): void
    {
        $handler = new MockHandler;
        $body = Utils::streamFor(str_repeat('x', 65537));
        $handler->append(new Result(['Body' => $body]));
        try {
            $this->source($handler)->fetch();
            $this->fail('Oversized response accepted.');
        } catch (RuntimeException) {
            $this->assertFalse($body->isReadable());
        }
    }

    public function test_empty_or_invalid_response_fails_closed(): void
    {
        foreach ([Utils::streamFor(''), 'invalid'] as $body) {
            $handler = new MockHandler;
            $handler->append(new Result(['Body' => $body]));
            try {
                $this->source($handler)->fetch();
                $this->fail('Invalid response accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Trusted staff key response', $exception->getMessage());
            }
        }
    }

    public function test_invalid_configuration_fails_before_any_request(): void
    {
        foreach ([['https://evil.example.test', '123456789012'], ['valid-bucket', 'not-an-account']] as [$bucket, $owner]) {
            $handler = new MockHandler;
            try {
                $this->source($handler, $bucket, $owner)->fetch();
                $this->fail('Invalid source configuration accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Trusted staff key source is not configured.', $exception->getMessage());
                $this->assertCount(0, $handler);
            }
        }
    }
}
