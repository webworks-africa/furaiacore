<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Domain\Identity\Models\SandboxToken;
use Domain\Identity\Services\IssueSandboxToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Tests\Support\BusinessFinance\QuotationFixtures;
use Tests\TestCase;

final class SandboxPortalSessionTest extends TestCase
{
    use QuotationFixtures;
    use RefreshDatabase;

    private const SESSIONS = '/api/partner/v1/sessions';

    private const ORIGIN = 'https://portal.example.test';

    private string $challenge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareQuotes();
        $this->challenge = app(IssueSandboxToken::class)->issue('CUSTOMER', $this->testPrincipalId, $this->testTenantId, SandboxToken::PORTAL_CHALLENGE_LABEL)['token'];
        config([
            'sandbox.portal_enabled' => true,
            'sandbox.portal_origin' => self::ORIGIN,
        ]);
    }

    public function test_session_restores_projection_and_logout_invalidates_cookie(): void
    {
        $this->getJson(self::SESSIONS)->assertUnauthorized();
        $this->getJson('/api/v1/me', $this->bearer($this->challenge))->assertUnauthorized();
        $response = $this->postJson(self::SESSIONS, [
            'identifier' => $this->business,
            'challenge' => $this->challenge,
        ], ['Origin' => self::ORIGIN])
            ->assertOk()
            ->assertJsonPath('active_scope_id', $this->business)
            ->assertJsonPath('environment', 'sandbox')
            ->assertDontSee($this->challenge, false);

        $cookie = $response->getCookie('__Host-furaia-portal', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $cookieValue = $cookie->getValue();
        $this->assertIsString($cookieValue);
        $this->withCredentials()->withUnencryptedCookie('__Host-furaia-portal', $cookieValue);
        $this->getJson(self::SESSIONS)->assertOk()->assertJsonPath('active_scope_id', $this->business);
        $this->getJson('/api/session')->assertOk()->assertJsonPath('permissions', ['business:read']);

        $this->deleteJson(self::SESSIONS, [], ['Origin' => self::ORIGIN])->assertForbidden();
        $this->deleteJson(self::SESSIONS, [], [
            'Origin' => self::ORIGIN,
            'X-CSRF-Token' => $response->json('csrf_token'),
        ])->assertNoContent();
        $this->getJson(self::SESSIONS)->assertUnauthorized();
    }

    public function test_wrong_origin_unknown_business_and_revoked_token_are_denied(): void
    {
        $payload = ['identifier' => $this->business, 'challenge' => $this->challenge];
        $this->postJson(self::SESSIONS, $payload)->assertForbidden();
        $this->postJson(self::SESSIONS, [
            ...$payload, 'identifier' => Uuid::v7()->toRfc4122(),
        ], ['Origin' => self::ORIGIN])->assertUnauthorized();

        $response = $this->postJson(self::SESSIONS, $payload, ['Origin' => self::ORIGIN])->assertOk();
        $cookie = $response->getCookie('__Host-furaia-portal', false);
        $this->assertNotNull($cookie);
        $cookieValue = $cookie->getValue();
        $this->assertIsString($cookieValue);
        $this->withCredentials()->withUnencryptedCookie('__Host-furaia-portal', $cookieValue);
        DB::table('sandbox_tokens')->where('token_hash', hash('sha256', $this->challenge))
            ->update(['revoked_at' => now()]);
        $this->getJson('/api/session')->assertUnauthorized();
    }
}
