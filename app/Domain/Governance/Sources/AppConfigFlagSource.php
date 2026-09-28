<?php

declare(strict_types=1);

namespace Domain\Governance\Sources;

use Domain\Governance\Contracts\AppConfigClient;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;

/**
 * Production FlagSource backed by AWS AppConfig, via the AppConfig
 * Data API.
 *
 * Freshness semantics
 * -------------------
 * "refreshedAt" on the returned FlagSnapshot is the moment the value
 * was last *successfully validated* with the authoritative upstream
 * source, not merely the moment a non-empty payload was last received.
 *
 * An authenticated, successful response with an empty configuration
 * payload means the previously fetched configuration is still current.
 * This source treats that as a successful validation: if it already
 * holds a validated value, it retains the value and advances
 * refreshedAt to the time of this response. Without this, an unchanged
 * flag would become stale after max_snapshot_age_seconds despite
 * successful upstream checks, and money writes would remain disabled.
 *
 * If no validated value is held and the upstream returns an empty
 * payload, this source cannot establish whether the flag is true or
 * false. It returns the unavailable snapshot rather than throwing:
 * the upstream is reachable and the session is valid, so the correct
 * outcome is "no fresh snapshot exists," not "upstream is
 * unavailable." The gate is the layer that decides fail-closed when
 * the snapshot is unusable, and DefaultMoneyWritesGate::check() does
 * exactly that.
 *
 * Any thrown error from the client — transport, authentication,
 * malformed response, session that could not be re-established,
 * decode failure — propagates as MoneyWritesGateUnavailableException.
 * On such an error this source does not change its cached value and
 * does not advance refreshedAt.
 *
 * Poll interval
 * -------------
 * nextPollSeconds() returns the interval the upstream most recently
 * advised, or a configured default when no response has been received.
 * The caller must not poll earlier than this. This source does not
 * sleep or poll on its own; it is pulled by the refresher.
 *
 * Scope of this class
 * -------------------
 * This class provides on-demand refresh with an in-object cache only.
 * It does not provide a shared cache across PHP web workers or across
 * ECS tasks, and it does not poll on a timer. In staging and
 * production the shared cache is provided by RedisFlagSnapshotStore
 * and the poll loop by GovernanceRefresher; this class is used inside
 * the refresher. See ADR-007 and ADR-009.
 */
final class AppConfigFlagSource implements FlagSource
{
    private FlagSnapshot $snapshot;

    public function __construct(
        private readonly AppConfigClient $client,
        private readonly string $application,
        private readonly string $environment,
        private readonly string $profile,
        private readonly string $key,
    ) {
        $this->snapshot = FlagSnapshot::unavailable($this->key);
    }

    public function snapshot(): FlagSnapshot
    {
        return $this->snapshot;
    }

    public function refresh(): FlagSnapshot
    {
        $currentToken = $this->client->sessionToken();

        $value = $this->client->fetch(
            application: $this->application,
            environment: $this->environment,
            profile: $this->profile,
            key: $this->key,
            sessionToken: $currentToken,
        );

        if (! $value->changed) {
            // Authenticated success with no new payload. The upstream
            // configuration is unchanged since the last fetch.
            if (! $this->snapshot->available) {
                // No previously validated value. An empty payload
                // cannot tell us whether the flag is true or false.
                // Keep the unavailable snapshot and fail closed at the
                // gate. Do not throw: the upstream is reachable.
                return $this->snapshot;
            }

            // Previously validated value is still current. Advance
            // freshness to the moment of this successful validation.
            $this->snapshot = new FlagSnapshot(
                key: $this->key,
                value: $this->snapshot->value,
                refreshedAt: $value->fetchedAt,
                available: true,
            );

            return $this->snapshot;
        }

        // Non-empty payload. This is a new authoritative value.
        $this->snapshot = new FlagSnapshot(
            key: $this->key,
            value: $value->value,
            refreshedAt: $value->fetchedAt,
            available: true,
        );

        return $this->snapshot;
    }

    public function nextPollSeconds(): int
    {
        return $this->client->nextPollSeconds();
    }
}
