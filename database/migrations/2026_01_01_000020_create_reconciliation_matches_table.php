<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_matches', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('observation_id')->unique();
            $table->uuid('operation_id');
            $table->uuid('instruction_id');
            $table->text('match_rule');
            $table->timestampTz('approved_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('observation_id')->references('id')->on('external_observations');
            $table->foreign('operation_id')->references('id')->on('operations');
            $table->foreign('instruction_id')->references('id')->on('rail_instructions');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_matches');
    }
};
