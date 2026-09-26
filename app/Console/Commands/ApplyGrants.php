<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ApplyGrants extends Command
{
    protected $signature = 'furaia:apply-grants {--file=database/grants/furaia_app.sql}';

    protected $description = 'Apply runtime role grants after migrations.';

    public function handle(): int
    {
        $path = base_path((string) $this->option('file'));

        if (! is_file($path)) {
            $this->error("Grants file not found: {$path}");

            return self::FAILURE;
        }

        $sql = (string) file_get_contents($path);

        DB::connection('pgsql')
            ->getPdo()
            ->exec($sql);

        $this->info("Grants applied from {$path}");

        return self::SUCCESS;
    }
}
