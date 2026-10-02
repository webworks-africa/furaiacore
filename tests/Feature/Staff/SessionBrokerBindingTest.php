<?php

declare(strict_types=1);

namespace Tests\Feature\Staff;

use Infrastructure\Staff\Contracts\CognitoUserApi;
use Infrastructure\Staff\LambdaCognitoUserApi;
use Infrastructure\Staff\SdkCognitoUserApi;
use RuntimeException;
use Tests\TestCase;

final class SessionBrokerBindingTest extends TestCase
{
    public function test_existing_direct_binding_and_disabled_session_default_are_preserved(): void
    {
        config(['staff_cognito.session_transport' => 'direct']);
        $this->assertInstanceOf(SdkCognitoUserApi::class, app(CognitoUserApi::class));
        $this->assertFalse(config('staff_cognito.session_check_enabled'));
        $this->assertFalse(config('staff_cognito.session_broker_enabled'));
    }

    public function test_unknown_transport_fails_instead_of_falling_back_to_public_cognito(): void
    {
        config(['staff_cognito.session_transport' => 'unknown']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown staff session transport.');
        app(CognitoUserApi::class);
    }

    public function test_real_broker_binding_is_guarded_and_uses_workload_client_without_fetching(): void
    {
        $relative = getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');
        $full = getenv('AWS_CONTAINER_CREDENTIALS_FULL_URI');
        putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=/v2/credentials/test-role');
        putenv('AWS_CONTAINER_CREDENTIALS_FULL_URI');
        $this->app->instance('env', 'staging');
        config([
            'app.debug' => false,
            'staff_cognito.session_transport' => 'broker',
            'staff_cognito.session_broker_enabled' => true,
            'staff_cognito.session_broker_account' => '123456789012',
            'staff_cognito.session_broker_arn' => 'arn:aws:lambda:af-south-1:123456789012:function:furaia-staff-session-123456789012-af-south-1',
        ]);
        try {
            $this->assertInstanceOf(LambdaCognitoUserApi::class, app(CognitoUserApi::class));
            $this->assertFalse(config('staff_cognito.session_check_enabled'));
            config(['staff_cognito.session_broker_enabled' => false]);
            $this->app->forgetInstance(CognitoUserApi::class);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Enabled staging and ECS workload credentials');
            app(CognitoUserApi::class);
        } finally {
            putenv($relative === false ? 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI' : 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI='.$relative);
            putenv($full === false ? 'AWS_CONTAINER_CREDENTIALS_FULL_URI' : 'AWS_CONTAINER_CREDENTIALS_FULL_URI='.$full);
        }
    }
}
