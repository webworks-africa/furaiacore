<?php

declare(strict_types=1);

namespace Domain\Rail\DTO;

final readonly class RawCallback
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $body,
        public array $headers,
        public string $peerAddress,
    ) {}
}
