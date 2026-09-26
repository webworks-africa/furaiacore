<?php

declare(strict_types=1);

namespace Domain\Rail\DTO;

final readonly class ProviderEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $providerReference,
        public string $eventType,
        public array $payload,
        public string $rawBodySha256,
        public \DateTimeImmutable $occurredAt,
    ) {}
}
