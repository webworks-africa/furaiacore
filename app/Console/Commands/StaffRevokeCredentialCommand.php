<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Staff\Models\StaffCredential;
use Illuminate\Console\Command;

final class StaffRevokeCredentialCommand extends Command
{
    protected $signature = 'furaia:staff-revoke-credential {--token= : Plaintext credential to revoke}';

    protected $description = 'Revoke a staff credential by its plaintext value.';

    public function handle(): int
    {
        $plaintext = (string) $this->option('token');

        if ($plaintext === '') {
            $this->error('--token is required.');

            return self::FAILURE;
        }

        $updated = StaffCredential::query()
            ->where('token_hash', hash('sha256', $plaintext))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $this->info($updated > 0 ? 'Credential revoked.' : 'No active credential matched.');

        return self::SUCCESS;
    }
}
