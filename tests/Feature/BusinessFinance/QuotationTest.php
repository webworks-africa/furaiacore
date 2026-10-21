<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Carbon\CarbonImmutable;
use Domain\Audit\Contracts\AuditSink;
use Domain\BusinessFinance\Services\QuotationService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Tests\Support\BusinessFinance\QuotationFixtures;
use Tests\TestCase;

final class QuotationTest extends TestCase
{
    use QuotationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareQuotes();
    }

    public function test_issue_replay_and_revisions_freeze_profiles_calculations_without_money(): void
    {
        $gate = Mockery::mock(MoneyWritesGate::class);
        $gate->shouldNotReceive('check');
        $this->app->instance(MoneyWritesGate::class, $gate);
        $draft = $this->postJson($this->url(), $this->draftInput(), $this->headers('create'))->assertCreated()->json();
        $id = $draft['id'];
        $issued = $this->postJson($this->url('/'.$id.'/issue'), ['expected_version' => 0], $this->headers('issue'))
            ->assertOk()->assertJsonPath('number', 'Q-000001')->assertJsonPath('snapshot.calculation.totals.total_minor', 159)->json();
        $this->assertEquals($issued, $this->postJson($this->url('/'.$id.'/issue'), ['expected_version' => 0], $this->headers('issue'))->assertOk()->json());
        DB::table('bf_settings')->where('business_id', $this->business)->update(['content' => '{"display_name":"Changed seller"}']);
        DB::table('bf_contacts')->where('id', $this->buyer)->update(['content' => '{"name":"Changed buyer"}']);
        $this->getJson($this->url('/'.$id), $this->headers())->assertOk()
            ->assertJsonPath('snapshot.seller.profile.display_name', 'Original seller')->assertJsonPath('snapshot.buyer.profile.name', 'Original buyer');
        $this->putJson($this->url('/'.$id), ['expected_version' => 1, ...$this->draftInput()], $this->headers('illegal-edit'))->assertStatus(409);
        $this->postJson($this->url('/'.$id.'/revise'), ['expected_version' => 1], $this->headers('revise'))
            ->assertOk()->assertJsonPath('current_revision', 2)->assertJsonPath('state', 'DRAFT')->assertJsonPath('snapshot', null);
        $changed = $this->draftInput();
        unset($changed['lines'][0]['tax_rule_id']);
        $this->putJson($this->url('/'.$id), ['expected_version' => 2, ...$changed], $this->headers('edit'))->assertOk()->assertJsonPath('version', 3);
        $this->postJson($this->url('/'.$id.'/issue'), ['expected_version' => 3], $this->headers('issue-v2'))
            ->assertOk()->assertJsonPath('number', 'Q-000001')->assertJsonPath('snapshot.revision', 2)->assertJsonPath('snapshot.seller.profile.display_name', 'Changed seller');
        $this->getJson($this->url('/'.$id.'/revisions/1'), $this->headers())->assertOk()->assertJsonPath('snapshot', $issued['snapshot']);
        $this->assertSame(1, (int) DB::table('bf_quote_counters')->value('last_number'));
        foreach (['journals', 'operations', 'rail_instructions', 'outbox'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_cancel_retains_number_history_and_replay_does_not_allocate_again(): void
    {
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $id = $draft['id'];
        $this->command('issue', $id, ['expected_version' => 0], 'issue');
        $cancel = $this->command('cancel', $id, ['expected_version' => 1, 'reason' => 'Customer requested cancellation'], 'cancel');
        $this->assertSame('CANCELLED', $cancel['state']);
        $this->assertEquals($cancel, $this->command('cancel', $id, ['expected_version' => 1, 'reason' => 'Customer requested cancellation'], 'cancel'));
        $this->postJson($this->url('/'.$id.'/revise'), ['expected_version' => 2], $this->headers('bad'))->assertStatus(409);
        $next = $this->command('create', null, $this->draftInput(), 'next');
        $this->assertSame('Q-000002', $this->command('issue', $next['id'], ['expected_version' => 0], 'next-issue')['number']);
        $this->assertSame(2, DB::table('bf_quote_revisions')->whereNotNull('issued_at')->count());
    }

    public function test_permissions_and_revocation_apply_before_private_final_replay(): void
    {
        $input = $this->draftInput();
        $draft = $this->command('create', null, $input, 'create');
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['permissions' => '["documents.draft"]']);
        $this->postJson($this->url('/'.$draft['id'].'/issue'), ['expected_version' => 0], $this->headers('issue'))->assertNotFound();
        $this->getJson($this->url('/'.$draft['id']), $this->headers())->assertNotFound();
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['state' => 'REVOKED']);
        $this->postJson($this->url(), $input, $this->headers('create'))->assertNotFound();
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_cross_tenant_business_and_contact_scope_are_denied_without_claims(): void
    {
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $this->getJson(str_replace($this->business, Uuid::v7()->toRfc4122(), $this->url('/'.$draft['id'])), $this->headers())->assertNotFound();
        try {
            app(QuotationService::class)->read(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, Uuid::v7()->toRfc4122()), $this->business, $draft['id']);
            $this->fail('Cross-tenant read allowed.');
        } catch (ResourceNotFoundException $e) {
            $this->assertSame(404, $e->httpStatus());
        }
        $second = Uuid::v7()->toRfc4122();
        $row = (array) DB::table('bf_businesses')->firstOrFail();
        DB::table('bf_businesses')->insert([...$row, 'id' => $second]);
        $member = (array) DB::table('bf_memberships')->firstOrFail();
        DB::table('bf_memberships')->insert([...$member, 'business_id' => $second]);
        $this->getJson(str_replace($this->business, $second, $this->url('/'.$draft['id'])), $this->headers())->assertNotFound();
        $this->postJson(str_replace($this->business, $second, $this->url()), $this->draftInput(), $this->headers('other'))->assertNotFound();
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_archived_contact_and_disabled_currency_block_issue_before_number_assignment(): void
    {
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        DB::table('bf_contacts')->where('id', $this->buyer)->update(['archived_at' => now()]);
        $this->postJson($this->url('/'.$draft['id'].'/issue'), ['expected_version' => 0], $this->headers('issue'))->assertNotFound();
        DB::table('bf_contacts')->where('id', $this->buyer)->update(['archived_at' => null]);
        DB::table('currencies')->where('code', 'KES')->update(['enabled' => false]);
        $this->postJson($this->url('/'.$draft['id'].'/issue'), ['expected_version' => 0], $this->headers('issue'))->assertStatus(422);
        $this->assertSame(0, DB::table('bf_quote_counters')->count());
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_invalid_exact_inputs_tax_scope_and_request_bounds_leave_no_claim(): void
    {
        $base = $this->draftInput();
        $badLine = $base['lines'][0];
        foreach ([['tenant_id' => $this->testTenantId], ['currency' => 'ZZZ'], ['valid_until' => '2026-02-30T00:00:00Z'],
            ['lines' => [[...$badLine, 'quantity' => 1.5]]], ['lines' => [[...$badLine, 'unit_minor' => '-1']]],
            ['lines' => [[...$badLine, 'tax_percent' => '16']]], ['lines' => [[...$badLine, 'tax_rule_id' => 'MISSING']]],
            ['terms' => str_repeat('x', 66000)]] as $change) {
            $this->postJson($this->url(), [...$base, ...$change], $this->headers())->assertStatus(422);
        }
        $this->postJson($this->url(), $base, $this->bearer($this->token))->assertStatus(422);
        $this->assertSame(0, DB::table('idempotency')->count());
        $this->assertSame(0, DB::table('bf_quotes')->count());
    }

    public function test_fingerprint_conflict_and_stale_version_do_not_change_content(): void
    {
        $input = $this->draftInput();
        $draft = $this->command('create', null, $input, 'create');
        $this->postJson($this->url(), [...$input, 'terms' => 'different'], $this->headers('create'))->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $this->putJson($this->url('/'.$draft['id']), ['expected_version' => 9, ...$input], $this->headers('edit'))->assertStatus(409);
        $this->assertSame(1, DB::table('idempotency')->count());
        $this->getJson($this->url('/'.$draft['id']), $this->headers())->assertOk()->assertJsonPath('content.terms', 'Synthetic terms')->assertJsonPath('version', 0);
    }

    public function test_expiry_is_exact_utc_and_does_not_rewrite_issued_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20T08:00:00Z'));
        $input = [...$this->draftInput(), 'valid_until' => '2026-10-20T08:00:01Z'];
        $draft = $this->command('create', null, $input, 'create');
        $issued = $this->command('issue', $draft['id'], ['expected_version' => 0], 'issue');
        $this->assertFalse($issued['expired']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20T08:00:01Z'));
        $this->getJson($this->url('/'.$draft['id']), $this->headers())->assertOk()->assertJsonPath('expired', true)->assertJsonPath('snapshot', $issued['snapshot']);
        $elapsed = $this->command('create', null, $input, 'elapsed');
        $this->postJson($this->url('/'.$elapsed['id'].'/issue'), ['expected_version' => 0], $this->headers('elapsed-issue'))->assertStatus(409);
        $this->assertSame(1, (int) DB::table('bf_quote_counters')->value('last_number'));
        $this->travelBack();
    }

    public function test_audit_outage_rolls_back_issue_snapshot_counter_and_claim(): void
    {
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $sink = Mockery::mock(AuditSink::class);
        $sink->shouldReceive('append')->once()->andThrow(new RuntimeException('Synthetic audit outage'));
        $this->app->instance(AuditSink::class, $sink);
        try {
            $this->command('issue', $draft['id'], ['expected_version' => 0], 'issue');
            $this->fail('Audit outage ignored.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic audit outage', $e->getMessage());
        }
        $this->assertSame(0, DB::table('bf_quote_counters')->count());
        $this->assertNull(DB::table('bf_quote_revisions')->value('snapshot'));
        $this->assertSame('DRAFT', DB::table('bf_quotes')->value('state'));
        $this->assertSame(1, DB::table('idempotency')->count());
    }

    public function test_real_runtime_role_issues_but_cannot_rewrite_history_counter_or_scope(): void
    {
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $draft = DB::transaction(function (): array {
            DB::statement('SET LOCAL ROLE furaia_app');
            $this->assertSame('furaia_app', DB::selectOne('SELECT current_user AS role')?->role);
            $draft = $this->command('create', null, $this->draftInput(), 'create');

            return $this->command('issue', $draft['id'], ['expected_version' => 0], 'issue');
        });
        foreach (["UPDATE bf_quote_revisions SET content = '{}'::jsonb" => '23514',
            'UPDATE bf_quote_revisions SET issued_at = NULL, snapshot = NULL' => '23514',
            'UPDATE bf_quote_counters SET last_number = 0' => '42501',
            'DELETE FROM bf_quote_revisions' => '42501',
            'UPDATE bf_quotes SET number = 999, version = version + 1' => '23514',
            "UPDATE bf_quotes SET tenant_id = '00000000-0000-7000-8000-000000000099'" => '42501',
            'UPDATE account_balances SET posted_minor = 1' => '42501'] as $sql => $state) {
            try {
                DB::transaction(function () use ($sql): void {
                    DB::statement('SET LOCAL ROLE furaia_app');
                    DB::statement($sql);
                });
                $this->fail('Runtime SQL unexpectedly allowed: '.$sql);
            } catch (QueryException $e) {
                $this->assertSame($state, $e->errorInfo[0] ?? null);
            }
        }
        $this->assertSame('Q-000001', $draft['number']);
    }

    public function test_actual_http_resources_match_contract_and_paginate_without_public_access(): void
    {
        $draft = $this->postJson($this->url(), $this->draftInput(), $this->headers('create'))->assertCreated();
        $id = $draft->json('id');
        $this->command('create', null, $this->draftInput(), 'second');
        $page = $this->getJson($this->url('?limit=1'), $this->headers())->assertOk()->assertJsonCount(1, 'data');
        $cursor = $page->json('next_cursor');
        $this->assertIsString($cursor);
        $this->getJson($this->url('?limit=1&cursor='.$cursor), $this->headers())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_cursor', null);
        $issued = $this->postJson($this->url('/'.$id.'/issue'), ['expected_version' => 0], $this->headers('issue'))->assertOk();
        foreach ([[$draft->getContent(), 'Quotation'], [$page->getContent(), 'QuotationPage'], [$issued->getContent(), 'Quotation']] as [$json, $schema]) {
            $this->assertIsString($json);
            $process = new Process(['python', base_path('infrastructure/validate_business_finance_contract.py'), '--response-schema', $schema], base_path());
            $process->setInput($json);
            $process->setTimeout(10);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        }
        $this->getJson($this->url('/'.$id))->assertUnauthorized();
        $this->postJson($this->url('/'.$id.'/accept'), [], $this->headers())->assertNotFound();
        $this->getJson($this->url('/'.$id.'/revisions/99'), $this->headers())->assertNotFound();
        $this->getJson($this->url('?limit=101'), $this->headers())->assertStatus(422);
    }
}
