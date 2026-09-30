<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Services\DefaultMoneyWritesGate;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeFlagSource;
use Tests\TestCase;

final class GovernanceAlarmTelemetryTest extends TestCase
{
    public function test_unavailable_decision_emits_one_canonical_event(): void
    {
        $log = Log::spy();
        $source = new FakeFlagSource;
        $source->setUnavailable();
        $source->failRefresh();
        $decision = (new DefaultMoneyWritesGate($source, 90))->check();

        $this->assertFalse($decision->allowed);
        $log->shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => $message === 'governance.money_writes_gate.unavailable'
        )->once();
    }

    public function test_stale_refresh_emits_one_canonical_event(): void
    {
        $log = Log::spy();
        $source = new FakeFlagSource;
        $source->setStale(true, 200);
        $source->refreshWillReturn(true, 200);
        $this->assertFalse((new DefaultMoneyWritesGate($source, 90))->check()->allowed);
        $log->shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => $message === 'governance.money_writes_gate.unavailable'
        )->once();
    }

    public function test_intentionally_disabled_gate_is_not_unavailability(): void
    {
        $log = Log::spy();
        $source = new FakeFlagSource;
        $source->setFresh(false);
        $decision = (new DefaultMoneyWritesGate($source, 90))->check();
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_alarm_log_failure_does_not_change_denial(): void
    {
        Log::shouldReceive('warning')->with('governance.money_writes_gate.refresh_still_stale', \Mockery::type('array'))->once();
        Log::shouldReceive('warning')->with('governance.money_writes_gate.unavailable', \Mockery::type('array'))
            ->once()->andThrow(new \RuntimeException('log sink failed'));
        $source = new FakeFlagSource;
        $source->setUnavailable();
        $source->refreshWillReturnUnavailable();
        $decision = (new DefaultMoneyWritesGate($source, 90))->check();
        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_alarm_template_uses_existing_topic_and_disabled_actions(): void
    {
        $raw = file_get_contents(base_path('infrastructure/cloudformation/governance-alarms.json'));
        $this->assertIsString($raw);
        /** @var array{Parameters: array<string, array<string, mixed>>, Resources: array<string, array{Type: string, Properties: array<string, mixed>}>} $template */
        $template = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('false', $template['Parameters']['EnableActions']['Default']);
        $this->assertSame(5, $template['Parameters']['GateThreshold']['Default']);
        $this->assertSame(1, $template['Parameters']['FreshnessThreshold']['Default']);
        $this->assertCount(4, $template['Resources']);

        foreach ($template['Resources'] as $resource) {
            $this->assertContains($resource['Type'], ['AWS::Logs::MetricFilter', 'AWS::CloudWatch::Alarm']);

            if ($resource['Type'] === 'AWS::CloudWatch::Alarm') {
                $this->assertSame([['Ref' => 'NotificationTopicArn']], $resource['Properties']['AlarmActions']);
                $this->assertSame(300, $resource['Properties']['Period']);
                $this->assertSame('notBreaching', $resource['Properties']['TreatMissingData']);
            }
        }
    }
}
