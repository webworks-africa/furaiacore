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
        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('provider');
            $table->uuid('legal_entity_id');
            $table->char('currency', 3);
            $table->date('statement_date');
            $table->text('source_sha256');
            $table->text('source_uri');
            $table->text('state');
            $table->integer('ingested_count')->default(0);
            $table->integer('matched_count')->default(0);
            $table->integer('exception_count')->default(0);
            $table->bigInteger('total_amount_minor')->default(0);
            $table->bigInteger('total_exceptions_value_minor')->default(0);
            $table->text('threshold_decision')->nullable();
            $table->text('alert_state')->default('NOT_ATTEMPTED');
            $table->text('alert_error')->nullable();
            $table->text('error_message')->nullable();
            $table->timestampTz('started_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(
                ['provider', 'legal_entity_id', 'currency', 'statement_date', 'source_sha256'],
                'reconciliation_runs_unique_attempt'
            );
            $table->index(['provider', 'legal_entity_id', 'currency', 'statement_date']);
            $table->index('state');
        });

        DB::statement("ALTER TABLE reconciliation_runs ADD CONSTRAINT recon_runs_state_check CHECK (state IN ('RUNNING','COMPLETED','FAILED','AMENDED'))");
        DB::statement("ALTER TABLE reconciliation_runs ADD CONSTRAINT recon_runs_threshold_check CHECK (threshold_decision IS NULL OR threshold_decision IN ('OK','WARN','BREACH'))");
        DB::statement("ALTER TABLE reconciliation_runs ADD CONSTRAINT recon_runs_alert_state_check CHECK (alert_state IN ('NOT_ATTEMPTED','DELIVERED','FAILED','SKIPPED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_runs');
    }
};
