<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Contracts;

use Domain\Reconciliation\Models\ReconciliationRun;

interface ReconciliationAlertSink
{
    /**
     * Deliver a threshold alert for a completed run. Implementations may
     * write to a log, a paging service, or a queue. Must be idempotent
     * per run id.
     *
     * @throws \Throwable to signal delivery failure
     */
    public function alert(ReconciliationRun $run): void;
}
