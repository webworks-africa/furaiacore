<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE reconciliation_exceptions ADD COLUMN version bigint NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE reconciliation_exceptions ADD COLUMN resolved_by uuid NULL');
        DB::statement('ALTER TABLE reconciliation_exceptions ADD COLUMN resolved_by_kind text NULL');
        DB::statement('ALTER TABLE reconciliation_exceptions ADD COLUMN resolution_note text NULL');
        DB::statement('ALTER TABLE reconciliation_exceptions ADD COLUMN evidence_sha256 text NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE reconciliation_exceptions DROP COLUMN evidence_sha256');
        DB::statement('ALTER TABLE reconciliation_exceptions DROP COLUMN resolution_note');
        DB::statement('ALTER TABLE reconciliation_exceptions DROP COLUMN resolved_by_kind');
        DB::statement('ALTER TABLE reconciliation_exceptions DROP COLUMN resolved_by');
        DB::statement('ALTER TABLE reconciliation_exceptions DROP COLUMN version');
    }
};
