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
        Schema::create('adjustment_templates', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('code');
            $table->text('label');
            $table->uuid('legal_entity_id');
            $table->char('currency', 3);
            $table->text('adjustment_type');
            $table->text('debit_account_code');
            $table->text('credit_account_code');
            $table->boolean('requires_evidence')->default(true);
            $table->text('status')->default('ACTIVE');
            $table->timestampTz('effective_from')->useCurrent();
            $table->timestampTz('effective_to')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['code', 'legal_entity_id', 'currency'], 'adjustment_templates_unique_code_scope');
            $table->index(['legal_entity_id', 'currency', 'status']);
        });

        DB::statement("ALTER TABLE adjustment_templates ADD CONSTRAINT adjustment_templates_type_check CHECK (adjustment_type IN ('OPERATOR_CORRECTION','PROVIDER_SETTLEMENT_FIX','CUSTOMER_REMEDIATION'))");
        DB::statement("ALTER TABLE adjustment_templates ADD CONSTRAINT adjustment_templates_status_check CHECK (status IN ('ACTIVE','SUSPENDED','RETIRED'))");
        DB::statement('ALTER TABLE adjustment_templates ADD CONSTRAINT adjustment_templates_distinct_accounts CHECK (debit_account_code <> credit_account_code)');

        Schema::create('adjustment_template_reason_codes', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('template_id');
            $table->text('reason_code');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['template_id', 'reason_code']);
            $table->foreign('template_id')->references('id')->on('adjustment_templates');
        });

        DB::statement("ALTER TABLE adjustment_template_reason_codes ADD CONSTRAINT adj_reason_codes_check CHECK (reason_code IN ('OPERATOR_CORRECTION','PROVIDER_SETTLEMENT_FIX','CUSTOMER_REMEDIATION'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('adjustment_template_reason_codes');
        Schema::dropIfExists('adjustment_templates');
    }
};
