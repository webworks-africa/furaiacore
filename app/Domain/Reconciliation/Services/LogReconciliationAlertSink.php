<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Reconciliation\Contracts\ReconciliationAlertSink;
use Domain\Reconciliation\Models\ReconciliationRun;
use Illuminate\Support\Facades\Log;

final class LogReconciliationAlertSink implements ReconciliationAlertSink
{
    public function alert(ReconciliationRun $run): void
    {
        Log::channel('stack')->warning('reconciliation.threshold.breach', [
            'run_id' => $run->id,
            'provider' => $run->provider,
            'legal_entity_id' => $run->legal_entity_id,
            'currency' => $run->currency,
            'statement_date' => $run->statement_date,
            'exception_count' => $run->exception_count,
            'exception_value_minor' => $run->total_exceptions_value_minor,
        ]);
    }
}
