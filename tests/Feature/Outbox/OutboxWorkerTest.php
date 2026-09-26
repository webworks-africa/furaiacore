<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use Domain\Audit\Contracts\InboxStore;
use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Audit\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class OutboxWorkerTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_dispatches_pending_events_and_marks_published(): void
    {
        $publisher = app(OutboxPublisher::class);
        $publisher->enqueue(
            eventType: 'test.event',
            aggregateKind: 'operation',
            aggregateId: Uuid::v7()->toRfc4122(),
            aggregateVersion: 1,
            payload: ['ok' => true],
        );

        $count = app(OutboxWorker::class)->runOnce(batchSize: 10, maxAttempts: 3);

        $this->assertSame(1, $count);
        $this->assertSame('PUBLISHED', OutboxEvent::query()->firstOrFail()->status);
    }

    public function test_consumer_crash_does_not_lose_event_and_redelivers(): void
    {
        $publisher = app(OutboxPublisher::class);
        $publisher->enqueue(
            eventType: 'test.crash',
            aggregateKind: 'operation',
            aggregateId: Uuid::v7()->toRfc4122(),
            aggregateVersion: 1,
            payload: ['crash' => true],
        );

        // Inject a consumer that throws once, then succeeds.
        $attempts = 0;
        $this->app->bind(OutboxConsumer::class, function () use (&$attempts): OutboxConsumer {
            return new class($attempts) implements OutboxConsumer
            {
                public function __construct(private int &$attempts) {}

                public function name(): string
                {
                    return 'crash-once';
                }

                public function consume(OutboxEvent $event): void
                {
                    $this->attempts++;
                    if ($this->attempts === 1) {
                        throw new \RuntimeException('simulated crash');
                    }
                }
            };
        });

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);
        $first = $worker->runOnce(batchSize: 10, maxAttempts: 5);

        $this->assertSame(0, $first);

        /** @var OutboxEvent $row */
        $row = OutboxEvent::query()->firstOrFail();
        $this->assertSame('PENDING', $row->status);
        $this->assertSame(1, (int) $row->attempts);

        // Make it eligible immediately for the test.
        DB::table('outbox')
            ->where('id', $row->id)
            ->update(['available_at' => now()->subSecond()]);

        $second = $worker->runOnce(batchSize: 10, maxAttempts: 5);
        $this->assertSame(1, $second);

        $row->refresh();
        $this->assertSame('PUBLISHED', $row->status);
        $this->assertSame(2, (int) $row->attempts);
    }

    public function test_dead_letter_after_max_attempts(): void
    {
        $publisher = app(OutboxPublisher::class);
        $publisher->enqueue(
            eventType: 'test.dead',
            aggregateKind: 'operation',
            aggregateId: Uuid::v7()->toRfc4122(),
            aggregateVersion: 1,
            payload: [],
        );

        $this->app->bind(OutboxConsumer::class, fn (): OutboxConsumer => new class implements OutboxConsumer
        {
            public function name(): string
            {
                return 'always-fail';
            }

            public function consume(OutboxEvent $event): void
            {
                throw new \RuntimeException('always');
            }
        });

        /** @var OutboxWorker $worker */
        $worker = app(OutboxWorker::class);

        for ($i = 0; $i < 3; $i++) {
            $worker->runOnce(batchSize: 10, maxAttempts: 3);
            DB::table('outbox')
                ->update(['available_at' => now()->subSecond()]);
        }

        $row = OutboxEvent::query()->firstOrFail();
        $this->assertSame('DEAD_LETTERED', $row->status);
    }

    public function test_inbox_dedup_blocks_second_claim(): void
    {
        $inbox = app(InboxStore::class);
        $eventId = Uuid::v7()->toRfc4122();

        $this->assertTrue($inbox->claim('consumer-a', $eventId));
        $this->assertFalse($inbox->claim('consumer-a', $eventId));
        $this->assertTrue($inbox->claim('consumer-b', $eventId));
    }
}
