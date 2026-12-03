<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessFinance;

use Database\Seeders\ChartOfAccountsSeeder;
use DateTimeImmutable;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\Models\SandboxToken;
use Domain\Identity\Services\IssueSandboxToken;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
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

    public function test_banking_permission_and_active_business_link_scope_reads(): void
    {
        $response = $this->postJson(self::SESSIONS, [
            'identifier' => $this->business,
            'challenge' => $this->challenge,
        ], ['Origin' => self::ORIGIN])->assertOk();
        $cookie = $response->getCookie('__Host-furaia-portal', false);
        $this->assertNotNull($cookie);
        $value = $cookie->getValue();
        $this->assertIsString($value);
        $this->withCredentials()->withUnencryptedCookie('__Host-furaia-portal', $value);
        $this->getJson('/api/accounts')->assertNotFound();

        DB::table('bf_memberships')->where('business_id', $this->business)
            ->update(['permissions' => '["finance.view","banking.read"]']);
        $linked = $this->createReadAccount('linked');
        $unlinked = $this->createReadAccount('unlinked');
        $this->seed(ChartOfAccountsSeeder::class);
        $revenue = Account::query()->where('code', '4000')->firstOrFail();
        app(PostingGateway::class)->post(new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $linked->legal_entity_id,
            currency: 'KES',
            postingKind: 'FUND_LINKED',
            reasonCode: 'SEED',
            occurredAt: new DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($revenue->id, Side::DEBIT, 12500, 1),
                new JournalDraftLine($linked->id, Side::CREDIT, 12500, 2),
            ],
        ));
        DB::table('bf_receiving_accounts')->insert([
            'business_id' => $this->business,
            'tenant_id' => $this->testTenantId,
            'account_id' => $linked->id,
            'active' => true,
        ]);

        $this->getJson('/api/session')->assertOk()->assertJsonPath('permissions', ['business:read', 'banking:read']);
        $this->getJson('/api/accounts')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $linked->id)->assertJsonPath('items.0.availableMinor', '12500');
        $this->getJson('/api/accounts/'.$linked->id.'/statement')->assertOk()
            ->assertJsonPath('account.id', $linked->id)->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.side', 'CREDIT')->assertJsonPath('items.0.amountMinor', '12500');
        $this->getJson('/api/accounts/'.$unlinked->id.'/statement')->assertNotFound();

        DB::table('bf_receiving_accounts')->where('account_id', $linked->id)->update(['active' => false]);
        $this->getJson('/api/accounts/'.$linked->id.'/statement')->assertNotFound();
    }

    private function createReadAccount(string $code): Account
    {
        $account = Account::create([
            'id' => Uuid::v7()->toRfc4122(),
            'legal_entity_id' => LegalEntity::query()->firstOrFail()->id,
            'tenant_id' => $this->testTenantId,
            'currency' => 'KES',
            'code' => $code,
            'owner_kind' => 'CUSTOMER',
            'owner_id' => $this->testPrincipalId,
            'class' => 'LIABILITY',
            'normal_side' => 'CREDIT',
            'spendable' => true,
            'allows_negative' => false,
            'state' => 'OPEN',
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'posted_minor' => 0,
            'reserved_minor' => 0,
            'version' => 0,
        ]);

        return $account;
    }
}
