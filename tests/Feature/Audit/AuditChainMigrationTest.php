<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use Closure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class AuditChainMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** @return Closure(): void */
    private function legacySchema(): Closure
    {
        $migration = require database_path('migrations/2026_10_01_000002_order_audit_chain.php');
        $this->assertInstanceOf(Migration::class, $migration);
        $up = [$migration, 'up'];
        $down = [$migration, 'down'];
        $this->assertIsCallable($up);
        $this->assertIsCallable($down);
        DB::transaction(static function () use ($down): void {
            $down();
        });
        $this->assertFalse(Schema::hasColumn('audit_events', 'chain_position'));

        return static function () use ($up): void {
            $up();
        };
    }

    private function legacy(string $name, ?string $previous, string $timestamp = '2026-10-01 12:00:00+00'): string
    {
        $hash = hash('sha256', $name);
        DB::table('audit_events')->insert([
            'id' => Uuid::v7()->toRfc4122(), 'event_type' => $name,
            'actor_kind' => 'SYSTEM', 'resource_kind' => 'test', 'outcome' => 'SUCCESS',
            'redacted_metadata' => '{"legacy":true}', 'previous_hash' => $previous,
            'hash' => $hash, 'occurred_at' => $timestamp,
        ]);

        return $hash;
    }

    /** @param Closure(): void $migration */
    private function assertInvalid(Closure $migration): void
    {
        $before = DB::table('audit_events')->orderBy('id')->get()->toJson();
        try {
            DB::transaction($migration);
            $this->fail('Invalid legacy history must fail migration.');
        } catch (QueryException $e) {
            $this->assertSame('P0001', $e->errorInfo[0] ?? null);
            $this->assertStringContainsString('AUDIT_CHAIN_INVALID', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('audit_events', 'chain_position'));
        $this->assertSame($before, DB::table('audit_events')->orderBy('id')->get()->toJson());
    }

    public function test_valid_legacy_positions_follow_links_without_rewriting_hashes_or_dates(): void
    {
        $migration = $this->legacySchema();
        $root = $this->legacy('root', null);
        $child = $this->legacy('child', $root, '2026-09-30 12:00:00+00');
        $tail = $this->legacy('tail', $child, '2026-09-29 12:00:00+00');
        $before = DB::table('audit_events')->orderBy('id')->get()->toJson();
        DB::transaction($migration);
        $this->assertSame([$root, $child, $tail], DB::table('audit_events')->orderBy('chain_position')->pluck('hash')->all());
        $this->assertSame([1, 2, 3], DB::table('audit_events')->orderBy('chain_position')->pluck('chain_position')->map(fn ($v): int => (int) $v)->all());
        $after = DB::table('audit_events')->orderBy('id')->get()->map(function ($row) {
            unset($row->chain_position);

            return $row;
        })->toJson();
        $this->assertSame($before, $after);
    }

    public function test_forked_legacy_history_fails_without_choosing_a_branch(): void
    {
        $migration = $this->legacySchema();
        $root = $this->legacy('root', null);
        $this->legacy('branch-one', $root);
        $this->legacy('branch-two', $root);
        $this->assertInvalid($migration);
    }

    public function test_multiple_legacy_genesis_rows_fail_without_rewriting_history(): void
    {
        $migration = $this->legacySchema();
        $this->legacy('root-one', null);
        $this->legacy('root-two', null);
        $this->assertInvalid($migration);
    }

    public function test_disconnected_legacy_cycle_fails_with_rows_preserved(): void
    {
        $migration = $this->legacySchema();
        $this->legacy('root', null);
        $a = hash('sha256', 'cycle-a');
        $b = hash('sha256', 'cycle-b');
        $this->legacy('cycle-a', $b);
        $this->legacy('cycle-b', $a);
        $this->assertInvalid($migration);
    }
}
