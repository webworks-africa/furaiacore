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
        Schema::create('accounts', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('legal_entity_id');
            $table->char('currency', 3);
            $table->text('code');
            $table->text('owner_kind');
            $table->uuid('owner_id')->nullable();
            $table->text('class');
            $table->char('normal_side', 6);
            $table->boolean('spendable')->default(false);
            $table->boolean('allows_negative')->default(false);
            $table->text('state')->default('OPEN');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['legal_entity_id', 'currency', 'owner_kind', 'owner_id', 'code'], 'accounts_unique_owner_code');
            $table->index('legal_entity_id');
            $table->index('currency');
        });

        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_class_check CHECK (class IN ('ASSET','LIABILITY','REVENUE','EXPENSE','EQUITY'))");
        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_side_check CHECK (normal_side IN ('DEBIT','CREDIT'))");
        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_owner_kind_check CHECK (owner_kind IN ('CUSTOMER','BUSINESS','MERCHANT','SETTLEMENT','OPERATIONAL','SUSPENSE'))");
        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_state_check CHECK (state IN ('OPEN','FROZEN','CLOSED'))");
        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_class_side_check CHECK (
            (class IN ('ASSET','EXPENSE') AND normal_side = 'DEBIT')
            OR (class IN ('LIABILITY','REVENUE','EQUITY') AND normal_side = 'CREDIT')
        )");
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_spendable_check CHECK (NOT spendable OR (class = \'LIABILITY\' AND NOT allows_negative))');
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_legal_entity_fk FOREIGN KEY (legal_entity_id) REFERENCES legal_entities(id)');
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_currency_fk FOREIGN KEY (currency) REFERENCES currencies(code)');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
