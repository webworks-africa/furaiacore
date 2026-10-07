<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Database\Seeders\StaffRoleSeeder;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Models\StaffGrant;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\ResolveCognitoStaffIdentity;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\Contracts\CognitoUserApi;
use Infrastructure\Staff\TrustedCognitoKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Tests\Support\CognitoTokenFixture;
use Tests\Support\FakeCognitoUserApi;
use Tests\TestCase;

final class CognitoStaffIdentityTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    private FakeCognitoUserApi $cognitoApi;

    private StaffUser $staff;

    private string $bindingId;

    private string $tenant = '11111111-1111-7111-8111-111111111111';

    private string $le = '22222222-2222-7222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(StaffRoleSeeder::class);
        $path = tempnam(sys_get_temp_dir(), 'furaia-staff-');
        $this->assertIsString($path);
        $this->path = $path;
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle());
        config([
            'staff_cognito.session_check_enabled' => true,
            'staff_cognito.issuer' => CognitoTokenFixture::ISSUER,
            'staff_cognito.client_id' => CognitoTokenFixture::CLIENT,
            'staff_cognito.jwks_bundle_path' => $this->path,
        ]);
        $this->cognitoApi = new FakeCognitoUserApi;
        $this->app->instance(CognitoUserApi::class, $this->cognitoApi);
        $this->staff = StaffUser::create([
            'display_name' => 'Cognito test staff', 'email_ref' => 'same-email@example.test', 'status' => 'ACTIVE',
        ]);
        $this->bindingId = Uuid::v7()->toRfc4122();
        DB::table('staff_external_identities')->insert([
            'id' => $this->bindingId, 'staff_user_id' => $this->staff->id,
            'issuer' => CognitoTokenFixture::ISSUER, 'subject' => CognitoTokenFixture::SUBJECT,
        ]);
        DB::unprepared((string) file_get_contents(base_path('database/grants/furaia_app.sql')));
        $this->asRuntime(static fn (): int => 0);
    }

    protected function tearDown(): void
    {
        if (isset($this->path) && is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function asRuntime(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback): mixed {
                DB::statement('SET LOCAL ROLE furaia_app');
                $row = DB::selectOne('SELECT current_user AS role');
                $this->assertNotNull($row);
                $this->assertSame('furaia_app', $row->role);

                return $callback();
            });
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    private function resolve(?string $token = null): ?StaffPrincipal
    {
        $token ??= CognitoTokenFixture::shared()->token();
        $identity = app(CognitoAccessTokenVerifier::class)->verify($token);
        if ($identity !== null) {
            $this->cognitoApi->response = ['UserAttributes' => [['Name' => 'sub', 'Value' => $identity->subject]]];
        }

        return $this->asRuntime(fn (): ?StaffPrincipal => app(ResolveCognitoStaffIdentity::class)->resolve($token));
    }

    public function test_cognito_failure_denies_resolution_and_recovery_rechecks_service(): void
    {
        $api = $this->cognitoApi;
        $this->assertNotNull($this->resolve());
        $api->failure = new \RuntimeException('Simulated revoked token or service outage');
        $this->assertNull($this->resolve());
        $api->failure = null;
        $this->assertNotNull($this->resolve());
        $this->assertSame(3, $api->calls);
    }

    public function test_disabled_session_check_denies_known_identity_without_aws_call(): void
    {
        config(['staff_cognito.session_check_enabled' => false]);
        $this->assertNull($this->resolve());
        $this->assertSame(0, $this->cognitoApi->calls);
    }

    public function test_invalid_signature_does_not_reach_cognito(): void
    {
        $this->assertNull($this->resolve('invalid-token'));
        $this->assertSame(0, $this->cognitoApi->calls);
    }

    public function test_cognito_subject_mismatch_denies_known_binding_under_runtime_role(): void
    {
        $this->cognitoApi->response = ['UserAttributes' => [['Name' => 'sub', 'Value' => '44444444-4444-4444-8444-444444444444']]];
        $this->assertNull($this->asRuntime(fn () => app(ResolveCognitoStaffIdentity::class)->resolve(CognitoTokenFixture::shared()->token())));
        $this->assertSame(1, $this->cognitoApi->calls);
    }

    public function test_registered_services_resolve_explicit_binding_under_runtime_role(): void
    {
        $this->assertInstanceOf(TrustedCognitoKeys::class, app(TrustedCognitoKeys::class));
        $this->assertInstanceOf(CognitoAccessTokenVerifier::class, app(CognitoAccessTokenVerifier::class));
        $principal = $this->resolve();
        $this->assertNotNull($principal);
        $this->assertSame($this->staff->id, $principal->staffUserId);
        $this->assertSame($this->bindingId, $principal->credentialId);
    }

    public function test_unknown_subject_cannot_auto_link_by_email_or_create_records(): void
    {
        $this->assertNull($this->resolve(CognitoTokenFixture::shared()->token([
            'sub' => '44444444-4444-4444-8444-444444444444',
            'email' => $this->staff->email_ref, 'email_verified' => true, 'cognito:groups' => ['ADMIN'],
        ])));
        $this->assertDatabaseCount('staff_users', 1);
        $this->assertDatabaseCount('staff_external_identities', 1);
        $this->assertDatabaseCount('staff_grants', 0);
    }

    public function test_current_staff_status_and_binding_revocation_are_rechecked(): void
    {
        $this->assertNotNull($this->resolve());
        foreach (['SUSPENDED', 'DISABLED'] as $status) {
            $this->staff->update(['status' => $status]);
            $this->assertNull($this->resolve());
        }
        $this->staff->update(['status' => 'ACTIVE']);
        $this->assertNotNull($this->resolve());
        DB::table('staff_external_identities')->where('id', $this->bindingId)->update(['revoked_at' => now()]);
        $this->assertNull($this->resolve());
    }

    public function test_valid_identity_and_admin_group_do_not_grant_permissions(): void
    {
        $principal = $this->resolve(CognitoTokenFixture::shared()->token(['cognito:groups' => ['ADMIN']]));
        $this->assertNotNull($principal);
        $decision = $this->asRuntime(fn () => app(StaffAuthorizationService::class)->authorize(
            $principal, new ResourceRef('adjustment', null, $this->tenant, $this->le), StaffAction::PROPOSE,
        ));
        $this->assertFalse($decision->allowed);
        $this->assertSame('NO_GRANT_IN_SCOPE', $decision->reason);
    }

    public function test_existing_grant_scope_and_revocation_still_control_actions(): void
    {
        $grant = StaffGrant::create([
            'staff_user_id' => $this->staff->id, 'role_code' => 'OPERATIONS_REVIEWER',
            'tenant_id' => $this->tenant, 'legal_entity_id' => $this->le, 'granted_at' => now(),
        ]);
        $principal = $this->resolve();
        $this->assertNotNull($principal);
        $resource = new ResourceRef('reconciliation_exception', null, $this->tenant, $this->le);
        $authorization = app(StaffAuthorizationService::class);
        $this->assertTrue($this->asRuntime(fn () => $authorization->authorize($principal, $resource, StaffAction::VIEW))->allowed);
        $other = new ResourceRef('reconciliation_exception', null, '99999999-9999-7999-8999-999999999999', $this->le);
        $this->assertFalse($this->asRuntime(fn () => $authorization->authorize($principal, $other, StaffAction::VIEW))->allowed);
        $this->assertFalse($this->asRuntime(fn () => $authorization->authorize($principal, $resource, StaffAction::RESOLVE))->allowed);
        $grant->update(['revoked_at' => now()]);
        $this->assertFalse($this->asRuntime(fn () => $authorization->authorize($principal, $resource, StaffAction::VIEW))->allowed);
    }

    public function test_invalid_or_stale_keys_cannot_resolve_a_known_binding(): void
    {
        $this->assertNull($this->resolve(CognitoTokenFixture::shared()->token(['token_use' => 'id'])));
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle(time() - 3601));
        $this->assertNull($this->resolve());
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle());
        $this->assertNotNull($this->resolve());
    }

    /** @return iterable<string, array{string}> */
    public static function mutations(): iterable
    {
        yield 'insert' => ['insert'];
        yield 'update' => ['update'];
        yield 'delete' => ['delete'];
    }

    #[DataProvider('mutations')]
    public function test_runtime_cannot_provision_rebind_revoke_or_delete(string $mutation): void
    {
        try {
            $this->asRuntime(function () use ($mutation): void {
                $query = DB::table('staff_external_identities');
                match ($mutation) {
                    'insert' => $query->insert(['staff_user_id' => $this->staff->id, 'issuer' => CognitoTokenFixture::ISSUER, 'subject' => '44444444-4444-4444-8444-444444444444']),
                    'update' => $query->where('id', $this->bindingId)->update(['revoked_at' => now()]),
                    'delete' => $query->where('id', $this->bindingId)->delete(),
                    default => throw new \LogicException('Unknown test mutation.'),
                };
            });
            $this->fail('Runtime identity mutation unexpectedly succeeded.');
        } catch (QueryException $error) {
            $this->assertSame('42501', $error->errorInfo[0] ?? null);
        }
        $this->assertNotNull($this->resolve());
    }

    public function test_binding_identity_is_immutable_and_revocation_is_final(): void
    {
        foreach (['issuer' => 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_OtherPool', 'subject' => '44444444-4444-4444-8444-444444444444', 'id' => Uuid::v7()->toRfc4122(), 'staff_user_id' => Uuid::v7()->toRfc4122(), 'created_at' => now()->addHour()->format('Y-m-d H:i:sP')] as $field => $value) {
            $this->constraintFailure(fn () => DB::table('staff_external_identities')->where('id', $this->bindingId)->update([$field => $value]), '23514');
        }
        $this->constraintFailure(fn () => DB::table('staff_external_identities')->where('id', $this->bindingId)->delete(), '23514');
        DB::table('staff_external_identities')->where('id', $this->bindingId)->update(['revoked_at' => now()]);
        $this->constraintFailure(fn () => DB::table('staff_external_identities')->where('id', $this->bindingId)->update(['revoked_at' => null]), '23514');
        $this->assertNull($this->resolve());
    }

    public function test_duplicate_binding_unknown_staff_and_invalid_issuer_are_rejected(): void
    {
        $row = ['staff_user_id' => $this->staff->id, 'issuer' => CognitoTokenFixture::ISSUER, 'subject' => CognitoTokenFixture::SUBJECT];
        $this->constraintFailure(fn () => DB::table('staff_external_identities')->insert($row), '23505');
        $this->constraintFailure(fn () => DB::table('staff_external_identities')->insert(array_replace($row, ['subject' => '44444444-4444-4444-8444-444444444444'])), '23505');
        $this->constraintFailure(fn () => DB::table('staff_external_identities')->insert(array_replace($row, ['staff_user_id' => Uuid::v7()->toRfc4122(), 'subject' => '44444444-4444-4444-8444-444444444444'])), '23503');
        $this->constraintFailure(fn () => DB::table('staff_external_identities')->insert(array_replace($row, ['issuer' => 'https://evil.example.test'])), '23514');
    }

    public function test_supervised_replacement_keeps_local_actor_and_old_binding_revoked(): void
    {
        $replacementSubject = '44444444-4444-4444-8444-444444444444';
        DB::table('staff_external_identities')->where('id', $this->bindingId)->update(['revoked_at' => now()]);
        $replacementId = Uuid::v7()->toRfc4122();
        DB::table('staff_external_identities')->insert([
            'id' => $replacementId, 'staff_user_id' => $this->staff->id,
            'issuer' => CognitoTokenFixture::ISSUER, 'subject' => $replacementSubject,
        ]);
        $this->assertNull($this->resolve());
        $replacement = $this->resolve(CognitoTokenFixture::shared()->token(['sub' => $replacementSubject]));
        $this->assertNotNull($replacement);
        $this->assertSame($this->staff->id, $replacement->staffUserId);
        $this->assertSame($replacementId, $replacement->credentialId);
        $this->assertDatabaseCount('staff_users', 1);
        $this->assertDatabaseCount('staff_external_identities', 2);
    }

    public function test_http_cognito_identity_rechecks_session_and_binding_under_runtime_role(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito', 'app.debug' => false,
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
        ]);
        Route::middleware('staff.auth')->get('/test/staff-identity', function (Request $request) {
            $principal = $request->attributes->get('staff_principal');
            $this->assertInstanceOf(StaffPrincipal::class, $principal);

            return response()->json(['staff_user_id' => $principal->staffUserId, 'binding_id' => $principal->credentialId]);
        });
        $this->cognitoApi->response = ['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]];
        $token = CognitoTokenFixture::shared()->token();
        $call = fn () => $this->asRuntime(fn () => $this->withHeaders([
            'Authorization' => 'Bearer '.$token, 'X-Request-Id' => 'cognito-http-test',
        ])->getJson('/test/staff-identity'));
        $call()->assertOk()->assertExactJson(['staff_user_id' => $this->staff->id, 'binding_id' => $this->bindingId]);
        $this->cognitoApi->failure = new \RuntimeException('SECRET upstream details');
        $call()->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->cognitoApi->failure = null;
        $call()->assertOk();
        $this->staff->update(['status' => 'DISABLED']);
        $call()->assertStatus(401);
        $this->staff->update(['status' => 'ACTIVE']);
        DB::table('staff_external_identities')->where('id', $this->bindingId)->update(['revoked_at' => now()]);
        $call()->assertStatus(401);
        $this->assertSame(5, $this->cognitoApi->calls);
        $this->assertDatabaseCount('staff_credentials', 0);
    }

    public function test_http_identity_requires_current_local_scoped_permission(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito', 'app.debug' => false,
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
        ]);
        Route::middleware('staff.auth')->get('/test/scoped-staff', function (Request $request) {
            $principal = $request->attributes->get('staff_principal');
            $this->assertInstanceOf(StaffPrincipal::class, $principal);
            $decision = app(StaffAuthorizationService::class)->authorize(
                $principal, new ResourceRef('reconciliation_exception', null, $this->tenant, $this->le), StaffAction::VIEW,
            );

            return response()->json(['allowed' => $decision->allowed], $decision->allowed ? 200 : 403);
        });
        $this->cognitoApi->response = ['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]];
        $token = CognitoTokenFixture::shared()->token(['cognito:groups' => ['ADMIN']]);
        $call = fn () => $this->asRuntime(fn () => $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/test/scoped-staff'));
        $call()->assertStatus(403);
        $grant = StaffGrant::create([
            'staff_user_id' => $this->staff->id, 'role_code' => 'OPERATIONS_REVIEWER',
            'tenant_id' => '99999999-9999-7999-8999-999999999999', 'legal_entity_id' => $this->le, 'granted_at' => now(),
        ]);
        $call()->assertStatus(403);
        $grant->update(['tenant_id' => $this->tenant]);
        $call()->assertOk()->assertJsonPath('allowed', true);
        $grant->update(['revoked_at' => now()]);
        $call()->assertStatus(403);
        $this->assertSame(4, $this->cognitoApi->calls);
    }

    public function test_http_wrong_token_and_stale_keys_deny_before_session_call(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito', 'app.debug' => false,
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
        ]);
        Route::middleware('staff.auth')->get('/test/staff-key-boundary', fn () => response()->json(['authenticated' => true]));
        $call = fn (string $token) => $this->asRuntime(fn () => $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/test/staff-key-boundary'));
        $fixture = CognitoTokenFixture::shared();
        $this->cognitoApi->response = ['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]];
        foreach ([['token_use' => 'id'], ['client_id' => 'otherclient'], ['exp' => time() - 1], ['scope' => 'openid']] as $claims) {
            $call($fixture->token($claims))->assertStatus(401);
        }
        file_put_contents($this->path, $fixture->bundle(time() - 3601));
        $call($fixture->token())->assertStatus(401);
        $this->assertSame(0, $this->cognitoApi->calls);
        file_put_contents($this->path, $fixture->bundle());
        $call($fixture->token())->assertOk();
        $this->assertSame(1, $this->cognitoApi->calls);
    }

    private function enableReviewer(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'app.debug' => false, 'staff_reviewer.enabled' => true,
            'staff_reviewer.origin' => 'https://review.furaia.co.za',
            'staff_reviewer.cognito_origin' => 'https://furaia-staging.auth.af-south-1.amazoncognito.com',
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito',
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
        ]);
        $this->cognitoApi->response = ['UserAttributes' => [['Name' => 'sub', 'Value' => CognitoTokenFixture::SUBJECT]]];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return TestResponse<Response>
     */
    private function reviewerCall(array $claims = [], string $nonce = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', bool $refreshed = false): TestResponse
    {
        $fixture = CognitoTokenFixture::shared();
        $id = $fixture->token(array_replace(['token_use' => 'id', 'aud' => CognitoTokenFixture::CLIENT, 'nonce' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'], $claims));

        return $this->asRuntime(fn () => $this->withHeaders([
            'Authorization' => 'Bearer '.$fixture->token(), 'X-Request-Id' => 'reviewer-runtime-test',
        ])->postJson('https://review.furaia.co.za/staff/reviewer/identity', [
            'id_token' => $id, 'nonce' => $nonce, 'refreshed' => $refreshed,
        ]));
    }

    public function test_reviewer_identity_checks_signed_id_nonce_access_subject_and_local_binding_under_runtime_role(): void
    {
        $this->enableReviewer();
        $response = $this->reviewerCall();
        $response->assertOk()->assertJsonPath('staff_user_id', $this->staff->id);
        $this->assertSame(['staff_user_id', 'expires_at'], array_keys($response->json()));
        foreach ([['aud' => 'otherclient'], ['sub' => '44444444-4444-4444-8444-444444444444'], ['token_use' => 'access'], ['exp' => time() - 1]] as $claims) {
            $this->reviewerCall($claims)->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
        $this->reviewerCall(nonce: str_repeat('b', 43))->assertUnauthorized();
        $this->reviewerCall(['nonce' => str_repeat('b', 43)], refreshed: true)->assertUnauthorized();
        $this->assertSame(7, $this->cognitoApi->calls);
        $this->assertDatabaseCount('staff_credentials', 0);
        $this->assertDatabaseCount('staff_grants', 0);
    }

    public function test_reviewer_rechecks_remote_session_and_local_staff_status_on_every_request(): void
    {
        $this->enableReviewer();
        $this->reviewerCall()->assertOk();
        $this->cognitoApi->failure = new \RuntimeException('SECRET upstream error');
        $this->reviewerCall()->assertUnauthorized()->assertDontSee('SECRET');
        $this->cognitoApi->failure = null;
        $this->reviewerCall()->assertOk();
        $this->staff->update(['status' => 'DISABLED']);
        $this->reviewerCall()->assertUnauthorized();
        $this->staff->update(['status' => 'ACTIVE']);
        DB::table('staff_external_identities')->where('id', $this->bindingId)->update(['revoked_at' => now()]);
        $this->reviewerCall()->assertUnauthorized();
        $this->assertSame(5, $this->cognitoApi->calls);
    }

    public function test_reviewer_rejects_stale_trust_before_remote_session_and_recovers_from_new_bundle(): void
    {
        $this->enableReviewer();
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle(time() - 3601));
        $this->reviewerCall()->assertUnauthorized();
        $this->assertSame(0, $this->cognitoApi->calls);
        file_put_contents($this->path, CognitoTokenFixture::shared()->bundle());
        $this->reviewerCall()->assertOk();
        config(['staff_reviewer.enabled' => false]);
        $this->reviewerCall()->assertNotFound();
        $this->assertSame(1, $this->cognitoApi->calls);
    }

    private function constraintFailure(callable $callback, string $sqlState): void
    {
        try {
            DB::transaction(fn (): mixed => $callback());
            $this->fail('Expected database constraint failure.');
        } catch (QueryException $error) {
            $this->assertSame($sqlState, $error->errorInfo[0] ?? null);
        }
    }
}
