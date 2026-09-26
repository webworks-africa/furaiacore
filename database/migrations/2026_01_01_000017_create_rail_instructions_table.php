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
        Schema::create('rail_instructions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('operation_id');
            $table->uuid('hold_id')->nullable();
            $table->text('provider');
            $table->text('provider_reference');
            $table->text('direction');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('fee_minor')->default(0);
            $table->text('state');
            $table->bigInteger('version')->default(0);
            $table->jsonb('destination_payload');
            $table->text('last_provider_state')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['provider', 'provider_reference']);
            $table->index('operation_id');
            $table->index(['state', 'updated_at']);
        });

        DB::statement("ALTER TABLE rail_instructions ADD CONSTRAINT rail_instructions_direction_check CHECK (direction IN ('IN','OUT'))");
        DB::statement("ALTER TABLE rail_instructions ADD CONSTRAINT rail_instructions_state_check CHECK (state IN ('PENDING','SUBMITTING','SUBMITTED','UNKNOWN','CONFIRMED_SUCCESS','CONFIRMED_FAILURE','EXCEPTION'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('rail_instructions');
    }
};
