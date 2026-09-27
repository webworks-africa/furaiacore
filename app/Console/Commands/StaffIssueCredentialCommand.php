<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Staff\Services\IssueStaffCredential;
use Illuminate\Console\Command;

final class StaffIssueCredentialCommand extends Command
{
    protected $signature = 'furaia:staff-issue-credential
        {--staff= : Staff user UUID}
        {--label= : Credential label}
        {--ttl-hours= : Lifetime in hours}';

    protected $description = 'Issue a synthetic staff credential. Staff auth must be enabled.';

    public function handle(IssueStaffCredential $service): int
    {
        if (! (bool) config('staff_auth.enabled', false)) {
            $this->error('Staff auth is disabled. Set STAFF_AUTH_ENABLED=true in an isolated environment.');

            return self::FAILURE;
        }

        $staffId = (string) $this->option('staff');
        $label = (string) ($this->option('label') ?: 'staff-credential');
        $ttl = $this->option('ttl-hours') !== null
            ? (int) $this->option('ttl-hours')
            : (int) config('staff_auth.default_ttl_hours', 8);

        if ($staffId === '') {
            $this->error('--staff is required.');

            return self::FAILURE;
        }

        $max = (int) config('staff_auth.max_ttl_hours', 24);
        if ($ttl <= 0 || $ttl > $max) {
            $this->error("--ttl-hours must be between 1 and {$max}.");

            return self::FAILURE;
        }

        $result = $service->issue($staffId, $label, $ttl);

        $this->warn('Credential shown once.');
        $this->line($result['token']);
        $this->line('Expires at: '.$result['expires_at']);

        return self::SUCCESS;
    }
}
