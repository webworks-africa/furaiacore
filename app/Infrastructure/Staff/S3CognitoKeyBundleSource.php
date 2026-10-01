<?php

declare(strict_types=1);

namespace Infrastructure\Staff;

use Aws\S3\S3Client;
use Infrastructure\Staff\Contracts\CognitoKeyBundleSource;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final readonly class S3CognitoKeyBundleSource implements CognitoKeyBundleSource
{
    public function __construct(private S3Client $client, private string $bucket, private string $owner) {}

    public function fetch(): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', $this->bucket) !== 1
            || preg_match('/^[0-9]{12}$/D', $this->owner) !== 1) {
            throw new RuntimeException('Trusted staff key source is not configured.');
        }
        $result = $this->client->getObject([
            'Bucket' => $this->bucket,
            'Key' => 'staff/cognito-jwks.json',
            'ExpectedBucketOwner' => $this->owner,
            // Limit the response as well as the bytes read into memory.
            'Range' => 'bytes=0-65536',
        ]);
        $body = $result['Body'];
        if (! $body instanceof StreamInterface) {
            throw new RuntimeException('Trusted staff key response invalid.');
        }
        try {
            $raw = '';
            while (strlen($raw) <= 65536) {
                $chunk = $body->read(65537 - strlen($raw));
                if ($chunk === '' && $body->eof()) {
                    break;
                }
                if ($chunk === '') {
                    throw new RuntimeException('Trusted staff key response incomplete.');
                }
                $raw .= $chunk;
            }
            if ($raw === '' || strlen($raw) > 65536) {
                throw new RuntimeException('Trusted staff key response too large or incomplete.');
            }

            return $raw;
        } finally {
            $body->close();
        }
    }
}
