<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Contracts\GovernanceNotificationTransport;
use Illuminate\Testing\PendingCommand;
use RuntimeException;
use Tests\TestCase;

final class GovernanceSnsProbeTest extends TestCase
{
    private FakeProbeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = new FakeProbeTransport;
        $this->app->instance(GovernanceNotificationTransport::class, $this->transport);
    }

    /** @param array<string, mixed> $parameters */
    private function probe(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('governance:sns-probe', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function enableStaging(): void
    {
        $this->app->instance('env', 'staging');
        config(['governance_notifications.staging_probe_enabled' => true]);
    }

    public function test_default_command_does_not_call_transport(): void
    {
        $this->probe()->assertExitCode(0);
        $this->assertSame(0, $this->transport->checks);
        $this->assertSame([], $this->transport->sent);
    }

    public function test_send_outside_staging_is_denied(): void
    {
        config(['governance_notifications.staging_probe_enabled' => true]);
        $this->probe(['--send' => true])->assertExitCode(1);
        $this->assertSame(0, $this->transport->checks);
    }

    public function test_disabled_staging_does_not_call_transport(): void
    {
        $this->app->instance('env', 'staging');
        config(['governance_notifications.staging_probe_enabled' => false]);
        $this->probe(['--send' => true])->assertExitCode(1);
        $this->assertSame(0, $this->transport->checks);
    }

    public function test_unconfirmed_email_prevents_publication(): void
    {
        $this->enableStaging();
        $this->transport->confirmed = false;
        $this->probe([
            '--send' => true, '--email' => 'ops@example.test', '--reference' => 'C32_004',
        ])->assertExitCode(1);
        $this->assertSame(1, $this->transport->checks);
        $this->assertSame([], $this->transport->sent);
    }

    public function test_explicit_confirmed_staging_probe_uses_transport(): void
    {
        $this->enableStaging();
        $this->probe([
            '--send' => true, '--email' => 'ops@example.test', '--reference' => 'C32_005',
        ])->expectsOutputToContain('Acceptance alone is not delivery evidence.')->assertExitCode(0);
        $this->assertSame(['C32_005'], $this->transport->sent);
    }

    public function test_failed_publish_returns_failure(): void
    {
        $this->enableStaging();
        $this->transport->fail = true;
        $this->probe([
            '--send' => true, '--email' => 'ops@example.test', '--reference' => 'C32_006',
        ])->assertExitCode(1);
    }

    public function test_invalid_arguments_make_no_transport_calls(): void
    {
        $this->enableStaging();
        $this->probe([
            '--send' => true, '--email' => 'invalid', '--reference' => 'invalid reference',
        ])->assertExitCode(1);
        $this->assertSame(0, $this->transport->checks);
    }

    public function test_real_binding_is_disabled_locally(): void
    {
        $this->app->forgetInstance(GovernanceNotificationTransport::class);
        $this->expectException(RuntimeException::class);
        app(GovernanceNotificationTransport::class);
    }
}

final class FakeProbeTransport implements GovernanceNotificationTransport
{
    public int $checks = 0;

    public bool $confirmed = true;

    public bool $fail = false;

    /** @var list<string> */
    public array $sent = [];

    public function hasConfirmedEmail(string $email): bool
    {
        $this->checks++;

        return $this->confirmed;
    }

    public function sendProbe(string $reference): string
    {
        if ($this->fail) {
            throw new RuntimeException('simulated publish failure');
        }

        $this->sent[] = $reference;

        return 'fake-message-id';
    }
}
