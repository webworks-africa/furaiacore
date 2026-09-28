<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE customers ADD COLUMN idempotency_key text NULL');
        DB::statement('CREATE UNIQUE INDEX customers_tenant_key_unique ON customers (tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS customers_tenant_key_unique');
        DB::statement('ALTER TABLE customers DROP COLUMN idempotency_key');
    }
};
