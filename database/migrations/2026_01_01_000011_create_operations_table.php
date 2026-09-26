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
        Schema::create('operations', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('kind');
            $table->uuid('principal_id');
            $table->uuid('tenant_id');
            $table->uuid('legal_entity_id');
            $table->uuid('source_account_id')->nullable();
            $table->uuid('destination_account_id')->nullable();
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('fee_minor')->default(0);
            $table->text('state');
            $table->bigInteger('version')->default(0);
            $table->text('business_reference');
            $table->text('provider_id')->nullable();
            $table->text('provider_reference')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['principal_id', 'kind', 'business_reference'], 'operations_principal_business_unique');
            $table->index('legal_entity_id');
            $table->index('tenant_id');
            $table->index('state');
        });

        DB::statement('ALTER TABLE operations ADD CONSTRAINT operations_amount_check CHECK (amount_minor > 0)');
        DB::statement('ALTER TABLE operations ADD CONSTRAINT operations_fee_check CHECK (fee_minor >= 0)');
        DB::statement('ALTER TABLE operations ADD CONSTRAINT operations_state_check CHECK (state IN (
            \'RECEIVED\',\'REJECTED\',\'RESERVED\',\'SUBMITTING\',\'SUBMITTED\',\'UNKNOWN\',\'SUCCEEDED\',\'FAILED\',\'EXCEPTION\'
        ))');

        // Provider uniqueness only when both provider fields are present.
        DB::statement('CREATE UNIQUE INDEX operations_provider_reference_unique
            ON operations (provider_id, provider_reference)
            WHERE provider_id IS NOT NULL AND provider_reference IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('operations');
    }
};
