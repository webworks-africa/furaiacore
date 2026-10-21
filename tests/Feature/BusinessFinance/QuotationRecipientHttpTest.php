<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Domain\Audit\Contracts\AuditSink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Tests\Support\BusinessFinance\QuotationFixtures;
use Tests\TestCase;

/** Real Redis is mandatory. Connection failure is an error, never a skip or array fallback. */
final class QuotationRecipientHttpTest extends TestCase
{
    use QuotationFixtures;
    use RefreshDatabase;

    private string $capability;

    private string $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareQuotes();
        config(['business_finance.recipient_access_enabled' => true, 'app.key' => 'synthetic-recipient-test-key-only']);
        Redis::connection('finance_public')->command('ping');
        $this->address = '2001:db8:'.str_replace('-', ':', Uuid::v7()->toRfc4122());
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);
        DB::table('bf_memberships')->where('business_id', $this->business)->update(['permissions' => '["finance.view","documents.draft","documents.issue","documents.share"]']);
        DB::table('bf_contacts')->where('id', $this->buyer)->update(['content' => '{"name":"Recipient","email":"synthetic@example.test","phone":"private","address":{"city":"private"}}']);
        $draft = $this->command('create', null, $this->draftInput(), 'create');
        $this->command('issue', $draft['id'], ['expected_version' => 0], 'issue');
        $share = $this->postJson($this->url('/'.$draft['id'].'/shares'),
            ['expected_version' => 1, 'revision' => 1, 'expires_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s\Z')], $this->headers('share'))
            ->assertCreated()->json();
        $this->capability = $share['token'];
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->capability, $this->address)) {
                $ip = hash_hmac('sha256', $this->address, 'synthetic-recipient-test-key-only');
                Redis::connection('finance_public')->command('del', ['bf:recipient:{limits}:ip:'.$ip,
                    'bf:recipient:{limits}:view:'.hash('sha256', $this->capability), 'bf:recipient:{limits}:decision:'.hash('sha256', $this->capability),
                    'bf:recipient:{limits}:view:'.hash('sha256', str_repeat('f', 64))]);
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @return array<string, string> */
    private function publicHeaders(): array
    {
        return ['X-Quotation-Token' => $this->capability, 'Idempotency-Key' => 'public-decision'];
    }

    public function test_public_allowlist_and_security_headers_do_not_authenticate_dashboard(): void
    {
        $response = $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertOk()
            ->assertJsonPath('number', 'Q-000001')->assertJsonPath('revision', 1)->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('RateLimit-Limit', '20');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach ([$this->capability, 'synthetic@example.test', 'private', $this->testTenantId, $this->business, $this->buyer] as $secret) {
            $response->assertDontSee($secret, false);
        }
        $this->getJson('/api/v1/me', $this->publicHeaders())->assertUnauthorized();
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$this->capability])->assertUnauthorized();
    }

    public function test_real_atomic_ip_limit_and_authoritative_headers_survive_global_middleware(): void
    {
        config(['business_finance.public_ip_limit' => 2]);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertOk();
        }
        $response = $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())
            ->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMIT_EXCEEDED')->assertHeader('RateLimit-Limit', '2')->assertHeader('RateLimit-Remaining', '0');
        $retry = (int) $response->headers->get('Retry-After');
        $this->assertGreaterThanOrEqual(1, $retry);
        $this->assertLessThanOrEqual(60, $retry);
        // Actual Redis expiry, no sleep or application-clock simulation.
        $ip = hash_hmac('sha256', $this->address, 'synthetic-recipient-test-key-only');
        Redis::connection('finance_public')->command('pexpire', ['bf:recipient:{limits}:ip:'.$ip, 0]);
        $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertOk()->assertHeader('RateLimit-Remaining', '1');

    }

    public function test_separate_decision_budget_cannot_be_bypassed_by_changing_idempotency_key(): void
    {
        config(['business_finance.public_decision_limit' => 1]);
        $input = ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true];
        $this->postJson('/api/v1/public/finance/quotations/decision', $input, $this->publicHeaders())->assertOk();
        $this->postJson('/api/v1/public/finance/quotations/decision', $input, [...$this->publicHeaders(), 'Idempotency-Key' => 'different'])
            ->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMIT_EXCEEDED');
        $this->assertSame(1, DB::table('bf_quote_decisions')->count());
    }

    public function test_invalid_tokens_body_bounds_and_disabled_access_are_safe(): void
    {
        $this->postJson('/api/v1/public/finance/quotations/view', [], ['X-Quotation-Token' => str_repeat('f', 64)])->assertNotFound();
        $this->postJson('/api/v1/public/finance/quotations/view', ['token' => $this->capability], $this->publicHeaders())->assertStatus(422)->assertDontSee($this->capability, false);
        $this->postJson('/api/v1/public/finance/quotations/view', ['extra' => str_repeat('x', 8200)], $this->publicHeaders())->assertStatus(422);
        $this->postJson('/api/v1/public/finance/quotations/view?token=forbidden', [], $this->publicHeaders())->assertStatus(422);
        config(['business_finance.recipient_access_enabled' => false]);
        $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertNotFound();
    }

    public function test_corrupted_redis_budget_without_expiry_fails_closed(): void
    {
        $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertOk();
        $key = 'bf:recipient:{limits}:view:'.hash('sha256', $this->capability);
        Redis::connection('finance_public')->command('persist', [$key]);
        $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertStatus(503)
            ->assertJsonPath('error.code', 'RECIPIENT_ACCESS_UNAVAILABLE')->assertHeader('RateLimit-Remaining', '0');
    }

    public function test_limiter_connection_outage_fails_closed_without_fallback_or_database_decision(): void
    {
        $original = config('database.redis.finance_public');
        config(['database.redis.finance_public.port' => 1]);
        Redis::clearResolvedInstance('redis');
        $this->app->forgetInstance('redis');
        try {
            $this->postJson('/api/v1/public/finance/quotations/decision', ['revision' => 1, 'decision' => 'ACCEPTED', 'acknowledged' => true], $this->publicHeaders())
                ->assertStatus(503)->assertJsonPath('error.code', 'RECIPIENT_ACCESS_UNAVAILABLE')->assertHeader('RateLimit-Remaining', '0')->assertDontSee($this->capability, false);
            $this->assertSame(0, DB::table('bf_quote_decisions')->count());
        } finally {
            config(['database.redis.finance_public' => $original]);
            Redis::clearResolvedInstance('redis');
            $this->app->forgetInstance('redis');
        }
    }

    public function test_public_exceptions_do_not_reach_debug_renderer_with_capability_headers(): void
    {
        config(['app.debug' => true]);
        $sink = Mockery::mock(AuditSink::class);
        $sink->shouldReceive('append')->once()->andThrow(new RuntimeException('Synthetic '.$this->capability));
        $this->app->instance(AuditSink::class, $sink);
        $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertStatus(503)
            ->assertJsonPath('error.code', 'RECIPIENT_ACCESS_UNAVAILABLE')->assertDontSee($this->capability, false)->assertDontSee('trace', false);
    }

    public function test_production_cannot_enable_this_sandbox_public_surface(): void
    {
        $environment = app()->environment();
        app()->instance('env', 'production');
        try {
            $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertNotFound();
        } finally {
            app()->instance('env', $environment);
        }
    }

    public function test_actual_recipient_response_matches_openapi(): void
    {
        $response = $this->postJson('/api/v1/public/finance/quotations/view', [], $this->publicHeaders())->assertOk();
        $json = $response->getContent();
        $this->assertIsString($json);
        $process = new Process(['python', base_path('infrastructure/validate_business_finance_contract.py'), '--response-schema', 'RecipientQuotation'], base_path());
        $process->setInput($json);
        $process->setTimeout(10);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }
}
