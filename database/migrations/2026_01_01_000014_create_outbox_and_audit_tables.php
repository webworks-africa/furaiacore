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
        Schema::create('outbox', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('event_id')->unique();
            $table->text('event_type');
            $table->text('aggregate_kind');
            $table->uuid('aggregate_id');
            $table->bigInteger('aggregate_version')->default(0);
            $table->jsonb('payload');
            $table->text('status')->default('PENDING');
            $table->integer('attempts')->default(0);
            $table->timestampTz('available_at')->useCurrent();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['status', 'available_at']);
        });

        DB::statement("ALTER TABLE outbox ADD CONSTRAINT outbox_status_check CHECK (status IN ('PENDING','LEASED','PUBLISHED','DEAD_LETTERED'))");

        Schema::create('inbox', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('consumer');
            $table->uuid('event_id');
            $table->timestampTz('processed_at')->useCurrent();

            $table->unique(['consumer', 'event_id']);
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('event_type');
            $table->text('actor_kind');
            $table->uuid('actor_id')->nullable();
            $table->text('resource_kind');
            $table->uuid('resource_id')->nullable();
            $table->uuid('request_id')->nullable();
            $table->text('outcome');
            $table->jsonb('redacted_metadata');
            $table->binary('previous_hash')->nullable();
            $table->binary('hash');
            $table->timestampTz('occurred_at')->useCurrent();

            $table->index('event_type');
            $table->index('resource_kind');
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('inbox');
        Schema::dropIfExists('outbox');
    }
};
