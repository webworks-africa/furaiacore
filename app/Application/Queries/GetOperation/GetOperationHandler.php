<?php

declare(strict_types=1);

namespace Application\Queries\GetOperation;

use Domain\Transactions\Models\Operation;
use Illuminate\Support\Facades\DB;

final class GetOperationHandler
{
    /**
     * @return array<string, mixed>|null
     */
    public function handle(GetOperationQuery $query): ?array
    {
        $operation = Operation::query()
            ->where('id', $query->operationId)
            ->where('tenant_id', $query->principal->tenantId)
            ->where('principal_id', $query->principal->subjectId)
            ->first();

        if ($operation === null) {
            return null;
        }

        $journalId = DB::table('journals')
            ->where('operation_id', $operation->id)
            ->value('id');

        return [
            'id' => $operation->id,
            'kind' => $operation->kind->value,
            'state' => $operation->state->value,
            'amount' => [
                'currency' => $operation->currency,
                'amount_minor' => $operation->amount_minor,
            ],
            'fee' => [
                'currency' => $operation->currency,
                'amount_minor' => $operation->fee_minor,
            ],
            'source_account_id' => $operation->source_account_id,
            'destination_account_id' => $operation->destination_account_id,
            'journal_id' => $journalId,
            'business_reference' => $operation->business_reference,
            'provider_id' => $operation->provider_id,
            'provider_reference' => $operation->provider_reference,
            'created_at' => $operation->created_at->toIso8601String(),
            'updated_at' => $operation->updated_at->toIso8601String(),
        ];
    }
}
