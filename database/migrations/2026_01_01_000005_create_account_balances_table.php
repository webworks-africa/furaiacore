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
        Schema::create('account_balances', function (Blueprint $table) {
            $table->uuid('account_id')->primary();
            $table->bigInteger('posted_minor')->default(0);
            $table->bigInteger('reserved_minor')->default(0);
            $table->bigInteger('version')->default(0);
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('account_id')->references('id')->on('accounts');
        });

        DB::statement('ALTER TABLE account_balances ADD CONSTRAINT account_balances_reserved_check CHECK (reserved_minor >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_balances');
    }
};
