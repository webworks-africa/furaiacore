<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\Signals;
use Infrastructure\Governance\GovernanceRefresher;
use Throwable;

/**
 * Runs the governance money-writes refresher as a long-lived process.
 *
 * This is not a scheduled command. It is a supervised process: the
 * supervisor (ECS, systemd, or a local terminal) starts it, it runs
 * until it receives SIGTERM, and the supervisor restarts it on exit.
 * That is what keeps the AppConfig session token alive across refresh
 * cycles; a scheduled command would lose the token every run.
 *
 * Only one instance is the active publisher. Multiple instances may
 * be started; the store's lease ensures only one of them publishes at
 * a time. The others are standbys waiting to acquire the lease.
 *
 * Signal handling
 * ---------------
 * Laravel's Signals::whenAvailable() runs the given callback only if
 * pcntl is loaded and signal handling is available. On Linux in ECS
 * it is, so SIGTERM and SIGINT set the stop flag and the refresher
 * exits gracefully after the current cycle. On Windows and anywhere
 * pcntl is absent, whenAvailable() does nothing, no trap is
 * installed, and the process relies on the supervisor to terminate
 * it; the lease TTL handles takeover.
 *
 * --once
 * ------
 * With --once, the command runs one refresh cycle and exits. The
 * lease is still acquired and released, so the atomic publication and
 * lease semantics are exercised even in --once mode.
 *
 * Exit codes:
 *   0  graceful shutdown or --once published
 *   1  configuration, lease, refresh or publication failed
 */
final class GovernanceRefreshFlagCommand extends Command
{
    protected $signature = 'governance:refresh-flag {--once : Run one refresh cycle and exit}';

    protected $description = 'Run the governance money-writes flag refresher.';

    private bool $stopRequested = false;

    public function handle(GovernanceRefresher $refresher): int
    {
        $this->stopRequested = false;
        $once = (bool) $this->option('once');

        if (! $once) {
            Signals::whenAvailable(function (): void {
                $this->trap([SIGTERM, SIGINT], function (): void {
                    $this->stopRequested = true;
                    $this->info('Stop signal received; shutting down after the current cycle.');
                });
            });
        }

        $this->info('Governance refresher starting.');

        try {
            if ($once) {
                $refresher->runOnce();
            } else {
                $refresher->run(shouldStop: fn (): bool => $this->stopRequested);
            }
        } catch (Throwable $e) {
            $this->error('Governance refresher exited with an exception: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Governance refresher stopped.');

        return self::SUCCESS;
    }
}
