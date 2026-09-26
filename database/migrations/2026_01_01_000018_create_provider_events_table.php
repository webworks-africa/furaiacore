<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_events', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('provider');
            $table->text('provider_event_id');
            $table->text('provider_reference');
            $table->text('event_type');
            $table->jsonb('raw_body');
            $table->text('raw_body_sha256');
            $table->text('signature_kid');
            $table->timestampTz('provider_occurred_at')->nullable();
            $table->timestampTz('received_at')->useCurrent();

            $table->unique(['provider', 'provider_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_events');
    }
};
