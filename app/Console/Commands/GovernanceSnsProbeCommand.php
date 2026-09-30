<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Domain\Governance\Contracts\GovernanceNotificationTransport;
use Illuminate\Console\Command;
use Throwable;

final class GovernanceSnsProbeCommand extends Command
{
    protected $signature = 'governance:sns-probe {--send : Explicitly publish a staging probe} {--email= : Confirmed subscriber to verify} {--reference= : Unique non-sensitive probe reference}';

    protected $description = 'Verify an existing confirmed staging email subscription and publish an explicitly requested SNS probe.';

    public function handle(): int
    {
        if (! $this->option('send')) {
            $this->info('No AWS calls made. Sending requires --send and explicitly enabled staging.');

            return self::SUCCESS;
        }

        if (! app()->environment('staging') || ! config('governance_notifications.staging_probe_enabled')) {
            $this->error('Sending is permitted only in explicitly enabled staging.');

            return self::FAILURE;
        }

        $email = $this->option('email');
        $reference = $this->option('reference');

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ! is_string($reference) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $reference) !== 1
        ) {
            $this->error('Supply a valid --email and a 1-64 character --reference using letters, digits, underscores or hyphens.');

            return self::FAILURE;
        }

        try {
            $transport = app(GovernanceNotificationTransport::class);

            if (! $transport->hasConfirmedEmail($email)) {
                $this->error('No matching confirmed email subscription exists. Nothing sent.');

                return self::FAILURE;
            }

            $messageId = $transport->sendProbe($reference);
            $this->info('SNS accepted the probe. MessageId: '.$messageId);
            $this->info('Verify inbox receipt for reference '.$reference.'. Acceptance alone is not delivery evidence.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('SNS verification or publication failed. Delivery remains unverified.');

            return self::FAILURE;
        }
    }
}
