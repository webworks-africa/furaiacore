<?php

declare(strict_types=1);

namespace Tests\Feature\Sandbox;

use Domain\Identity\Models\SandboxToken;
use Domain\Identity\Services\IssueSandboxToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class SandboxAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sandbox.enabled' => true,
            'sandbox.default_ttl_hours' => 24,
            'sandbox.max_ttl_hours' => 72,
        ]);
    }

    public function test_missing_token_is_rejected(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_unknown_token_is_rejected(): void
    {
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer not-a-real-token'])->assertStatus(401);
    }

    public function test_expired_token_is_rejected(): void
    {
        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: (string) Uuid::v7(),
            tenantId: (string) Uuid::v7(),
            label: 'expired',
            ttlHours: 1,
        );

        SandboxToken::query()->update(['expires_at' => now()->subMinute()]);

        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$issued['token']])->assertStatus(401);
    }

    public function test_revoked_token_is_rejected(): void
    {
        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: (string) Uuid::v7(),
            tenantId: (string) Uuid::v7(),
            label: 'revoked',
        );

        SandboxToken::query()->update(['revoked_at' => now()]);

        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$issued['token']])->assertStatus(401);
    }

    public function test_valid_token_sets_principal(): void
    {
        $subjectId = (string) Uuid::v7();
        $tenantId = (string) Uuid::v7();

        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: $subjectId,
            tenantId: $tenantId,
            label: 'happy path',
        );

        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$issued['token']])
            ->assertStatus(404); // no customer row for this principal yet
    }

    public function test_webhook_route_is_not_sandbox_authenticated(): void
    {
        $subjectId = (string) Uuid::v7();
        $tenantId = (string) Uuid::v7();

        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: $subjectId,
            tenantId: $tenantId,
            label: 'should not unlock webhook',
        );

        // Sandbox token on the webhook route does not authenticate.
        $this->call(
            'POST',
            '/api/v1/webhooks/fake',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$issued['token']],
            '{}',
        )->assertStatus(401);
    }

    public function test_staff_principal_cannot_access_customer_routes(): void
    {
        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'STAFF',
            subjectId: (string) Uuid::v7(),
            tenantId: (string) Uuid::v7(),
            label: 'staff',
        );

        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$issued['token']])
            ->assertStatus(403);
    }
}
