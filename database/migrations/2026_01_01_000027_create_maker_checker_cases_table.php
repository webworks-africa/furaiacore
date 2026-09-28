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
        Schema::create('maker_checker_cases', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('kind');
            $table->text('resource_kind');
            $table->uuid('resource_id')->nullable();
            $table->uuid('tenant_id');
            $table->uuid('legal_entity_id');
            $table->jsonb('payload');
            $table->text('payload_sha256');
            $table->text('state')->default('PROPOSED');
            $table->uuid('proposed_by');
            $table->uuid('decided_by')->nullable();
            $table->text('decision')->nullable();
            $table->text('decision_reason')->nullable();
            $table->bigInteger('version')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['state', 'expires_at']);
            $table->index(['tenant_id', 'legal_entity_id']);
            $table->index('proposed_by');
        });

        DB::statement("ALTER TABLE maker_checker_cases ADD CONSTRAINT mc_cases_state_check CHECK (state IN ('PROPOSED','APPROVED','REJECTED','CANCELLED','EXPIRED'))");
        DB::statement("ALTER TABLE maker_checker_cases ADD CONSTRAINT mc_cases_decision_check CHECK (decision IS NULL OR decision IN ('APPROVED','REJECTED','CANCELLED'))");
        DB::statement("ALTER TABLE maker_checker_cases ADD CONSTRAINT mc_cases_decided_check CHECK ((state = 'PROPOSED' AND decided_at IS NULL AND decided_by IS NULL AND decision IS NULL) OR (state IN ('APPROVED','REJECTED','CANCELLED') AND decided_at IS NOT NULL AND decided_by IS NOT NULL AND decision IS NOT NULL AND decision_reason IS NOT NULL) OR (state = 'EXPIRED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('maker_checker_cases');
    }
};
