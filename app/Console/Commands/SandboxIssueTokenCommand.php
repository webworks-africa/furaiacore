<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Identity\Services\IssueSandboxToken;
use Illuminate\Console\Command;

final class SandboxIssueTokenCommand extends Command
{
    protected $signature = 'furaia:sandbox-issue-token
        {--subject-kind=CUSTOMER : CUSTOMER or STAFF}
        {--subject-id= : UUID of the customer or staff user}
        {--tenant-id= : Tenant UUID}
        {--label= : Free-form label, e.g. "Alice dev token"}
        {--ttl-hours= : Token lifetime in hours}
        {--issued-by= : Optional operator id}';

    protected $description = 'Issue a sandbox authentication token. Sandbox auth must be enabled.';

    public function handle(IssueSandboxToken $service): int
    {
        if (! (bool) config('sandbox.enabled', false)) {
            $this->error('Sandbox auth is disabled. Set SANDBOX_AUTH_ENABLED=true in an isolated environment.');

            return self::FAILURE;
        }

        $subjectKind = (string) $this->option('subject-kind');
        $subjectId = (string) $this->option('subject-id');
        $tenantId = (string) $this->option('tenant-id');
        $label = (string) ($this->option('label') ?: 'sandbox-token');
        $ttl = $this->option('ttl-hours') !== null ? (int) $this->option('ttl-hours') : null;
        $issuedBy = $this->option('issued-by') !== null ? (string) $this->option('issued-by') : null;

        if ($subjectId === '' || $tenantId === '') {
            $this->error('--subject-id and --tenant-id are required.');

            return self::FAILURE;
        }

        try {
            $result = $service->issue(
                subjectKind: $subjectKind,
                subjectId: $subjectId,
                tenantId: $tenantId,
                label: $label,
                ttlHours: $ttl,
                issuedBy: $issuedBy,
            );
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->warn('Token shown once. Store it now. It cannot be retrieved later.');
        $this->newLine();
        $this->line($result['token']);
        $this->newLine();
        $this->line('Expires at: '.$result['expires_at']);

        return self::SUCCESS;
    }
}
