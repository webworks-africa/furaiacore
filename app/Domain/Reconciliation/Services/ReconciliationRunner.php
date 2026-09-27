<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Reconciliation\Contracts\ReconciliationAlertSink;
use Domain\Reconciliation\Contracts\ReconciliationEngine;
use Domain\Reconciliation\Contracts\StatementSource;
use Domain\Reconciliation\DTO\StatementPayload;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Reconciliation\Models\ReconciliationRun;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class ReconciliationRunner
{
    public function __construct(
        private readonly StatementSource $source,
        private readonly ReconciliationEngine $engine,
        private readonly ReconciliationAlertSink $alerts,
        private readonly AuditSink $audit,
    ) {}

    /**
     * @return array{run: ReconciliationRun, outcome: string}
     */
    public function run(
        string $legalEntityId,
        string $currency,
        \DateTimeInterface $statementDate,
    ): array {
        $payload = $this->source->pull($legalEntityId, $currency, $statementDate);

        if ($payload === null) {
            return [
                'run' => $this->recordNoStatement($legalEntityId, $currency, $statementDate),
                'outcome' => 'NO_STATEMENT',
            ];
        }

        $existing = ReconciliationRun::query()
            ->where('provider', $this->source->provider())
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('statement_date', $statementDate->format('Y-m-d'))
            ->where('source_sha256', $payload->sourceSha256)
            ->first();

        if ($existing !== null && $existing->state === 'COMPLETED') {
            return ['run' => $existing, 'outcome' => 'IDEMPOTENT_REPLAY'];
        }

        $amended = ReconciliationRun::query()
            ->where('provider', $this->source->provider())
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('statement_date', $statementDate->format('Y-m-d'))
            ->where('source_sha256', '!=', $payload->sourceSha256)
            ->where('state', 'COMPLETED')
            ->exists();

        if ($amended) {
            $run = $this->recordAmended($legalEntityId, $currency, $statementDate, $payload);
            $this->openAmendedException($run);
            $this->audit->append(
                eventType: 'reconciliation.run.amended',
                actorKind: 'SYSTEM',
                actorId: null,
                resourceKind: 'reconciliation_run',
                resourceId: $run->id,
                requestId: null,
                outcome: 'AMENDED',
                redactedMetadata: [
                    'provider' => $run->provider,
                    'statement_date' => $statementDate->format('Y-m-d'),
                    'source_sha256' => $payload->sourceSha256,
                ],
            );

            return ['run' => $run, 'outcome' => 'AMENDED_FILE'];
        }

        $run = ReconciliationRun::create([
            'id' => Uuid::v7()->toRfc4122(),
            'provider' => $this->source->provider(),
            'legal_entity_id' => $legalEntityId,
            'currency' => $currency,
            'statement_date' => $statementDate->format('Y-m-d'),
            'source_sha256' => $payload->sourceSha256,
            'source_uri' => $payload->sourceUri,
            'state' => 'RUNNING',
            'started_at' => now(),
        ]);

        try {
            $ingestResult = $this->engine->ingest(
                provider: $this->source->provider(),
                sourceSha256: $payload->sourceSha256,
                rawEvidenceUri: $payload->sourceUri,
                rows: $payload->rows,
            );
        } catch (\Throwable $e) {
            $run->state = 'FAILED';
            $run->error_message = $e->getMessage();
            $run->completed_at = now();
            $run->save();

            $this->audit->append(
                eventType: 'reconciliation.run.failed',
                actorKind: 'SYSTEM',
                actorId: null,
                resourceKind: 'reconciliation_run',
                resourceId: $run->id,
                requestId: null,
                outcome: 'FAILED',
                redactedMetadata: ['error' => $e->getMessage()],
            );

            return ['run' => $run, 'outcome' => 'FAILED'];
        }

        $totalMinor = array_sum(array_map(
            fn (array $row): int => (int) $row['amount_minor'],
            $payload->rows,
        ));

        $exceptionValue = (int) DB::table('reconciliation_exceptions')
            ->where('state', 'OPEN')
            ->whereIn('observation_id', function ($query) use ($payload) {
                $query->select('id')
                    ->from('external_observations')
                    ->where('provider', $this->source->provider())
                    ->where('source_sha256', $payload->sourceSha256);
            })
            ->sum(DB::raw("(evidence->>'amount_minor')::bigint"));

        $decision = $this->decideThreshold($ingestResult['exceptions'], $exceptionValue);

        $run->state = 'COMPLETED';
        $run->ingested_count = $ingestResult['ingested'];
        $run->matched_count = $ingestResult['matched'];
        $run->exception_count = $ingestResult['exceptions'];
        $run->total_amount_minor = $totalMinor;
        $run->total_exceptions_value_minor = $exceptionValue;
        $run->threshold_decision = $decision;
        $run->completed_at = now();
        $run->save();

        if ($decision === 'BREACH') {
            try {
                $this->alerts->alert($run);
                $run->alert_state = 'DELIVERED';
                $run->save();
            } catch (\Throwable $e) {
                $run->alert_state = 'FAILED';
                $run->alert_error = $e->getMessage();
                $run->save();
            }
        } else {
            $run->alert_state = 'SKIPPED';
            $run->save();
        }

        $this->audit->append(
            eventType: 'reconciliation.run.completed',
            actorKind: 'SYSTEM',
            actorId: null,
            resourceKind: 'reconciliation_run',
            resourceId: $run->id,
            requestId: null,
            outcome: $decision,
            redactedMetadata: [
                'provider' => $run->provider,
                'statement_date' => $statementDate->format('Y-m-d'),
                'ingested' => $run->ingested_count,
                'matched' => $run->matched_count,
                'exceptions' => $run->exception_count,
                'exception_value_minor' => $exceptionValue,
            ],
        );

        return ['run' => $run, 'outcome' => 'COMPLETED'];
    }

    private function decideThreshold(int $exceptionCount, int $exceptionValueMinor): string
    {
        $warn = (int) config('reconciliation.warn_threshold_minor', 10_000);
        $breach = (int) config('reconciliation.breach_threshold_minor', 100_000);

        if ($exceptionValueMinor >= $breach) {
            return 'BREACH';
        }

        if ($exceptionValueMinor >= $warn || $exceptionCount > 0) {
            return 'WARN';
        }

        return 'OK';
    }

    private function recordNoStatement(
        string $legalEntityId,
        string $currency,
        \DateTimeInterface $statementDate,
    ): ReconciliationRun {
        $run = ReconciliationRun::create([
            'id' => Uuid::v7()->toRfc4122(),
            'provider' => $this->source->provider(),
            'legal_entity_id' => $legalEntityId,
            'currency' => $currency,
            'statement_date' => $statementDate->format('Y-m-d'),
            'source_sha256' => hash('sha256', 'NO_STATEMENT'),
            'source_uri' => 'none',
            'state' => 'COMPLETED',
            'ingested_count' => 0,
            'matched_count' => 0,
            'exception_count' => 0,
            'total_amount_minor' => 0,
            'total_exceptions_value_minor' => 0,
            'threshold_decision' => 'OK',
            'alert_state' => 'SKIPPED',
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        return $run;
    }

    private function recordAmended(
        string $legalEntityId,
        string $currency,
        \DateTimeInterface $statementDate,
        StatementPayload $payload,
    ): ReconciliationRun {
        return ReconciliationRun::create([
            'id' => Uuid::v7()->toRfc4122(),
            'provider' => $this->source->provider(),
            'legal_entity_id' => $legalEntityId,
            'currency' => $currency,
            'statement_date' => $statementDate->format('Y-m-d'),
            'source_sha256' => $payload->sourceSha256,
            'source_uri' => $payload->sourceUri,
            'state' => 'AMENDED',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    }

    private function openAmendedException(ReconciliationRun $run): void
    {
        ReconciliationException::create([
            'id' => Uuid::v7()->toRfc4122(),
            'category' => 'AMENDED_FILE',
            'severity' => 'HIGH',
            'observation_id' => null,
            'instruction_id' => null,
            'operation_id' => null,
            'state' => 'OPEN',
            'reason' => 'A different statement file was received for a period that already has a completed run.',
            'evidence' => [
                'provider' => $run->provider,
                'legal_entity_id' => $run->legal_entity_id,
                'currency' => $run->currency,
                'statement_date' => $run->statement_date,
                'new_source_sha256' => $run->source_sha256,
            ],
        ]);
    }
}
