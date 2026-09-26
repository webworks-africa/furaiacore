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
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->smallInteger('exponent');
            $table->boolean('enabled')->default(false);
            $table->text('policy_version');
            $table->timestampTz('effective_at');
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('ALTER TABLE currencies ADD CONSTRAINT currencies_exponent_check CHECK (exponent BETWEEN 0 AND 6)');
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};
