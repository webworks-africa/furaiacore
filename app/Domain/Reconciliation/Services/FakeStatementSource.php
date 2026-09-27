<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Reconciliation\Contracts\StatementSource;
use Domain\Reconciliation\DTO\StatementPayload;

/**
 * Synthetic statement source. Register rows per (legal_entity, currency,
 * statement_date). Only one payload is held per period; register replaces.
 * Used in tests and sandbox environments. Not enabled in production.
 */
final class FakeStatementSource implements StatementSource
{
    /**
     * @var array<string, array{
     *     sha256: string,
     *     uri: string,
     *     rows: array<int, array{
     *         row_number: int,
     *         provider_reference: string,
     *         currency: string,
     *         amount_minor: int,
     *         direction: string,
     *         occurred_at: string,
     *         settlement_date: string
     *     }>
     * }>
     */
    private array $statements = [];

    public function provider(): string
    {
        return 'fake';
    }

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
    public function register(
        string $legalEntityId,
        string $currency,
        string $statementDate,
        array $rows,
        string $sourceUri,
    ): void {
        $key = $legalEntityId.'|'.$currency.'|'.$statementDate;

        $this->statements[$key] = [
            'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
            'uri' => $sourceUri,
            'rows' => $rows,
        ];
    }

    public function pull(
        string $legalEntityId,
        string $currency,
        \DateTimeInterface $statementDate,
    ): ?StatementPayload {
        $key = $legalEntityId.'|'.$currency.'|'.$statementDate->format('Y-m-d');

        if (! isset($this->statements[$key])) {
            return null;
        }

        $entry = $this->statements[$key];

        return new StatementPayload(
            sourceSha256: $entry['sha256'],
            sourceUri: $entry['uri'],
            rows: $entry['rows'],
        );
    }

    public function clear(): void
    {
        $this->statements = [];
    }
}
