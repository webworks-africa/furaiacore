<?php

declare(strict_types=1);

namespace Infrastructure\Governance;

use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Long-lived refresher for the governance money-writes flag.
 *
 * Lease token
 * -----------
 * The refresher generates a fresh lease token every time it acquires
 * the lease, including the initial acquisition and every
 * reacquisition after a loss. The token identifies a specific
 * holding period, not a process. The atomic publication guard is
 * strict: a refresher whose previous holding period ended cannot
 * publish with the token from that period, even if it has since
 * reacquired the lease under a new token.
 *
 * acquireLeaseWithRetry returns the token it acquired, or null if the
 * stop signal was observed before a lease could be taken. Callers use
 * the returned token directly; the null check on the return value is
 * meaningful because the method can genuinely return null.
 *
 * Responsibilities
 * ----------------
 *   1. Acquire the publication lease with a fresh token, and refuse
 *      to start if the lease TTL is not longer than the worst-case
 *      refresh duration, or if the configured minimum poll interval
 *      is not positive.
 *   2. Call the upstream AppConfig source on the advised interval.
 *   3. Renew the lease before upstream calls and between sleep chunks.
 *      The synchronous upstream call is bounded by configured timeouts;
 *      publication checks lease ownership atomically after it returns.
 *   4. Publish the snapshot atomically, guarded by the current lease
 *      token. A rejection means the holding period ended; generate a
 *      new token, reacquire, and continue. A token from a previous
 *      holding period is never used for a second publication.
 *   5. Do not publish a snapshot that is not available. Leave the
 *      previous validated snapshot in place and let it age out
 *      under the reader's freshness rule.
 *   6. On AppConfig advising an interval that cannot maintain the
 *      freshness bound: emit a critical alert, sleep the advised
 *      interval, let the snapshot age out.
 *
 * Loop bounds
 * -----------
 * Every path through the main loop ends in a sleep, and
 * minPollSeconds is validated to be at least 1. The reacquire loop
 * also sleeps between attempts (via the injected sleeper) and checks
 * shouldStop() at the top of every iteration.
 */
final class GovernanceRefresher
{
    private ?string $leaseToken = null;

    /**
     * @var callable(int): void
     */
    private $sleeper;

    /**
     * @param  callable(int): void|null  $sleeper
     */
    public function __construct(
        private readonly FlagSource $source,
        private readonly FlagSnapshotStore $store,
        private readonly int $leaseTtlSeconds,
        private readonly int $reacquireBackoffSeconds,
        private readonly int $minPollSeconds,
        private readonly int $freshnessBoundSeconds,
        private readonly int $clockSkewToleranceSeconds,
        private readonly int $refreshTimeoutSeconds = 10,
        private readonly int $connectTimeoutSeconds = 3,
        private readonly int $maxAttempts = 1,
        private readonly int $leaseSafetyMarginSeconds = 10,
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @param  callable(): bool  $shouldStop  Return true to end the loop.
     */
    public function run(callable $shouldStop): void
    {
        $this->validateConfigurationAtStartup();

        $initialToken = $this->acquireLeaseWithRetry($shouldStop);

        if ($initialToken === null) {
            return;
        }

        $this->log('governance.refresher.started', [
            'lease_token' => $initialToken,
            'lease_ttl_seconds' => $this->leaseTtlSeconds,
            'maximum_total_refresh_seconds' => $this->maximumTotalRefreshSeconds(),
        ]);

        try {
            $this->mainLoop($shouldStop);
        } finally {
            if ($this->leaseToken !== null) {
                $this->store->releaseLease($this->leaseToken);
            }

            $this->log('governance.refresher.stopped', [
                'lease_token' => $this->leaseToken,
            ]);
        }
    }

    /**
     * Attempt one refresh without waiting for a lease or polling interval.
     * A successful return means the guarded publication succeeded.
     */
    public function runOnce(): void
    {
        $this->validateConfigurationAtStartup();
        $token = Uuid::v7()->toRfc4122();

        if (! $this->store->acquireLease($token, $this->leaseTtlSeconds)) {
            throw new \RuntimeException('Governance publication lease is unavailable.');
        }

        try {
            if (! $this->store->renewLease($token, $this->leaseTtlSeconds)) {
                throw new \RuntimeException('Governance publication lease was lost before refresh.');
            }

            $snapshot = $this->source->refresh();

            if (! $snapshot->available) {
                throw new \RuntimeException('Governance refresh returned unavailable data.');
            }

            $this->warnIfTimestampIsInTheFuture($snapshot);

            if (! $this->store->put($snapshot, $token)) {
                throw new \RuntimeException('Governance snapshot publication was rejected.');
            }

            $this->log('governance.refresher.published', [
                'value' => $snapshot->value,
                'available' => $snapshot->available,
                'refreshed_at' => $snapshot->refreshedAt->format(DATE_ATOM),
            ]);
        } finally {
            $this->store->releaseLease($token);
        }
    }

    private function validateConfigurationAtStartup(): void
    {
        if ($this->freshnessBoundSeconds <= 0) {
            throw new \RuntimeException(
                'governance.appconfig.max_snapshot_age_seconds must be greater than 0.'
            );
        }

        if ($this->leaseTtlSeconds <= 0) {
            throw new \RuntimeException(
                'governance.refresher.lease_ttl_seconds must be greater than 0.'
            );
        }

        if ($this->refreshTimeoutSeconds <= 0) {
            throw new \RuntimeException(
                'governance.appconfig.refresh_timeout_seconds must be a positive integer.'
            );
        }

        if ($this->connectTimeoutSeconds <= 0) {
            throw new \RuntimeException(
                'governance.appconfig.connect_timeout_seconds must be a positive integer.'
            );
        }

        if ($this->maxAttempts < 1) {
            throw new \RuntimeException(
                'governance.appconfig.max_attempts must be at least 1.'
            );
        }

        if ($this->leaseSafetyMarginSeconds <= 0) {
            throw new \RuntimeException(
                'governance.refresher.lease_safety_margin_seconds must be a positive integer.'
            );
        }

        if ($this->minPollSeconds < 1) {
            throw new \RuntimeException(
                'governance.appconfig.min_poll_seconds must be at least 1. '
                .'A zero or negative value would allow the refresher to loop without sleeping.'
            );
        }

        $maximum = $this->maximumTotalRefreshSeconds();

        if ($this->leaseTtlSeconds <= $maximum + $this->leaseSafetyMarginSeconds) {
            throw new \RuntimeException(sprintf(
                'governance.refresher.lease_ttl_seconds (%d) must exceed the maximum total '
                .'refresh duration (%d) plus the safety margin (%d). Adjust the lease TTL, '
                .'the AppConfig timeouts, or the retry limit so the invariant holds.',
                $this->leaseTtlSeconds,
                $maximum,
                $this->leaseSafetyMarginSeconds,
            ));
        }
    }

    private function maximumTotalRefreshSeconds(): int
    {
        $perLogicalCall = $this->maxAttempts * ($this->refreshTimeoutSeconds + $this->connectTimeoutSeconds);

        $firstPair = 2 * $perLogicalCall;
        $retryPair = 2 * $perLogicalCall;

        return $firstPair + $retryPair;
    }

    /**
     * Acquire the lease, generating a fresh token on each attempt.
     *
     * Returns the acquired token on success, or null if the stop
     * signal was observed before a lease could be taken. On success,
     * the token is also stored in $this->leaseToken.
     *
     * @param  callable(): bool  $shouldStop
     */
    private function acquireLeaseWithRetry(callable $shouldStop): ?string
    {
        while (! $shouldStop()) {
            $candidate = Uuid::v7()->toRfc4122();

            if ($this->store->acquireLease($candidate, $this->leaseTtlSeconds)) {
                $this->leaseToken = $candidate;

                return $candidate;
            }

            $this->log('governance.refresher.waiting_for_lease', [
                'candidate_token' => $candidate,
            ]);

            ($this->sleeper)($this->reacquireBackoffSeconds);
        }

        return null;
    }

    private function mainLoop(callable $shouldStop): void
    {
        $attempt = 0;

        while (! $shouldStop()) {
            $leaseToken = $this->leaseToken ?? $this->acquireLeaseWithRetry($shouldStop);

            if ($leaseToken === null) {
                return;
            }

            if (! $this->store->renewLease($leaseToken, $this->leaseTtlSeconds)) {
                $this->log('governance.refresher.lease_lost', [
                    'lease_token' => $leaseToken,
                ]);

                if ($this->acquireLeaseWithRetry($shouldStop) === null) {
                    return;
                }

                $attempt = 0;

                continue;
            }

            try {
                $snapshot = $this->source->refresh();
            } catch (MoneyWritesGateUnavailableException $e) {
                $attempt++;

                $this->log('governance.refresher.upstream_failed', [
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                $this->sleepWithLeaseRenewal(
                    seconds: $this->backoffSeconds($attempt),
                    leaseToken: $leaseToken,
                    shouldStop: $shouldStop,
                );

                continue;
            } catch (Throwable $e) {
                $attempt++;

                $this->log('governance.refresher.upstream_threw', [
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                $this->sleepWithLeaseRenewal(
                    seconds: $this->backoffSeconds($attempt),
                    leaseToken: $leaseToken,
                    shouldStop: $shouldStop,
                );

                continue;
            }

            $attempt = 0;

            if (! $snapshot->available) {
                $this->log('governance.refresher.skipped_unavailable', [
                    'refreshed_at' => $snapshot->refreshedAt->format(DATE_ATOM),
                ]);

                $this->sleepWithLeaseRenewal(
                    seconds: $this->nextSleepSeconds(),
                    leaseToken: $leaseToken,
                    shouldStop: $shouldStop,
                );

                continue;
            }

            $this->warnIfTimestampIsInTheFuture($snapshot);

            $published = $this->store->put($snapshot, $leaseToken);

            if (! $published) {
                $this->log('governance.refresher.publish_rejected', [
                    'lease_token' => $leaseToken,
                ]);

                if ($this->acquireLeaseWithRetry($shouldStop) === null) {
                    return;
                }

                continue;
            }

            $this->log('governance.refresher.published', [
                'value' => $snapshot->value,
                'available' => $snapshot->available,
                'refreshed_at' => $snapshot->refreshedAt->format(DATE_ATOM),
            ]);

            $this->sleepWithLeaseRenewal(
                seconds: $this->nextSleepSeconds(),
                leaseToken: $leaseToken,
                shouldStop: $shouldStop,
            );
        }
    }

    private function nextSleepSeconds(): int
    {
        $advised = $this->source->nextPollSeconds();
        $sleep = max($advised, $this->minPollSeconds);

        if ($sleep > $this->freshnessBoundSeconds) {
            $this->critical('governance.refresher.advised_interval_exceeds_freshness', [
                'advised_seconds' => $advised,
                'min_poll_seconds' => $this->minPollSeconds,
                'freshness_bound_seconds' => $this->freshnessBoundSeconds,
                'sleep_seconds' => $sleep,
            ]);
        }

        return $sleep;
    }

    private function backoffSeconds(int $attempt): int
    {
        $exponent = min($attempt, 6);

        return min(2 ** $exponent, 60);
    }

    private function sleepWithLeaseRenewal(
        int $seconds,
        string $leaseToken,
        callable $shouldStop,
    ): void {
        $slice = max(1, intdiv($this->leaseTtlSeconds, 3));
        $remaining = $seconds;

        while ($remaining > 0 && ! $shouldStop()) {
            $chunk = min($slice, $remaining);
            ($this->sleeper)($chunk);
            $remaining -= $chunk;

            if (! $this->store->renewLease($leaseToken, $this->leaseTtlSeconds)) {
                $this->log('governance.refresher.lease_lost_during_sleep', [
                    'lease_token' => $leaseToken,
                ]);

                return;
            }
        }
    }

    private function warnIfTimestampIsInTheFuture(FlagSnapshot $snapshot): void
    {
        $now = new \DateTimeImmutable('now');
        $drift = $snapshot->refreshedAt->getTimestamp() - $now->getTimestamp();

        if ($drift > $this->clockSkewToleranceSeconds) {
            $this->log('governance.refresher.timestamp_in_future', [
                'drift_seconds' => $drift,
                'tolerance_seconds' => $this->clockSkewToleranceSeconds,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(string $event, array $context): void
    {
        Log::info($event, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function critical(string $event, array $context): void
    {
        Log::critical($event, $context);
    }
}
