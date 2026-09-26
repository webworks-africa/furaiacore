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
        Schema::create('holds', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('operation_id');
            $table->uuid('account_id');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->text('state')->default('ACTIVE');
            $table->bigInteger('version')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('resolved_at')->nullable();

            $table->unique('operation_id');
            $table->index('account_id');
            $table->index(['state', 'expires_at']);

            $table->foreign('operation_id')->references('id')->on('operations');
            $table->foreign('account_id')->references('id')->on('accounts');
        });

        DB::statement("ALTER TABLE holds ADD CONSTRAINT holds_state_check CHECK (state IN ('ACTIVE','CAPTURED','RELEASED','EXPIRED'))");
        DB::statement('ALTER TABLE holds ADD CONSTRAINT holds_amount_check CHECK (amount_minor > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('holds');
    }
};
