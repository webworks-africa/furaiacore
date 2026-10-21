<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Domain\BusinessFinance\FinanceBusy;
use Domain\BusinessFinance\Services\QuotationRecipientService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Errors\StateConflictException;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessFinance\QuotationFixtures;
use Tests\TestCase;

/** Actual committed PostgreSQL sessions; bounded waits, no sleeps or skipped integration. */
final class QuotationDecisionLockingTest extends TestCase
{
    use DatabaseMigrations;
    use QuotationFixtures;

    private string $quote;

    private string $capability;

    private string $shareId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareQuotes();
        config(['business_finance.recipient_access_enabled' => true]);
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['permissions' => '["finance.view","documents.draft","documents.issue","documents.share"]']);
        DB::table('bf_contacts')->where('id', $this->buyer)->update(['content' => '{"name":"Recipient","email":"synthetic@example.test"}']);
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $this->quote = $draft['id'];
        $this->command('issue', $this->quote, ['expected_version' => 0], 'issue');
        $share = app(QuotationRecipientService::class)->manage(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId),
            $this->business, $this->quote, false, ['expected_version' => 1, 'revision' => 1, 'expires_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s\Z')], 'share');
        $this->capability = $share['token'];
        $this->shareId = $share['share_id'];
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
    }

    public function test_acceptance_locks_out_concurrent_cancellation_and_second_decision(): void
    {
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $this->assertSame('furaia_app', $other->selectOne('SELECT current_user AS role')?->role);
        $other->statement("SET statement_timeout = '5s'");
        $owner->beginTransaction();
        try {
            app(QuotationRecipientService::class)->recipient($this->capability, ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true], 'accept');
            DB::setDefaultConnection('pgsql_app');
            try {
                $this->command('cancel', $this->quote, ['expected_version' => 1, 'reason' => 'Concurrent cancellation'], 'cancel');
                $this->fail('Cancellation crossed the uncommitted decision.');
            } catch (FinanceBusy $e) {
                $this->assertSame(503, $e->httpStatus());
            }
            $owner->commit();
            try {
                app(QuotationRecipientService::class)->recipient($this->capability, ['revision' => 1, 'decision' => 'REJECTED', 'acknowledged' => true], 'reject');
                $this->fail('Second decision overwrote acceptance.');
            } catch (StateConflictException $e) {
                $this->assertSame(409, $e->httpStatus());
            }
            $this->assertSame(1, $other->table('bf_quote_decisions')->count());
            $this->assertSame('ACCEPTED', $other->table('bf_quote_decisions')->value('decision'));
            $this->assertSame(0, $other->table('idempotency')->where('key', 'cancel')->count());
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::setDefaultConnection($ownerName);
            DB::purge('pgsql_app');
        }
    }

    public function test_inflight_revision_then_commit_prevents_old_revision_acceptance(): void
    {
        $this->invalidatingRace(false);
    }

    public function test_inflight_revocation_then_commit_prevents_acceptance(): void
    {
        $this->invalidatingRace(true);
    }

    private function invalidatingRace(bool $revoke): void
    {
        $ownerName = DB::getDefaultConnection();
        $owner = DB::connection($ownerName);
        $other = DB::connection('pgsql_app');
        $this->assertSame('furaia_app', $other->selectOne('SELECT current_user AS role')?->role);
        $other->statement("SET statement_timeout = '5s'");
        $owner->beginTransaction();
        try {
            if ($revoke) {
                app(QuotationRecipientService::class)->manage(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId),
                    $this->business, $this->quote, true, ['expected_version' => 1, 'revision' => 1, 'share_id' => $this->shareId], 'revoke');
            } else {
                $this->command('revise', $this->quote, ['expected_version' => 1], 'revise');
            }
            DB::setDefaultConnection('pgsql_app');
            try {
                app(QuotationRecipientService::class)->recipient($this->capability, ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true], 'accept');
                $this->fail('Acceptance crossed an in-flight invalidation.');
            } catch (FinanceBusy $e) {
                $this->assertSame(503, $e->httpStatus());
            }
            $owner->commit();
            try {
                app(QuotationRecipientService::class)->recipient($this->capability, ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true], 'accept');
                $this->fail('Invalidated capability was accepted.');
            } catch (ResourceNotFoundException $e) {
                $this->assertSame(404, $e->httpStatus());
            }
            $this->assertSame(0, $other->table('bf_quote_decisions')->count());
        } finally {
            if ($owner->transactionLevel() > 0) {
                $owner->rollBack();
            }
            DB::setDefaultConnection($ownerName);
            DB::purge('pgsql_app');
        }
    }
}
