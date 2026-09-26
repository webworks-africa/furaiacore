<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Contracts;

interface ReconciliationEngine
{
    /**
     * Ingest one statement file's rows and match against rail instructions.
     *
     * @param  string  $provider  provider id (e.g. "fake")
     * @param  string  $sourceSha256  sha256 of the raw statement file bytes
     * @param  string  $rawEvidenceUri  where the raw file is archived
     * @param  array<int, array{
     *     row_number: int,
     *     provider_reference: string,
     *     currency: string,
     *     amount_minor: int,
     *     direction: string,
     *     occurred_at: string,
     *     settlement_date: string
     * }>  $rows
     * @return array{ingested: int, matched: int, exceptions: int}
     */
    public function ingest(
        string $provider,
        string $sourceSha256,
        string $rawEvidenceUri,
        array $rows,
    ): array;
}
