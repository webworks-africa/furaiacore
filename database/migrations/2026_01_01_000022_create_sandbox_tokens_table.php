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
        Schema::create('sandbox_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('token_hash')->unique();
            $table->text('subject_kind');
            $table->uuid('subject_id');
            $table->uuid('tenant_id');
            $table->text('label');
            $table->timestampTz('issued_at')->useCurrent();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['subject_kind', 'subject_id']);
            $table->index('tenant_id');
        });

        DB::statement("ALTER TABLE sandbox_tokens ADD CONSTRAINT sandbox_tokens_subject_kind_check CHECK (subject_kind IN ('CUSTOMER','STAFF'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_tokens');
    }
};
