<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Domain\Audit\Contracts\AuditSink;
use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\BusinessFinance\Services\QuotationRecipientService;
use Domain\Errors\IdempotencyConflictException;
use Domain\Errors\ResourceNotFoundException;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tests\Support\BusinessFinance\QuotationFixtures;
use Tests\TestCase;

final class QuotationRecipientTest extends TestCase
{
    use QuotationFixtures;
    use RefreshDatabase;

    private string $quote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        $this->prepareQuotes();
        config(['business_finance.recipient_access_enabled' => true]);
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['permissions' => '["finance.view","documents.draft","documents.issue","documents.share"]']);
        DB::table('bf_contacts')->where('id', $this->buyer)->update(['content' => '{"name":"Recipient","email":"synthetic@example.test","delivery_preference":"NONE"}']);
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $this->quote = $draft['id'];
        $this->command('issue', $this->quote, ['expected_version' => 0], 'issue');
    }

    /** @return array<string, mixed> */
    private function share(string $key = 'share'): array
    {
        return app(QuotationRecipientService::class)->manage(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId),
            $this->business, $this->quote, false, ['expected_version' => 1, 'revision' => 1, 'expires_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s\Z')], $key);
    }

    public function test_tokens_are_one_time_only_hashes_and_replacement_invalidates_previous(): void
    {
        $first = $this->share();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $first['token']);
        $this->assertSame(hash('sha256', $first['token']), DB::table('bf_quote_shares')->value('token_hash'));
        $replay = $this->share();
        $this->assertFalse($replay['token_available']);
        $this->assertArrayNotHasKey('token', $replay);
        $this->assertStringNotContainsString($first['token'], json_encode(DB::table('idempotency')->get(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($first['token'], json_encode(DB::table('audit_events')->get(), JSON_THROW_ON_ERROR));
        $second = $this->share('replace');
        $this->assertNotSame($first['token'], $second['token']);
        $this->expectException(ResourceNotFoundException::class);
        app(QuotationRecipientService::class)->recipient($first['token']);
    }

    public function test_exact_revision_acceptance_is_immutable_and_replays_without_duplicate_decisions(): void
    {
        config(['governance.money_writes_enabled' => false]);
        $gate = Mockery::mock(MoneyWritesGate::class);
        $gate->shouldNotReceive('check');
        $this->app->instance(MoneyWritesGate::class, $gate);
        $share = $this->share();
        $service = app(QuotationRecipientService::class);
        $input = ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true];
        $first = $service->recipient($share['token'], $input, 'accept');
        $this->assertSame('ACCEPTED', $first['decision']);
        $this->assertEquals($first, $service->recipient($share['token'], $input, 'accept'));
        $this->assertSame(1, DB::table('bf_quote_decisions')->count());
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'business_finance.quote.decision')->count());
        $this->getJson($this->url('/'.$this->quote), $this->headers())->assertOk()->assertJsonPath('decision', 'ACCEPTED')->assertJsonPath('version', 2);
        foreach (['revise', 'cancel'] as $action) {
            $this->postJson($this->url('/'.$this->quote.'/'.$action), ['expected_version' => 2, ...($action === 'cancel' ? ['reason' => 'No rewrite'] : [])], $this->headers($action))->assertStatus(409);
        }
        foreach (['journals', 'operations', 'outbox', 'rail_instructions'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_reject_is_separate_decision_and_same_key_conflict_is_not_reinterpreted(): void
    {
        $share = $this->share();
        $service = app(QuotationRecipientService::class);
        $service->recipient($share['token'], ['revision' => 1, 'decision' => 'REJECTED', 'acknowledged' => true], 'decision');
        $this->expectException(IdempotencyConflictException::class);
        $service->recipient($share['token'], ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true], 'decision');
    }

    public function test_wrong_revision_and_customer_assertions_do_not_consume_decision(): void
    {
        $share = $this->share();
        foreach ([['revision' => 2, 'decision' => 'ACCEPTED', 'acknowledged' => true],
            ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => false],
            ['revision' => 1, 'decision' => 'PAID', 'acknowledged' => true]] as $input) {
            try {
                app(QuotationRecipientService::class)->recipient($share['token'], $input, 'decision');
                $this->fail('Invalid decision allowed.');
            } catch (InvalidFinanceInput $e) {
                $this->assertSame(422, $e->httpStatus());
            }
        }
        $this->assertSame(0, DB::table('bf_quote_decisions')->count());
        $this->assertSame(1, (int) DB::table('bf_quotes')->value('version'));
    }

    public function test_expired_revoked_revised_cancelled_and_suspended_access_are_unavailable(): void
    {
        $share = $this->share();
        $service = app(QuotationRecipientService::class);
        foreach (['expired', 'revoked', 'suspended'] as $condition) {
            DB::table('bf_quote_shares')->where('id', $share['share_id'])->update($condition === 'expired' ? ['expires_at' => now()->subSecond()] : ['revoked_at' => $condition === 'revoked' ? now() : null]);
            if ($condition === 'suspended') {
                DB::table('bf_businesses')->where('id', $this->business)->update(['state' => 'SUSPENDED']);
            }
            try {
                $service->recipient($share['token']);
                $this->fail('Unavailable capability allowed: '.$condition);
            } catch (ResourceNotFoundException $e) {
                $this->assertSame(404, $e->httpStatus());
            }
            DB::table('bf_quote_shares')->where('id', $share['share_id'])->update(['expires_at' => now()->addHour(), 'revoked_at' => null]);
        }
        DB::table('bf_businesses')->where('id', $this->business)->update(['state' => 'ACTIVE']);
        $this->command('revise', $this->quote, ['expected_version' => 1], 'revise');
        try {
            $service->recipient($share['token']);
            $this->fail('Previous revision capability allowed.');
        } catch (ResourceNotFoundException $e) {
            $this->assertSame(404, $e->httpStatus());
        }
        $this->command('cancel', $this->quote, ['expected_version' => 2, 'reason' => 'Cancelled'], 'cancel');
        $this->expectException(ResourceNotFoundException::class);
        $service->recipient($share['token']);
    }

    public function test_revoked_creator_share_permission_invalidates_existing_capability(): void
    {
        $share = $this->share();
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['permissions' => '["finance.view","documents.draft"]']);
        $this->expectException(ResourceNotFoundException::class);
        app(QuotationRecipientService::class)->recipient($share['token']);
    }

    public function test_revoke_replay_current_permission_and_cross_business_scope(): void
    {
        $share = $this->share();
        $input = ['expected_version' => 1, 'revision' => 1, 'share_id' => $share['share_id']];
        $this->postJson($this->url('/'.$this->quote.'/shares/revoke'), $input, $this->headers('revoke'))->assertOk()->assertJsonPath('revoked', true);
        $this->postJson($this->url('/'.$this->quote.'/shares/revoke'), $input, $this->headers('revoke'))->assertOk();
        $this->postJson(str_replace($this->business, Uuid::v7()->toRfc4122(), $this->url('/'.$this->quote.'/shares/revoke')), $input, $this->headers())->assertNotFound();
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['state' => 'REVOKED']);
        $this->postJson($this->url('/'.$this->quote.'/shares/revoke'), $input, $this->headers('revoke'))->assertNotFound();
    }

    public function test_decision_audit_failure_rolls_back_version_and_decision(): void
    {
        $share = $this->share();
        $sink = Mockery::mock(AuditSink::class);
        $sink->shouldReceive('append')->once()->andThrow(new RuntimeException('Synthetic audit outage'));
        $this->app->instance(AuditSink::class, $sink);
        try {
            app(QuotationRecipientService::class)->recipient($share['token'], ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true], 'accept');
            $this->fail('Audit outage ignored.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic audit outage', $e->getMessage());
        }
        $this->assertSame(0, DB::table('bf_quote_decisions')->count());
        $this->assertSame(1, (int) DB::table('bf_quotes')->value('version'));
    }

    public function test_real_runtime_role_can_share_and_decide_but_cannot_rewrite_evidence(): void
    {
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        DB::transaction(function (): void {
            DB::statement('SET LOCAL ROLE furaia_app');
            $share = $this->share();
            $result = app(QuotationRecipientService::class)->recipient($share['token'], ['revision' => 1, 'decision' => 'REJECTED', 'acknowledged' => true], 'reject');
            $this->assertSame('REJECTED', $result['decision']);
        });
        foreach (["UPDATE bf_quote_decisions SET decision = 'ACCEPTED'" => '42501',
            'DELETE FROM bf_quote_decisions' => '42501', "UPDATE bf_quotes SET state = 'DRAFT', version = version + 1" => '23514',
            "UPDATE bf_quote_shares SET token_hash = repeat('a',64)" => '42501', 'UPDATE account_balances SET posted_minor = 1' => '42501'] as $sql => $state) {
            try {
                DB::transaction(function () use ($sql): void {
                    DB::statement('SET LOCAL ROLE furaia_app');
                    DB::statement($sql);
                });
                $this->fail('Runtime boundary bypassed.');
            } catch (QueryException $e) {
                $this->assertSame($state, $e->errorInfo[0] ?? null);
            }
        }
    }
}
