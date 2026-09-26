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
        Schema::create('reconciliation_exceptions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('category');
            $table->text('severity')->default('HIGH');
            $table->uuid('operation_id')->nullable();
            $table->uuid('observation_id')->nullable();
            $table->uuid('instruction_id')->nullable();
            $table->text('state')->default('OPEN');
            $table->text('reason');
            $table->jsonb('evidence');
            $table->timestampTz('opened_at')->useCurrent();
            $table->timestampTz('closed_at')->nullable();

            $table->index(['state', 'severity']);
            $table->index('operation_id');
            $table->index('observation_id');
        });

        DB::statement("ALTER TABLE reconciliation_exceptions ADD CONSTRAINT recon_exception_state_check CHECK (state IN ('OPEN','UNDER_REVIEW','RESOLVED','CLOSED'))");
        DB::statement("ALTER TABLE reconciliation_exceptions ADD CONSTRAINT recon_exception_severity_check CHECK (severity IN ('LOW','MEDIUM','HIGH','CRITICAL'))");
        DB::statement("ALTER TABLE reconciliation_exceptions ADD CONSTRAINT recon_exception_category_check CHECK (category IN ('UNMATCHED_OBSERVATION','MISSING_OBSERVATION','DUPLICATE_OBSERVATION','AMOUNT_MISMATCH','CURRENCY_MISMATCH','DIRECTION_MISMATCH','AMENDED_FILE'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_exceptions');
    }
};
