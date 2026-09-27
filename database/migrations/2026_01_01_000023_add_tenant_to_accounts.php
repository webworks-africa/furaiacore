<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE accounts ADD COLUMN tenant_id uuid NULL');

        // Backfill from customers where owner_kind = CUSTOMER.
        DB::statement('
            UPDATE accounts a
               SET tenant_id = c.tenant_id
              FROM customers c
             WHERE a.owner_kind = \'CUSTOMER\'
               AND c.id = a.owner_id
        ');

        // Accounts without an owner: leave null. Operational accounts are
        // tenant-scoped only after G01/G02. The application must handle null.
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE accounts DROP COLUMN tenant_id');
    }
};
