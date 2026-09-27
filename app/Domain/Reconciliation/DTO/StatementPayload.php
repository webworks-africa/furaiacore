<?php

declare(strict_types=1);

namespace Domain\Reconciliation\DTO;

final readonly class StatementPayload
{
    /**
     * @param  array<int, array{
     *     row_number: int,
     *     provider_reference: string,
     *     currency: string,
     *     amount_minor: int,
     *     direction: string,
     *     occurred_at: string,
     *     settlement_date: string
     * }>  $rows
     */
    public function __construct(
        public string $sourceSha256,
        public string $sourceUri,
        public array $rows,
    ) {}
}
