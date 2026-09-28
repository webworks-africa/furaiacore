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
        Schema::create('customer_onboarding_policies', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('legal_entity_id');
            $table->char('currency', 3);
            $table->text('product_code');
            $table->boolean('allowed')->default(false);
            $table->boolean('requires_kyc')->default(true);
            $table->text('min_kyc_tier')->default('STANDARD');
            $table->text('policy_version');
            $table->text('status')->default('ACTIVE');
            $table->timestampTz('effective_from')->useCurrent();
            $table->timestampTz('effective_to')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(
                ['tenant_id', 'legal_entity_id', 'currency', 'product_code', 'policy_version'],
                'onboarding_policies_unique'
            );
            $table->index(['tenant_id', 'currency', 'status']);
        });

        DB::statement("ALTER TABLE customer_onboarding_policies ADD CONSTRAINT onboarding_policies_status_check CHECK (status IN ('ACTIVE','SUSPENDED','RETIRED'))");
        DB::statement("ALTER TABLE customer_onboarding_policies ADD CONSTRAINT onboarding_policies_kyc_tier_check CHECK (min_kyc_tier IN ('BASIC','STANDARD','ENHANCED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_onboarding_policies');
    }
};
