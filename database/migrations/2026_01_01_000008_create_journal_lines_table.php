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
        Schema::create('journal_lines', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('journal_id');
            $table->uuid('account_id');
            $table->char('side', 6);
            $table->bigInteger('amount_minor');
            $table->smallInteger('line_no');

            $table->unique(['journal_id', 'line_no']);
            $table->foreign('journal_id')->references('id')->on('journals');
            $table->foreign('account_id')->references('id')->on('accounts');
        });

        DB::statement("ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_side_check CHECK (side IN ('DEBIT','CREDIT'))");
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_amount_check CHECK (amount_minor > 0)');
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_line_no_check CHECK (line_no > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
    }
};
