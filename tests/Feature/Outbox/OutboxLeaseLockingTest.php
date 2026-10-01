<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Models\OutboxEvent;
use Domain\Audit\Services\PostgresOutboxWorker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

/** Committed fixtures, two real sessions and bounded PostgreSQL timeouts. */
final class OutboxLeaseLockingTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
    }

    private function proveSkipLocked(bool $expired): void
    {
        $locked = OutboxEvent::query()->create([
            'event_id' => Uuid::v7()->toRfc4122(), 'event_type' => 'test.lock',
            'aggregate_kind' => 'operation', 'aggregate_id' => Uuid::v7()->toRfc4122(),
            'aggregate_version' => 1, 'payload' => [],
            'status' => $expired ? 'LEASED' : 'PENDING', 'attempts' => $expired ? 1 : 0,
            'available_at' => now()->subMinutes(2),
            'lease_token' => $expired ? Uuid::v7()->toRfc4122() : null,
            'lease_expires_at' => $expired ? now()->subMinute() : null,
        ]);
        $free = OutboxEvent::query()->create([
            'event_id' => Uuid::v7()->toRfc4122(), 'event_type' => 'test.free',
            'aggregate_kind' => 'operation', 'aggregate_id' => Uuid::v7()->toRfc4122(),
            'aggregate_version' => 1, 'payload' => [], 'status' => 'PENDING',
            'attempts' => 0, 'available_at' => now()->subMinute(),
        ]);
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $identity = $other->selectOne('SELECT current_user AS role');
        $this->assertNotNull($identity);
        $this->assertSame('furaia_app', $identity->role);
        $other->statement("SET lock_timeout = '500ms'");
        $other->statement("SET statement_timeout = '2s'");
        $consumer = new class implements OutboxConsumer
        {
            /** @var list<string> */
            public array $ids = [];

            public function name(): string
            {
                return 'locking-test';
            }

            public function consume(OutboxEvent $event): void
            {
                $this->ids[] = $event->id;
            }
        };
        $worker = new PostgresOutboxWorker($consumer);
        $owner->beginTransaction();
        try {
            $owner->statement('SET LOCAL ROLE furaia_app');
            $identity = $owner->selectOne('SELECT current_user AS role');
            $this->assertNotNull($identity);
            $this->assertSame('furaia_app', $identity->role);
            $owner->table('outbox')->where('id', $locked->id)->lockForUpdate()->first();
            DB::setDefaultConnection('pgsql_app');
            // FOR UPDATE without SKIP LOCKED would time out on the older row.
            $this->assertSame(1, $worker->runOnce(1, 3));
            $this->assertSame([$free->id], $consumer->ids);
            $this->assertSame($expired ? 1 : 0, (int) $other->table('outbox')->where('id', $locked->id)->value('attempts'));
            $this->assertSame('PUBLISHED', $other->table('outbox')->where('id', $free->id)->value('status'));
            $owner->commit();
            $this->assertSame(1, $worker->runOnce(1, 3));
            $this->assertSame([$free->id, $locked->id], $consumer->ids);
            $this->assertSame($expired ? 2 : 1, (int) $other->table('outbox')->where('id', $locked->id)->value('attempts'));
        } finally {
            DB::setDefaultConnection($ownerName);
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::disconnect('pgsql_app');
        }
    }

    public function test_locked_pending_row_is_skipped_then_claimed_after_release(): void
    {
        $this->proveSkipLocked(false);
    }

    public function test_locked_expired_row_is_skipped_then_recovered_after_release(): void
    {
        $this->proveSkipLocked(true);
    }
}
