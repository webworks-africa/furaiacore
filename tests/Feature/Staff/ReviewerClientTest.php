<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Tests\Support\CognitoTokenFixture;
use Tests\TestCase;

final class ReviewerClientTest extends TestCase
{
    private const ORIGIN = 'https://review.furaia.co.za';

    private function enable(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'app.debug' => false, 'staff_reviewer.enabled' => true, 'staff_reviewer.origin' => self::ORIGIN,
            'staff_reviewer.cognito_origin' => 'https://furaia-staging.auth.af-south-1.amazoncognito.com',
            'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito',
            'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
            'staff_cognito.session_check_enabled' => true, 'staff_cognito.issuer' => CognitoTokenFixture::ISSUER,
            'staff_cognito.client_id' => CognitoTokenFixture::CLIENT,
        ]);
    }

    public function test_default_disabled_routes_never_expose_client_or_configuration(): void
    {
        config(['staff_reviewer.enabled' => false]);
        foreach (['/staff/reviewer', '/staff/callback?code=SECRET', '/staff/signed-out', '/staff/reviewer/config', '/staff/reviewer/assets/core.mjs'] as $path) {
            $this->get(self::ORIGIN.$path)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_staging_page_assets_configuration_and_response_policies(): void
    {
        $this->enable();
        foreach (['/staff/reviewer', '/staff/callback?code=SECRET', '/staff/signed-out'] as $path) {
            $response = $this->get(self::ORIGIN.$path);
            $response->assertOk()->assertSee('Furaia')->assertDontSee('SECRET');
            $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
            $csp = $response->headers->get('Content-Security-Policy');
            $this->assertIsString($csp);
            $this->assertStringContainsString("default-src 'none'", $csp);
            $this->assertStringContainsString("frame-ancestors 'none'", $csp);
            $this->assertStringNotContainsString('unsafe-inline', $csp);
            $response->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->get(self::ORIGIN.'/staff/reviewer/config')->assertOk()->assertExactJson([
            'origin' => self::ORIGIN, 'cognitoOrigin' => 'https://furaia-staging.auth.af-south-1.amazoncognito.com',
            'issuer' => CognitoTokenFixture::ISSUER, 'clientId' => CognitoTokenFixture::CLIENT,
        ]);
        foreach (['core.mjs', 'reviewer.mjs', 'reviewer.css'] as $asset) {
            $this->get(self::ORIGIN.'/staff/reviewer/assets/'.$asset)->assertOk();
        }
        $this->get(self::ORIGIN.'/staff/reviewer/assets/.env')->assertNotFound();
    }

    public function test_every_activation_dependency_and_exact_host_are_required(): void
    {
        foreach ([
            ['app.debug' => true], ['staff_reviewer.enabled' => false], ['staff_auth.enabled' => false],
            ['staff_auth.driver' => 'synthetic'], ['staff_cognito.session_transport' => 'sdk'],
            ['staff_cognito.session_broker_enabled' => false], ['staff_cognito.session_check_enabled' => false],
            ['staff_reviewer.origin' => self::ORIGIN.':443'], ['staff_reviewer.cognito_origin' => 'https://evil.co.za'],
            ['staff_cognito.client_id' => ''], ['staff_cognito.issuer' => 'https://evil.co.za'],
        ] as $settings) {
            $this->enable();
            config($settings);
            $this->get(self::ORIGIN.'/staff/reviewer')->assertNotFound();
        }
        $this->enable();
        $this->get('https://other.furaia.co.za/staff/reviewer')->assertNotFound();
        $this->app->instance('env', 'production');
        $this->get(self::ORIGIN.'/staff/reviewer')->assertNotFound();
    }

    public function test_identity_requires_a_bearer_and_never_accepts_query_or_cookie_tokens(): void
    {
        $this->enable();
        $this->postJson(self::ORIGIN.'/staff/reviewer/identity?token=SECRET', ['id_token' => 'SECRET', 'nonce' => str_repeat('a', 43)])
            ->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED')->assertDontSee('SECRET');
    }
}
