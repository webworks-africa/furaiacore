<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE external_observations ADD COLUMN run_id uuid NULL');
        DB::statement('CREATE INDEX external_observations_run_id_idx ON external_observations (run_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS external_observations_run_id_idx');
        DB::statement('ALTER TABLE external_observations DROP COLUMN run_id');
    }
};
