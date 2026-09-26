<?php

declare(strict_types=1);

namespace Application\Commands\PostInternalTransfer;

final readonly class PostInternalTransferResult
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
