<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE accounts ADD COLUMN product_code text NULL');
        DB::statement("CREATE UNIQUE INDEX accounts_unique_product_per_customer ON accounts (tenant_id, owner_id, product_code) WHERE owner_kind = 'CUSTOMER' AND product_code IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS accounts_unique_product_per_customer');
        DB::statement('ALTER TABLE accounts DROP COLUMN product_code');
    }
};
