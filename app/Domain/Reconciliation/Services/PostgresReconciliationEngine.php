<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Rail\Models\RailInstruction;
use Domain\Reconciliation\Contracts\ReconciliationEngine;
use Domain\Reconciliation\Models\ExternalObservation;
use Domain\Reconciliation\Models\ReconciliationException;
use Domain\Reconciliation\Models\ReconciliationMatch;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostgresReconciliationEngine implements ReconciliationEngine
{
    public function ingest(
        string $provider,
        string $sourceSha256,
        string $rawEvidenceUri,
        array $rows,
    ): array {
        $ingested = 0;
        $matched = 0;
        $exceptions = 0;

        DB::transaction(function () use (
            $provider,
            $sourceSha256,
            $rawEvidenceUri,
            $rows,
            &$ingested,
            &$matched,
            &$exceptions,
        ): void {
            foreach ($rows as $row) {
                $observation = ExternalObservation::query()
                    ->where('provider', $provider)
                    ->where('source_sha256', $sourceSha256)
                    ->where('row_number', $row['row_number'])
                    ->lockForUpdate()
                    ->first();

                if ($observation !== null) {
                    continue;
                }

                $observation = ExternalObservation::create([
                    'id' => Uuid::v7()->toRfc4122(),
                    'provider' => $provider,
                    'source_sha256' => $sourceSha256,
                    'row_number' => $row['row_number'],
                    'provider_reference' => $row['provider_reference'],
                    'currency' => $row['currency'],
                    'amount_minor' => $row['amount_minor'],
                    'direction' => $row['direction'],
                    'occurred_at' => $row['occurred_at'],
                    'settlement_date' => $row['settlement_date'],
                    'raw_evidence_uri' => $rawEvidenceUri,
                    'match_state' => 'UNMATCHED',
                ]);
                $ingested++;

                $result = $this->match($observation);

                if ($result === 'MATCHED') {
                    $matched++;
                } else {
                    $exceptions++;
                }
            }
        });

        return ['ingested' => $ingested, 'matched' => $matched, 'exceptions' => $exceptions];
    }

    private function match(ExternalObservation $observation): string
    {
        $candidates = RailInstruction::query()
            ->where('provider', $observation->provider)
            ->where('provider_reference', $observation->provider_reference)
            ->where('currency', $observation->currency)
            ->where('amount_minor', $observation->amount_minor)
            ->where('direction', $observation->direction)
            ->lockForUpdate()
            ->get();

        if ($candidates->isEmpty()) {
            $this->openException(
                category: 'UNMATCHED_OBSERVATION',
                observation: $observation,
                instruction: null,
                reason: 'No rail instruction matches this observation exactly.',
            );

            return 'EXCEPTION';
        }

        if ($candidates->count() > 1) {
            $this->openException(
                category: 'DUPLICATE_OBSERVATION',
                observation: $observation,
                instruction: $candidates->first(),
                reason: 'Multiple rail instructions match this observation.',
            );

            return 'EXCEPTION';
        }

        /** @var RailInstruction $instruction */
        $instruction = $candidates->first();

        $existing = ReconciliationMatch::query()
            ->where('instruction_id', $instruction->id)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $this->openException(
                category: 'DUPLICATE_OBSERVATION',
                observation: $observation,
                instruction: $instruction,
                reason: 'Rail instruction already matched by another observation.',
            );

            return 'EXCEPTION';
        }

        ReconciliationMatch::create([
            'id' => Uuid::v7()->toRfc4122(),
            'observation_id' => $observation->id,
            'operation_id' => $instruction->operation_id,
            'instruction_id' => $instruction->id,
            'match_rule' => 'EXACT_PROVIDER_REF_AMOUNT_CURRENCY_DIRECTION',
            'approved_at' => now(),
        ]);

        $observation->match_state = 'MATCHED';
        $observation->save();

        return 'MATCHED';
    }

    private function openException(
        string $category,
        ExternalObservation $observation,
        ?RailInstruction $instruction,
        string $reason,
    ): void {
        $observation->match_state = 'EXCEPTION';
        $observation->save();

        ReconciliationException::create([
            'id' => Uuid::v7()->toRfc4122(),
            'category' => $category,
            'severity' => 'HIGH',
            'operation_id' => $instruction?->operation_id,
            'observation_id' => $observation->id,
            'instruction_id' => $instruction?->id,
            'state' => 'OPEN',
            'reason' => $reason,
            'evidence' => [
                'provider' => $observation->provider,
                'provider_reference' => $observation->provider_reference,
                'amount_minor' => $observation->amount_minor,
                'currency' => $observation->currency,
                'direction' => $observation->direction,
                'settlement_date' => $observation->settlement_date,
                'source_sha256' => $observation->source_sha256,
                'row_number' => $observation->row_number,
            ],
        ]);
    }
}
