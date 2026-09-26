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
        Schema::create('external_observations', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('provider');
            $table->text('source_sha256');
            $table->integer('row_number');
            $table->text('provider_reference');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->text('direction');
            $table->timestampTz('occurred_at');
            $table->date('settlement_date');
            $table->text('raw_evidence_uri');
            $table->text('match_state')->default('UNMATCHED');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['provider', 'source_sha256', 'row_number']);
            $table->index(['match_state', 'settlement_date']);
            $table->index('provider_reference');
        });

        DB::statement("ALTER TABLE external_observations ADD CONSTRAINT external_observations_direction_check CHECK (direction IN ('IN','OUT'))");
        DB::statement("ALTER TABLE external_observations ADD CONSTRAINT external_observations_match_state_check CHECK (match_state IN ('UNMATCHED','MATCHED','EXCEPTION'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('external_observations');
    }
};
