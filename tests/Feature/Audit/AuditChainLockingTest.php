<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use Domain\Audit\Models\AuditEvent;
use Domain\Audit\Services\PostgresAuditSink;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Two committed real sessions, no forks/sleeps, bounded lock failure. */
final class AuditChainLockingTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
    }

    private function append(string $type): void
    {
        (new PostgresAuditSink)->append($type, 'SYSTEM', null, 'test', null, null, 'SUCCESS', []);
    }

    private function proveSerialization(bool $seed, bool $rollback): void
    {
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $identity = $other->selectOne('SELECT current_user AS role');
        $this->assertNotNull($identity);
        $this->assertSame('furaia_app', $identity->role);
        $other->statement("SET lock_timeout = '500ms'");
        $other->statement("SET statement_timeout = '2s'");
        if ($seed) {
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->append('seed');
            } finally {
                DB::setDefaultConnection($ownerName);
            }
        }
        $owner->beginTransaction();
        try {
            $owner->statement('SET LOCAL ROLE furaia_app');
            $identity = $owner->selectOne('SELECT current_user AS role');
            $this->assertNotNull($identity);
            $this->assertSame('furaia_app', $identity->role);
            $this->append('holder');
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->append('contender');
                $this->fail('Concurrent append must wait for the transaction lock.');
            } catch (QueryException $e) {
                $this->assertSame('55P03', $e->errorInfo[0] ?? null);
            }
            $this->assertSame($seed ? 1 : 0, $other->table('audit_events')->count());
            if ($rollback) {
                $owner->rollBack();
            } else {
                $owner->commit();
            }
            $this->append('contender');
            $rows = AuditEvent::query()->orderBy('chain_position')->get();
            $expected = $seed ? ['seed', 'holder', 'contender'] : ($rollback ? ['contender'] : ['holder', 'contender']);
            $this->assertSame($expected, $rows->pluck('event_type')->all());
            $previous = null;
            foreach ($rows as $index => $event) {
                $this->assertSame($index + 1, $event->chain_position);
                $this->assertSame($previous, $event->previous_hash);
                $previous = $event->hash;
            }
        } finally {
            DB::setDefaultConnection($ownerName);
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::disconnect('pgsql_app');
        }
    }

    public function test_empty_chain_writers_cannot_both_create_genesis(): void
    {
        $this->proveSerialization(false, false);
    }

    public function test_existing_head_writers_serialize_through_outer_commit(): void
    {
        $this->proveSerialization(true, false);
    }

    public function test_rolled_back_genesis_releases_lock_and_does_not_advance_chain(): void
    {
        $this->proveSerialization(false, true);
    }
}
