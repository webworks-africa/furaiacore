<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use DateTimeImmutable;
use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\DTO\FlagSnapshot;
use Illuminate\Testing\PendingCommand;
use Infrastructure\Governance\GovernanceRefresher;
use RuntimeException;
use Tests\TestCase;

final class GovernanceRefreshOnceTest extends TestCase
{
    private function checkOnce(string $outcome, bool $value = true): void
    {
        $source = $this->createMock(FlagSource::class);
        $store = $this->createMock(FlagSnapshotStore::class);
        $snapshot = new FlagSnapshot('furaia.money_writes_enabled', $value, new DateTimeImmutable('now'), true);
        $token = null;
        $store->expects($this->once())->method('acquireLease')->willReturnCallback(
            function (string $candidate, int $ttl) use (&$token, $outcome): bool {
                $this->assertSame(90, $ttl);
                $this->assertNotSame('', $candidate);
                $token = $candidate;

                return $outcome !== 'busy';
            }
        );
        $store->expects($outcome === 'busy' ? $this->never() : $this->once())
            ->method('renewLease')->willReturnCallback(
                function (string $candidate, int $ttl) use (&$token, $outcome): bool {
                    $this->assertSame($token, $candidate);
                    $this->assertSame(90, $ttl);

                    return $outcome !== 'lost';
                }
            );
        $source->expects($this->never())->method('snapshot');
        $source->expects($this->never())->method('nextPollSeconds');
        $refresh = $source->expects(in_array($outcome, ['busy', 'lost'], true) ? $this->never() : $this->once())
            ->method('refresh');
        if ($outcome === 'throws') {
            $refresh->willThrowException(new RuntimeException('Upstream failed.'));
        } else {
            $refresh->willReturn($outcome === 'unavailable' ? FlagSnapshot::unavailable($snapshot->key) : $snapshot);
        }
        $store->expects(in_array($outcome, ['success', 'rejected'], true) ? $this->once() : $this->never())
            ->method('put')->willReturnCallback(
                function (FlagSnapshot $published, string $candidate) use (&$token, $snapshot, $outcome): bool {
                    $this->assertSame($snapshot, $published);
                    $this->assertSame($token, $candidate);

                    return $outcome === 'success';
                }
            );
        $store->expects($outcome === 'busy' ? $this->never() : $this->once())
            ->method('releaseLease')->willReturnCallback(function (string $candidate) use (&$token): void {
                $this->assertSame($token, $candidate);
            });
        $refresher = new GovernanceRefresher(
            source: $source, store: $store, leaseTtlSeconds: 90,
            reacquireBackoffSeconds: 1, minPollSeconds: 30,
            freshnessBoundSeconds: 90, clockSkewToleranceSeconds: 5,
            sleeper: static function (int $seconds): void {
                throw new RuntimeException('Single refresh must never sleep.');
            },
        );
        $this->app->instance(GovernanceRefresher::class, $refresher);
        $command = $this->artisan('governance:refresh-flag', ['--once' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertExitCode($outcome === 'success' ? 0 : 1);
    }

    public function test_once_publishes_exactly_one_enabled_snapshot_and_releases_same_lease(): void
    {
        $this->checkOnce('success');
    }

    public function test_once_publishes_disabled_snapshot_successfully(): void
    {
        $this->checkOnce('success', false);
    }

    public function test_busy_lease_fails_without_refresh_wait_or_release(): void
    {
        $this->checkOnce('busy');
    }

    public function test_lease_loss_before_refresh_fails_and_releases_only_own_token(): void
    {
        $this->checkOnce('lost');
    }

    public function test_upstream_exception_fails_and_releases_lease(): void
    {
        $this->checkOnce('throws');
    }

    public function test_unavailable_snapshot_is_not_published(): void
    {
        $this->checkOnce('unavailable');
    }

    public function test_rejected_publication_fails_without_reacquiring(): void
    {
        $this->checkOnce('rejected');
    }

    public function test_invalid_configuration_fails_before_lease_or_upstream_calls(): void
    {
        $source = $this->createMock(FlagSource::class);
        $store = $this->createMock(FlagSnapshotStore::class);
        $source->expects($this->never())->method('refresh');
        $store->expects($this->never())->method('acquireLease');
        $this->app->instance(GovernanceRefresher::class, new GovernanceRefresher(
            source: $source, store: $store, leaseTtlSeconds: 0,
            reacquireBackoffSeconds: 1, minPollSeconds: 30,
            freshnessBoundSeconds: 90, clockSkewToleranceSeconds: 5,
        ));
        $command = $this->artisan('governance:refresh-flag', ['--once' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertExitCode(1);
    }
}
