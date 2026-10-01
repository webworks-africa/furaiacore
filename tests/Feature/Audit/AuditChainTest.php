<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Models\AuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class AuditChainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->runtime(static fn (): int => 0);
    }

    /** @param callable(): mixed $callback */
    private function runtime(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback): mixed {
                DB::statement('SET LOCAL ROLE furaia_app');
                $identity = DB::selectOne('SELECT current_user AS role');
                $this->assertNotNull($identity);
                $this->assertSame('furaia_app', $identity->role);

                return $callback();
            });
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    private function at(int $position): AuditEvent
    {
        return AuditEvent::query()->where('chain_position', $position)->firstOrFail();
    }

    private function append(string $type): void
    {
        app(AuditSink::class)->append($type, 'SYSTEM', null, 'test', null, null, 'SUCCESS', ['safe' => true]);
    }

    /** @param callable(): mixed $callback */
    private function denied(string $state, callable $callback): void
    {
        try {
            $this->runtime($callback);
            $this->fail('Expected SQLSTATE '.$state);
        } catch (QueryException $e) {
            $this->assertSame($state, $e->errorInfo[0] ?? null);
        }
    }

    public function test_runtime_appends_have_contiguous_positions_and_original_hash_formula(): void
    {
        $this->runtime(function (): void {
            $this->append('first');
            $this->append('second');
            $this->append('third');
        });
        $previous = null;
        foreach (AuditEvent::query()->orderBy('chain_position')->get() as $index => $event) {
            $this->assertSame($index + 1, $event->chain_position);
            $this->assertSame($previous, $event->previous_hash);
            $payload = json_encode([
                'event_type' => $event->event_type, 'actor_kind' => $event->actor_kind,
                'actor_id' => $event->actor_id, 'resource_kind' => $event->resource_kind,
                'resource_id' => $event->resource_id, 'request_id' => $event->request_id,
                'outcome' => $event->outcome, 'redacted_metadata' => ['safe' => true],
            ], JSON_THROW_ON_ERROR);
            $this->assertSame(hash('sha256', $previous === null ? $payload : $payload.'|'.$previous), $event->hash);
            $previous = $event->hash;
        }
        $this->assertSame(3, AuditEvent::query()->count());
    }

    public function test_clock_rollback_does_not_choose_an_older_head(): void
    {
        try {
            Carbon::setTestNow('2026-10-01 12:00:00');
            $this->runtime(fn () => $this->append('first'));
            Carbon::setTestNow('2026-09-30 12:00:00');
            $this->runtime(fn () => $this->append('second'));
            $this->runtime(fn () => $this->append('third'));
            $rows = AuditEvent::query()->orderBy('chain_position')->get();
            $this->assertSame([1, 2, 3], $rows->pluck('chain_position')->all());
            $this->assertSame($this->at(1)->hash, $this->at(2)->previous_hash);
            $this->assertSame($this->at(2)->hash, $this->at(3)->previous_hash);
            $this->assertTrue($this->at(2)->occurred_at->lessThan($this->at(1)->occurred_at));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_outer_rollback_does_not_leave_a_hash_or_position_gap(): void
    {
        $this->runtime(fn () => $this->append('first'));
        DB::beginTransaction();
        try {
            $this->runtime(fn () => $this->append('rolled-back'));
            $this->assertSame(2, AuditEvent::query()->count());
        } finally {
            DB::rollBack();
        }
        $this->runtime(fn () => $this->append('after-rollback'));
        $rows = AuditEvent::query()->orderBy('chain_position')->get();
        $this->assertSame(['first', 'after-rollback'], $rows->pluck('event_type')->all());
        $this->assertSame([1, 2], $rows->pluck('chain_position')->all());
        $this->assertSame($this->at(1)->hash, $this->at(2)->previous_hash);
    }

    public function test_runtime_cannot_update_or_delete_audit_history(): void
    {
        $this->runtime(fn () => $this->append('immutable'));
        $row = AuditEvent::query()->firstOrFail();
        $this->denied('42501', fn () => DB::table('audit_events')->where('id', $row->id)->update(['outcome' => 'CHANGED']));
        $this->denied('42501', fn () => DB::table('audit_events')->where('id', $row->id)->delete());
        $this->assertSame('SUCCESS', AuditEvent::query()->findOrFail($row->id)->outcome);
        $this->assertSame($row->hash, AuditEvent::query()->findOrFail($row->id)->hash);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function rawRow(array $changes): array
    {
        return array_merge([
            'id' => Uuid::v7()->toRfc4122(), 'chain_position' => 3,
            'event_type' => 'raw', 'actor_kind' => 'SYSTEM', 'resource_kind' => 'test',
            'outcome' => 'SUCCESS', 'redacted_metadata' => '{}',
            'hash' => hash('sha256', Uuid::v7()->toRfc4122()), 'previous_hash' => null,
        ], $changes);
    }

    public function test_constraints_reject_a_second_successor_and_second_genesis(): void
    {
        $this->runtime(function (): void {
            $this->append('first');
            $this->append('second');
        });
        $first = AuditEvent::query()->where('chain_position', 1)->firstOrFail();
        $this->denied('23505', fn () => DB::table('audit_events')->insert($this->rawRow(['previous_hash' => $first->hash])));
        $this->denied('23505', fn () => DB::table('audit_events')->insert($this->rawRow([])));
        $this->assertSame(2, AuditEvent::query()->count());
    }

    public function test_constraints_reject_unknown_predecessor_and_duplicate_position(): void
    {
        $this->runtime(fn () => $this->append('first'));
        $first = AuditEvent::query()->firstOrFail();
        $this->denied('23503', fn () => DB::table('audit_events')->insert($this->rawRow(['previous_hash' => str_repeat('0', 64)])));
        $this->denied('23505', fn () => DB::table('audit_events')->insert($this->rawRow(['chain_position' => 1, 'previous_hash' => $first->hash])));
        $this->assertSame(1, AuditEvent::query()->count());
    }

    public function test_audit_insert_failure_rolls_back_the_callers_business_transaction(): void
    {
        DB::statement('REVOKE INSERT ON audit_events FROM furaia_app');
        try {
            $this->denied('42501', function (): void {
                DB::table('outbox')->insert([
                    'id' => Uuid::v7()->toRfc4122(), 'event_id' => Uuid::v7()->toRfc4122(),
                    'event_type' => 'must-rollback', 'aggregate_kind' => 'test',
                    'aggregate_id' => Uuid::v7()->toRfc4122(), 'payload' => '{}',
                ]);
                $this->append('denied');
            });
        } finally {
            DB::statement('GRANT INSERT ON audit_events TO furaia_app');
        }
        $this->assertSame(0, DB::table('outbox')->count());
        $this->assertSame(0, AuditEvent::query()->count());
        $this->runtime(fn () => $this->append('recovered'));
        $this->assertSame(1, AuditEvent::query()->firstOrFail()->chain_position);
    }
}
