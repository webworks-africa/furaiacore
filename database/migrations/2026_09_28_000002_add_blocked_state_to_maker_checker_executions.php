<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds BLOCKED as a valid state on maker_checker_executions.
 *
 * BLOCKED is a retryable state used when a money effect could not run
 * because the money-writes gate denied or was unavailable. The case
 * remains APPROVED. The execution idempotency key is not consumed. A
 * later retry under the same key, once the gate allows, will run the
 * effect and transition the execution to SUCCEEDED or FAILED.
 *
 * Distinct from FAILED, which is terminal for the effect attempt and
 * the caller must open a new case.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE maker_checker_executions DROP CONSTRAINT mc_executions_state_check');
        DB::statement("ALTER TABLE maker_checker_executions ADD CONSTRAINT mc_executions_state_check CHECK (state IN ('PENDING','BLOCKED','SUCCEEDED','FAILED','REJECTED_NOT_APPROVED'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE maker_checker_executions DROP CONSTRAINT mc_executions_state_check');
        DB::statement("ALTER TABLE maker_checker_executions ADD CONSTRAINT mc_executions_state_check CHECK (state IN ('PENDING','SUCCEEDED','FAILED','REJECTED_NOT_APPROVED'))");
    }
};
