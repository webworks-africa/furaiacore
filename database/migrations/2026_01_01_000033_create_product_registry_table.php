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
        Schema::create('product_registry', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('code');
            $table->text('label');
            $table->uuid('legal_entity_id');
            $table->char('currency', 3);
            $table->text('account_class');
            $table->char('normal_side', 6);
            $table->boolean('spendable')->default(false);
            $table->boolean('allows_negative')->default(false);
            $table->text('status')->default('ACTIVE');
            $table->timestampTz('effective_from')->useCurrent();
            $table->timestampTz('effective_to')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['code', 'legal_entity_id', 'currency'], 'product_registry_unique_code_scope');
            $table->index(['legal_entity_id', 'currency', 'status']);
        });

        DB::statement("ALTER TABLE product_registry ADD CONSTRAINT product_registry_class_check CHECK (account_class IN ('ASSET','LIABILITY','REVENUE','EXPENSE','EQUITY'))");
        DB::statement("ALTER TABLE product_registry ADD CONSTRAINT product_registry_side_check CHECK (normal_side IN ('DEBIT','CREDIT'))");
        DB::statement("ALTER TABLE product_registry ADD CONSTRAINT product_registry_status_check CHECK (status IN ('ACTIVE','SUSPENDED','RETIRED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('product_registry');
    }
};
