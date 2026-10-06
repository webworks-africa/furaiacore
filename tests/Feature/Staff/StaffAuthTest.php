<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Domain\Staff\Models\StaffCredential;
use Domain\Staff\Models\StaffUser;
use Domain\Staff\Services\IssueStaffCredential;
use Domain\Staff\Services\ResolveStaffCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;

final class StaffAuthTest extends TestCase
{
    use RefreshDatabase;

    private StaffUser $staff;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = StaffUser::create([
            'id' => Uuid::v7()->toRfc4122(),
            'display_name' => 'Alice Reviewer',
            'email_ref' => 'alice@example.test',
            'status' => 'ACTIVE',
        ]);

        $issued = app(IssueStaffCredential::class)->issue(
            staffUserId: $this->staff->id,
            label: 'test',
            ttlHours: 1,
        );

        $this->token = $issued['token'];
    }

    public function test_existing_synthetic_http_driver_resolves_and_cognito_never_falls_back(): void
    {
        config(['staff_auth.enabled' => true, 'staff_auth.driver' => 'synthetic']);
        Route::middleware('staff.auth')->get('/test/synthetic-staff', function (Request $request) {
            $principal = $request->attributes->get('staff_principal');

            return response()->json(['staff_user_id' => $principal->staffUserId]);
        });
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])
            ->getJson('/test/synthetic-staff')->assertOk()->assertJsonPath('staff_user_id', $this->staff->id);
        $this->app->instance('env', 'staging');
        config([
            'staff_auth.driver' => 'cognito', 'app.debug' => false,
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
            'staff_cognito.session_check_enabled' => true,
        ]);
        $this->getJson('/test/synthetic-staff')->assertStatus(401);
        config(['staff_auth.driver' => 'unknown']);
        $this->getJson('/test/synthetic-staff')->assertStatus(401);
    }

    public function test_missing_staff_token_is_rejected(): void
    {
        // Route uses the staff.auth middleware. Use a probe route in the app
        // or assert via the middleware directly.
        $this->assertFalse(
            app(ResolveStaffCredential::class)->resolve('') !== null
        );
    }

    public function test_valid_staff_token_resolves(): void
    {
        $principal = app(ResolveStaffCredential::class)->resolve($this->token);

        $this->assertNotNull($principal);
        $this->assertSame($this->staff->id, $principal->staffUserId);
    }

    public function test_revoked_staff_credential_is_rejected(): void
    {
        StaffCredential::query()->update(['revoked_at' => now()]);

        $principal = app(ResolveStaffCredential::class)->resolve($this->token);

        $this->assertNull($principal);
    }

    public function test_expired_staff_credential_is_rejected(): void
    {
        StaffCredential::query()->update(['expires_at' => now()->subMinute()]);

        $principal = app(ResolveStaffCredential::class)->resolve($this->token);

        $this->assertNull($principal);
    }

    public function test_suspended_staff_user_cannot_resolve(): void
    {
        $this->staff->status = 'SUSPENDED';
        $this->staff->save();

        $principal = app(ResolveStaffCredential::class)->resolve($this->token);

        $this->assertNull($principal);
    }
}
