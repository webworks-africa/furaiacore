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
        Schema::create('journals', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('event_id')->unique();
            $table->uuid('operation_id')->nullable();
            $table->text('posting_kind');
            $table->uuid('legal_entity_id');
            $table->char('currency', 3);
            $table->text('status')->default('DRAFT');
            $table->uuid('original_journal_id')->nullable()->unique();
            $table->text('reason_code');
            $table->timestampTz('occurred_at');
            $table->timestampTz('posted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['operation_id', 'posting_kind']);
            $table->foreign('legal_entity_id')->references('id')->on('legal_entities');
            $table->foreign('currency')->references('code')->on('currencies');
        });

        DB::statement("ALTER TABLE journals ADD CONSTRAINT journals_status_check CHECK (status IN ('DRAFT','POSTED'))");
        DB::statement("ALTER TABLE journals ADD CONSTRAINT journals_posted_check CHECK ((status = 'DRAFT' AND posted_at IS NULL) OR (status = 'POSTED' AND posted_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('journals');
    }
};
