<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use Closure;
use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Models\OutboxEvent;
use Domain\Audit\Services\PostgresOutboxWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class OutboxLeaseRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->runtime(function (): void {});
    }

    /** @param callable(): mixed $callback */
    private function runtime(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback): mixed {
            DB::statement('SET LOCAL ROLE furaia_app');
            try {
                $row = DB::selectOne('SELECT current_user AS role');
                $this->assertNotNull($row);
                $this->assertSame('furaia_app', $row->role);

                return $callback();
            } finally {
                DB::statement('RESET ROLE');
            }
        });
    }

    /** @param array<string, mixed> $attributes */
    private function event(array $attributes = []): OutboxEvent
    {
        return OutboxEvent::query()->create(array_merge([
            'event_id' => Uuid::v7()->toRfc4122(),
            'event_type' => 'test.lease', 'aggregate_kind' => 'operation',
            'aggregate_id' => Uuid::v7()->toRfc4122(), 'aggregate_version' => 1,
            'payload' => ['unchanged' => true], 'status' => 'PENDING',
            'attempts' => 0, 'available_at' => now()->subMinute(),
        ], $attributes));
    }

    /** @param callable(OutboxEvent): void $callback */
    private function worker(callable $callback, int $seconds = 300): PostgresOutboxWorker
    {
        return new PostgresOutboxWorker(new class(Closure::fromCallable($callback)) implements OutboxConsumer
        {
            public function __construct(private readonly Closure $callback) {}

            public function name(): string
            {
                return 'lease-test';
            }

            public function consume(OutboxEvent $event): void
            {
                ($this->callback)($event);
            }
        }, $seconds);
    }

    private function reload(OutboxEvent $event): OutboxEvent
    {
        return OutboxEvent::query()->findOrFail($event->id);
    }

    private function expire(string $id): void
    {
        DB::table('outbox')->where('id', $id)->update([
            'lease_expires_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
    }

    public function test_expired_lease_is_reclaimed_with_new_token_and_incremented_attempt(): void
    {
        $oldToken = Uuid::v7()->toRfc4122();
        $row = $this->event(['status' => 'LEASED', 'attempts' => 1, 'lease_token' => $oldToken,
            'lease_expires_at' => now()->subMinute()]);
        $worker = $this->worker(function (OutboxEvent $event) use ($oldToken): void {
            $this->assertNotNull($event->lease_token);
            $this->assertNotSame($oldToken, $event->lease_token);
            $this->assertSame(2, $event->attempts);
            $this->assertTrue($event->lease_expires_at?->isFuture());
            $this->assertSame(['unchanged' => true], $event->payload);
        });
        $this->assertSame(1, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $row->refresh();
        $this->assertSame('PUBLISHED', $row->status);
        $this->assertNotNull($row->published_at);
        $this->assertNull($row->lease_token);
        $this->assertNull($row->lease_expires_at);
    }

    public function test_legacy_lease_without_metadata_is_recoverable(): void
    {
        $row = $this->event(['status' => 'LEASED', 'attempts' => 1]);
        $worker = $this->worker(function (OutboxEvent $event): void {
            $this->assertNotNull($event->lease_token);
            $this->assertSame(2, $event->attempts);
        });
        $this->assertSame(1, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $this->assertSame('PUBLISHED', $this->reload($row)->status);
    }

    public function test_active_lease_and_future_pending_event_are_not_dispatched(): void
    {
        $token = Uuid::v7()->toRfc4122();
        $active = $this->event(['status' => 'LEASED', 'attempts' => 1,
            'lease_token' => $token, 'lease_expires_at' => now()->addHour()]);
        $pending = $this->event(['available_at' => now()->addHour()]);
        $worker = $this->worker(function (): void {
            $this->fail('Ineligible event dispatched.');
        });
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(10, 3)));
        $this->assertSame($token, $this->reload($active)->lease_token);
        $this->assertSame(1, $this->reload($active)->attempts);
        $this->assertSame(0, $this->reload($pending)->attempts);
    }

    public function test_expired_lease_is_eligible_even_with_future_available_at(): void
    {
        $row = $this->event(['status' => 'LEASED', 'attempts' => 1,
            'available_at' => now()->addHour(), 'lease_token' => Uuid::v7()->toRfc4122(),
            'lease_expires_at' => now()->subMinute()]);
        $worker = $this->worker(function (OutboxEvent $event): void {
            $this->assertSame(2, $event->attempts);
        });
        $this->assertSame(1, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $this->assertSame('PUBLISHED', $this->reload($row)->status);
    }

    public function test_exhausted_expired_and_pending_events_dead_letter_without_consuming(): void
    {
        $expired = $this->event(['status' => 'LEASED', 'attempts' => 3,
            'lease_token' => Uuid::v7()->toRfc4122(), 'lease_expires_at' => now()->subMinute()]);
        $pending = $this->event(['attempts' => 3]);
        $worker = $this->worker(function (): void {
            $this->fail('Exhausted event dispatched.');
        });
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(10, 3)));
        foreach ([$expired, $pending] as $row) {
            $row->refresh();
            $this->assertSame('DEAD_LETTERED', $row->status);
            $this->assertSame(3, $row->attempts);
            $this->assertNull($row->lease_token);
            $this->assertNull($row->lease_expires_at);
        }
    }

    public function test_stale_success_cannot_overwrite_replacement_publication(): void
    {
        $row = $this->event();
        $newPublishedAt = null;
        $worker = $this->worker(function (OutboxEvent $event) use (&$newPublishedAt): void {
            $this->expire($event->id);
            $replacement = $this->worker(function (OutboxEvent $current) use ($event): void {
                $this->assertNotSame($event->lease_token, $current->lease_token);
                $this->assertSame(2, $current->attempts);
            });
            $this->assertSame(1, $replacement->runOnce(1, 3));
            $newPublishedAt = DB::table('outbox')->where('id', $event->id)->value('published_at');
        });
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $this->assertSame('PUBLISHED', $this->reload($row)->status);
        $this->assertSame(2, $this->reload($row)->attempts);
        $this->assertSame($newPublishedAt, DB::table('outbox')->where('id', $row->id)->value('published_at'));
    }

    private function staleFailure(int $initialAttempts, int $maxAttempts): void
    {
        $row = $this->event(['attempts' => $initialAttempts]);
        $worker = $this->worker(function (OutboxEvent $event) use ($maxAttempts): void {
            $this->expire($event->id);
            $replacement = $this->worker(function (OutboxEvent $current): void {
                $this->assertNotNull($current->lease_token);
            });
            $this->assertSame(1, $replacement->runOnce(1, $maxAttempts + 1));
            throw new RuntimeException('Old worker fails after takeover.');
        });
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(1, $maxAttempts)));
        $this->assertSame('PUBLISHED', $this->reload($row)->status);
        $this->assertSame($initialAttempts + 2, $this->reload($row)->attempts);
        $this->assertNull($this->reload($row)->lease_token);
    }

    public function test_stale_failure_cannot_schedule_retry_after_replacement_success(): void
    {
        $this->staleFailure(0, 3);
    }

    public function test_stale_final_attempt_cannot_dead_letter_replacement_success(): void
    {
        $this->staleFailure(1, 2);
    }

    public function test_expired_owner_cannot_acknowledge_even_without_takeover(): void
    {
        $row = $this->event();
        $worker = $this->worker(fn (OutboxEvent $event) => $this->expire($event->id));
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $this->assertSame('LEASED', $this->reload($row)->status);
        $this->assertNull($this->reload($row)->published_at);
        $replacement = $this->worker(function (OutboxEvent $event): void {
            $this->assertSame(2, $event->attempts);
        });
        $this->assertSame(1, $this->runtime(fn () => $replacement->runOnce(1, 3)));
    }

    public function test_later_expired_batch_row_is_not_dispatched_under_old_lease(): void
    {
        $first = $this->event(['available_at' => now()->subMinutes(2)]);
        $second = $this->event();
        $calls = [];
        $worker = $this->worker(function (OutboxEvent $event) use ($second, &$calls): void {
            $calls[] = $event->id;
            $this->expire($second->id);
        });
        $this->assertSame(1, $this->runtime(fn () => $worker->runOnce(2, 3)));
        $this->assertSame([$first->id], $calls);
        $this->assertSame('LEASED', $this->reload($second)->status);
        $replacement = $this->worker(function (OutboxEvent $event) use ($second): void {
            $this->assertSame($second->id, $event->id);
            $this->assertSame(2, $event->attempts);
        });
        $this->assertSame(1, $this->runtime(fn () => $replacement->runOnce(1, 3)));
    }

    public function test_owned_failure_clears_lease_and_preserves_backoff(): void
    {
        $row = $this->event();
        $worker = $this->worker(function (): void {
            throw new RuntimeException('Retry me.');
        });
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $row->refresh();
        $this->assertSame('PENDING', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNull($row->lease_token);
        $this->assertNull($row->lease_expires_at);
        $this->assertTrue($row->available_at->isFuture());
        $this->assertSame(0, $this->runtime(fn () => $worker->runOnce(1, 3)));
    }

    public function test_batch_bound_and_terminal_states_are_preserved(): void
    {
        $published = $this->event(['status' => 'PUBLISHED', 'attempts' => 1, 'published_at' => now()]);
        $dead = $this->event(['status' => 'DEAD_LETTERED', 'attempts' => 3]);
        $this->event();
        $this->event();
        $calls = 0;
        $worker = $this->worker(function () use (&$calls): void {
            $calls++;
        });
        $this->assertSame(1, $this->runtime(fn () => $worker->runOnce(1, 3)));
        $this->assertSame(1, $calls);
        $this->assertSame('PUBLISHED', $this->reload($published)->status);
        $this->assertSame('DEAD_LETTERED', $this->reload($dead)->status);
        $this->assertSame(1, OutboxEvent::query()->where('status', 'PENDING')->count());
    }

    public function test_invalid_bounds_fail_before_claiming(): void
    {
        $row = $this->event();
        foreach ([[0, 3, 300], [1, 0, 300], [1, 3, 0]] as [$batch, $max, $ttl]) {
            $worker = $this->worker(function (): void {
                $this->fail('Invalid configuration dispatched.');
            }, $ttl);
            try {
                $this->runtime(fn () => $worker->runOnce($batch, $max));
                $this->fail('Invalid bounds must fail.');
            } catch (RuntimeException $e) {
                $this->assertSame('Outbox batch size, max attempts and lease seconds must be positive.', $e->getMessage());
            }
            $this->assertSame(0, $this->reload($row)->attempts);
            $this->assertSame('PENDING', $this->reload($row)->status);
        }
    }
}
