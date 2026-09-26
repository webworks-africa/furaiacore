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
        Schema::create('idempotency', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('scope');
            $table->text('key');
            $table->binary('fingerprint');
            $table->uuid('operation_id')->nullable();
            $table->text('status');
            $table->smallInteger('http_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('expires_at');

            $table->unique(['scope', 'key']);
        });

        DB::statement("ALTER TABLE idempotency ADD CONSTRAINT idempotency_status_check CHECK (status IN ('PROCESSING','FINAL'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency');
    }
};
