<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Domain\BusinessFinance\FinanceBusy;
use Domain\Errors\StateConflictException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessFinance\QuotationFixtures;
use Tests\TestCase;

/** Committed PostgreSQL fixtures, real runtime connection, bounded lock/statement timeouts. */
final class QuotationLockingTest extends TestCase
{
    use DatabaseMigrations;
    use QuotationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareQuotes();
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
    }

    public function test_overlapping_issues_serialize_numbers_and_retry_without_duplicate_effects(): void
    {
        $first = $this->command('create', null, $this->draftInput(), 'create-a');
        $second = $this->command('create', null, $this->draftInput(), 'create-b');
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $this->assertSame('furaia_app', $other->selectOne('SELECT current_user AS role')?->role);
        $other->statement("SET statement_timeout = '5s'");
        $owner->beginTransaction();
        try {
            $owner->statement('SET LOCAL ROLE furaia_app');
            $issued = $this->command('issue', $first['id'], ['expected_version' => 0], 'issue-a');
            $this->assertSame('Q-000001', $issued['number']);
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->command('issue', $second['id'], ['expected_version' => 0], 'issue-b');
                $this->fail('Numbering did not wait for the uncommitted issue.');
            } catch (FinanceBusy $e) {
                $this->assertSame(503, $e->httpStatus());
            }
            $this->assertSame(0, $other->table('idempotency')->where('key', 'issue-b')->count());
            $this->assertNull($other->table('bf_quote_revisions')->where('quote_id', $second['id'])->value('snapshot'));
            $owner->commit();
            $next = $this->command('issue', $second['id'], ['expected_version' => 0], 'issue-b');
            $this->assertSame('Q-000002', $next['number']);
            $this->assertEquals($next, $this->command('issue', $second['id'], ['expected_version' => 0], 'issue-b'));
            $this->assertSame(2, (int) $other->table('bf_quote_counters')->value('last_number'));
            $this->assertSame(2, $other->table('bf_quote_revisions')->whereNotNull('issued_at')->count());
            $this->assertSame(2, $other->table('audit_events')->where('event_type', 'business_finance.quote.issue')->count());
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::setDefaultConnection($ownerName);
            DB::purge('pgsql_app');
        }
    }

    public function test_two_keys_cannot_issue_same_version_twice(): void
    {
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $this->assertSame('furaia_app', $other->selectOne('SELECT current_user AS role')?->role);
        $other->statement("SET statement_timeout = '5s'");
        $owner->beginTransaction();
        try {
            $this->command('issue', $draft['id'], ['expected_version' => 0], 'winner');
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->command('issue', $draft['id'], ['expected_version' => 0], 'loser');
                $this->fail('Concurrent issue ignored the quotation lock.');
            } catch (FinanceBusy $e) {
                $this->assertTrue($e->retryable());
            }
            $owner->commit();
            try {
                $this->command('issue', $draft['id'], ['expected_version' => 0], 'loser');
                $this->fail('Already issued version was issued twice.');
            } catch (StateConflictException) {
                $this->assertSame(0, $other->table('idempotency')->where('key', 'loser')->count());
            }
            $this->assertSame(1, (int) $other->table('bf_quote_counters')->value('last_number'));
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::setDefaultConnection($ownerName);
            DB::purge('pgsql_app');
        }
    }

    public function test_fresh_migrations_can_repeat_without_standalone_function_collisions(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
            DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
            $this->assertSame(0, DB::table('bf_quotes')->count());
        }
    }
}
