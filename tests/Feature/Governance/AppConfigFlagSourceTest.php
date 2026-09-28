<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\AppConfigClient;
use Domain\Governance\DTO\AppConfigValue;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Domain\Governance\Services\DefaultMoneyWritesGate;
use Domain\Governance\Sources\AppConfigFlagSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tests for the AppConfig-backed FlagSource.
 *
 * These tests use a fake AppConfigClient and make no AWS calls. The
 * fake also records the sequence of session tokens it was handed and
 * lets the test control the timestamp it reports, so the tests can
 * assert the source passes back the token the client returned on the
 * previous call and that it uses the fetchedAt the client reports,
 * without depending on wall-clock advance.
 *
 * The three cases that matter most, called out here because they are
 * easy to get wrong:
 *
 *   - An empty payload after a validated value advances freshness and
 *     keeps the value. Otherwise an unchanged flag goes stale and
 *     money writes stay disabled.
 *
 *   - An empty payload with no validated value keeps the snapshot
 *     unavailable and does not throw. The upstream is reachable; the
 *     gate is the layer that fails closed.
 *
 *   - Any thrown error from the client leaves the cached value and
 *     freshness untouched and propagates the exception.
 */
final class AppConfigFlagSourceTest extends TestCase
{
    use RefreshDatabase;

    private string $application = 'furaia';

    private string $environment = 'staging';

    private string $profile = 'monetary-flags';

    private string $key = 'furaia.money_writes_enabled';

    private function makeSource(AppConfigClient $client): AppConfigFlagSource
    {
        return new AppConfigFlagSource(
            client: $client,
            application: $this->application,
            environment: $this->environment,
            profile: $this->profile,
            key: $this->key,
        );
    }

    public function test_initial_snapshot_is_unavailable(): void
    {
        $client = new FakeAppConfigClient;
        $source = $this->makeSource($client);

        $snapshot = $source->snapshot();

        $this->assertFalse($snapshot->available);
        $this->assertFalse($snapshot->isWithinMaxAge(new \DateTimeImmutable('now'), 90));
        $this->assertSame($this->key, $snapshot->key);
        $this->assertSame(0, $snapshot->refreshedAt->getTimestamp());
    }

    public function test_refresh_with_non_empty_payload_sets_value_and_freshness(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(true, $t1);

        $source = $this->makeSource($client);
        $snapshot = $source->refresh();

        $this->assertTrue($snapshot->available);
        $this->assertTrue($snapshot->value);
        $this->assertSame($this->key, $snapshot->key);
        $this->assertSame($t1->getTimestamp(), $snapshot->refreshedAt->getTimestamp());

        // snapshot() returns the same object without calling the client.
        $this->assertSame($snapshot, $source->snapshot());
    }

    public function test_refresh_with_non_empty_payload_false_value(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(false, $t1);

        $source = $this->makeSource($client);
        $snapshot = $source->refresh();

        $this->assertTrue($snapshot->available);
        $this->assertFalse($snapshot->value);
    }

    public function test_refresh_with_empty_payload_after_validated_value_advances_freshness(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $t2 = new \DateTimeImmutable('2026-01-01T10:00:30+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(true, $t1);

        $source = $this->makeSource($client);
        $first = $source->refresh();
        $this->assertTrue($first->available);
        $this->assertTrue($first->value);
        $this->assertSame($t1->getTimestamp(), $first->refreshedAt->getTimestamp());

        // Second call returns an empty payload: the upstream
        // configuration has not changed. The fake reports the moment
        // of this successful validation.
        $client->setSessionToken('tok-2');
        $client->willReturnUnchanged(true, $t2);

        $second = $source->refresh();

        $this->assertTrue($second->available);
        $this->assertTrue($second->value);
        $this->assertSame(
            $t2->getTimestamp(),
            $second->refreshedAt->getTimestamp(),
            'refreshedAt must advance to the fetchedAt of a successful empty-payload validation.',
        );
    }

    public function test_refresh_with_empty_payload_when_unvalidated_stays_unavailable(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnUnchanged(false, $t1);

        $source = $this->makeSource($client);
        $snapshot = $source->refresh();

        $this->assertFalse($snapshot->available);
        $this->assertSame(0, $snapshot->refreshedAt->getTimestamp());
    }

    public function test_refresh_empty_payload_when_validated_false_also_advances_freshness(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $t2 = new \DateTimeImmutable('2026-01-01T10:00:30+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(false, $t1);

        $source = $this->makeSource($client);
        $first = $source->refresh();
        $this->assertTrue($first->available);
        $this->assertFalse($first->value);

        $client->setSessionToken('tok-2');
        $client->willReturnUnchanged(false, $t2);

        $second = $source->refresh();

        $this->assertTrue($second->available);
        $this->assertFalse($second->value);
        $this->assertSame(
            $t2->getTimestamp(),
            $second->refreshedAt->getTimestamp(),
            'Freshness advance must not depend on the value being true.',
        );
    }

    public function test_refresh_with_upstream_failure_leaves_state_unchanged(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(true, $t1);

        $source = $this->makeSource($client);
        $first = $source->refresh();

        $client->willThrow();

        try {
            $source->refresh();
            $this->fail('Expected MoneyWritesGateUnavailableException was not thrown.');
        } catch (MoneyWritesGateUnavailableException) {
            // expected
        }

        $after = $source->snapshot();

        $this->assertTrue($after->available);
        $this->assertTrue($after->value);
        $this->assertSame(
            $first->refreshedAt->getTimestamp(),
            $after->refreshedAt->getTimestamp(),
            'refreshedAt must not advance when the refresh failed.',
        );
    }

    public function test_refresh_with_upstream_failure_on_first_call_stays_unavailable(): void
    {
        $client = new FakeAppConfigClient;
        $client->willThrow();

        $source = $this->makeSource($client);

        try {
            $source->refresh();
            $this->fail('Expected MoneyWritesGateUnavailableException was not thrown.');
        } catch (MoneyWritesGateUnavailableException) {
            // expected
        }

        $this->assertFalse($source->snapshot()->available);
    }

    public function test_client_is_called_exactly_once_per_refresh(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(true, $t1);

        $source = $this->makeSource($client);

        $source->refresh();
        $source->refresh();
        $source->refresh();

        $this->assertSame(3, $client->fetchCount);
    }

    public function test_source_reads_the_clients_current_token_on_each_call(): void
    {
        $t1 = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $t2 = new \DateTimeImmutable('2026-01-01T10:00:30+00:00');

        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(true, $t1);

        $source = $this->makeSource($client);
        $source->refresh();

        $this->assertSame(['tok-1'], $client->tokensReceived);

        // The client rotates its token. The source must pass the new
        // token back on the next call, not the one it saw first.
        $client->setSessionToken('tok-2');
        $client->willReturnChanged(false, $t2);
        $source->refresh();

        $this->assertSame(['tok-1', 'tok-2'], $client->tokensReceived);
    }

    public function test_gate_with_appconfig_source_denies_when_no_fresh_snapshot_exists(): void
    {
        $client = new FakeAppConfigClient;
        $client->willThrow();

        $source = $this->makeSource($client);

        $gate = new DefaultMoneyWritesGate(
            source: $source,
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_gate_with_appconfig_source_allows_when_snapshot_is_fresh_and_true(): void
    {
        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(true, new \DateTimeImmutable('now'));

        $source = $this->makeSource($client);

        $gate = new DefaultMoneyWritesGate(
            source: $source,
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertTrue($decision->allowed);
    }

    public function test_gate_with_appconfig_source_denies_when_snapshot_is_fresh_and_false(): void
    {
        $client = new FakeAppConfigClient;
        $client->setSessionToken('tok-1');
        $client->willReturnChanged(false, new \DateTimeImmutable('now'));

        $source = $this->makeSource($client);

        $gate = new DefaultMoneyWritesGate(
            source: $source,
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();

        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
    }
}

/**
 * In-memory AppConfigClient for tests. Records how many times fetch()
 * was called and the sequence of tokens it was handed, and lets the
 * test control the timestamp it reports. No AWS calls are made.
 */
final class FakeAppConfigClient implements AppConfigClient
{
    public int $fetchCount = 0;

    /** @var list<string|null> */
    public array $tokensReceived = [];

    private bool $shouldThrow = false;

    private ?AppConfigValue $next = null;

    private ?string $token = null;

    public function fetch(
        string $application,
        string $environment,
        string $profile,
        string $key,
        ?string $sessionToken,
    ): AppConfigValue {
        $this->fetchCount++;
        $this->tokensReceived[] = $sessionToken;

        if ($this->shouldThrow) {
            throw new MoneyWritesGateUnavailableException;
        }

        if ($this->next === null) {
            // No canned response: behave like an unavailable client.
            throw new MoneyWritesGateUnavailableException;
        }

        return $this->next;
    }

    public function sessionToken(): ?string
    {
        return $this->token;
    }

    public function nextPollSeconds(): int
    {
        return 30;
    }

    public function setSessionToken(string $token): void
    {
        $this->token = $token;
    }

    public function willReturnChanged(bool $value, \DateTimeImmutable $fetchedAt): void
    {
        $this->shouldThrow = false;
        $this->next = AppConfigValue::changed($value, $fetchedAt);
    }

    public function willReturnUnchanged(bool $currentValue, \DateTimeImmutable $fetchedAt): void
    {
        $this->shouldThrow = false;
        $this->next = AppConfigValue::unchanged($currentValue, $fetchedAt);
    }

    public function willThrow(): void
    {
        $this->shouldThrow = true;
        $this->next = null;
    }
}
