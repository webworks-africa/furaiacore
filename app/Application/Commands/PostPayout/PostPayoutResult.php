<?php

declare(strict_types=1);

namespace Application\Commands\PostPayout;

final readonly class PostPayoutResult
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public int $httpStatus,
        public array $body,
        public bool $replayed = false,
    ) {}
}
