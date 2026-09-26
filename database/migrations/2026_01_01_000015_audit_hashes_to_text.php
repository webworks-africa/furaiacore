<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE audit_events ALTER COLUMN hash TYPE text USING encode(hash, \'hex\')');
        DB::statement('ALTER TABLE audit_events ALTER COLUMN previous_hash TYPE text USING encode(previous_hash, \'hex\')');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE audit_events ALTER COLUMN hash TYPE bytea USING decode(hash, \'hex\')');
        DB::statement('ALTER TABLE audit_events ALTER COLUMN previous_hash TYPE bytea USING decode(previous_hash, \'hex\')');
    }
};
