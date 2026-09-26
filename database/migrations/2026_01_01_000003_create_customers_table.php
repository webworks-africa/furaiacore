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
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('legal_entity_id');
            $table->uuid('tenant_id');
            $table->text('identity_ref');
            $table->text('state');
            $table->text('risk_tier')->default('UNASSESSED');
            $table->text('kyc_version')->default('v0');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'identity_ref']);
            $table->index('legal_entity_id');
        });

        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_state_check CHECK (state IN ('NOT_STARTED','EVIDENCE_PENDING','PROVIDER_PENDING','REVIEW','VERIFIED','REJECTED','EXPIRED','SUSPENDED'))");
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_legal_entity_fk FOREIGN KEY (legal_entity_id) REFERENCES legal_entities(id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
