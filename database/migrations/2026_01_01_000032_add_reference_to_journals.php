<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE journals ADD COLUMN reference_kind text NULL');
        DB::statement('ALTER TABLE journals ADD COLUMN reference_id uuid NULL');
        DB::statement('CREATE INDEX journals_reference_idx ON journals (reference_kind, reference_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS journals_reference_idx');
        DB::statement('ALTER TABLE journals DROP COLUMN reference_id');
        DB::statement('ALTER TABLE journals DROP COLUMN reference_kind');
    }
};
