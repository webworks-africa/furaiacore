<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Identity\Models\SandboxToken;
use Illuminate\Console\Command;

final class SandboxRevokeTokenCommand extends Command
{
    protected $signature = 'furaia:sandbox-revoke-token {--token= : The plaintext token to revoke}';

    protected $description = 'Revoke a sandbox token by its plaintext value.';

    public function handle(): int
    {
        $plaintext = (string) $this->option('token');

        if ($plaintext === '') {
            $this->error('--token is required.');

            return self::FAILURE;
        }

        $hash = hash('sha256', $plaintext);

        $updated = SandboxToken::query()
            ->where('token_hash', $hash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        if ($updated === 0) {
            $this->warn('No active token matched.');

            return self::SUCCESS;
        }

        $this->info('Token revoked.');

        return self::SUCCESS;
    }
}
