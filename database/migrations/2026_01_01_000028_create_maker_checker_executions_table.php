<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maker_checker_executions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('case_id');
            $table->text('idempotency_key');
            $table->text('state')->default('PENDING');
            $table->jsonb('result')->nullable();
            $table->text('failure_reason')->nullable();
            $table->uuid('executed_by');
            $table->timestampTz('started_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['case_id', 'idempotency_key'], 'mc_executions_unique_attempt');
            $table->index('case_id');
            $table->index('state');
        });

        DB::statement("ALTER TABLE maker_checker_executions ADD CONSTRAINT mc_executions_state_check CHECK (state IN ('PENDING','SUCCEEDED','FAILED','REJECTED_NOT_APPROVED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('maker_checker_executions');
    }
};
