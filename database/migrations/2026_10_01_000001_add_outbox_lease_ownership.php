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
        Schema::table('outbox', function (Blueprint $table): void {
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->index(['status', 'lease_expires_at'], 'outbox_lease_expiry_index');
        });
        // Both-null LEASED rows are retained for recovery from the old worker.
        DB::statement(<<<'SQL'
            ALTER TABLE outbox ADD CONSTRAINT outbox_lease_pair_check CHECK (
                (lease_token IS NULL AND lease_expires_at IS NULL)
                OR (status = 'LEASED' AND lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE outbox DROP CONSTRAINT outbox_lease_pair_check');
        Schema::table('outbox', function (Blueprint $table): void {
            $table->dropIndex('outbox_lease_expiry_index');
            $table->dropColumn(['lease_token', 'lease_expires_at']);
        });
    }
};
