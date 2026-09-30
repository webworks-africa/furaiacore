<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Domain\Governance\Services\DefaultMoneyWritesGate;
use Domain\Governance\Sources\RedisBackedFlagSource;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Infrastructure\Governance\RedisFlagSnapshotStore;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

final class RedisSnapshotValidationTest extends TestCase
{
    private Connection $redis;

    private string $snapshotKey;

    private string $leaseKey;

    private string $flagKey = 'furaia.money_writes_enabled';

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->redis = Redis::connection('governance');
            $this->redis->command('ping');
        } catch (Throwable $e) {
            $this->markTestSkipped('Real Redis required: '.$e->getMessage());
        }

        $prefix = 'test:snapshot-validation:'.Str::uuid()->toString().':';
        $this->snapshotKey = $prefix.'snapshot';
        $this->leaseKey = $prefix.'lease';
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->redis, $this->snapshotKey, $this->leaseKey)) {
                $this->redis->command('del', [$this->snapshotKey, $this->leaseKey]);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function store(): RedisFlagSnapshotStore
    {
        $connection = $this->redis;

        return new RedisFlagSnapshotStore(
            connection: static fn (): Connection => $connection,
            snapshotKey: $this->snapshotKey,
            leaseKey: $this->leaseKey,
        );
    }

    /**
     * @param  array<string, string>  $record
     */
    private function writeRecord(array $record): void
    {
        $this->redis->command('hmset', [$this->snapshotKey, $record]);
    }

    /**
     * @return array<string, string>
     */
    private function validRecord(): array
    {
        return [
            'key' => $this->flagKey,
            'value' => '1',
            'available' => '1',
            'refreshed_at' => (string) time(),
        ];
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function invalidRecords(): array
    {
        return [
            'missing key' => ['key', null],
            'wrong key' => ['key', 'another.money_flag'],
            'missing value' => ['value', null],
            'invalid value' => ['value', 'yes'],
            'missing available' => ['available', null],
            'invalid available' => ['available', 'true'],
            'unavailable' => ['available', '0'],
            'missing timestamp' => ['refreshed_at', null],
            'fractional timestamp' => ['refreshed_at', '1.5'],
            'exponent timestamp' => ['refreshed_at', '1e9'],
            'negative timestamp' => ['refreshed_at', '-1'],
            'leading zero timestamp' => ['refreshed_at', '01700000000'],
            'whitespace timestamp' => ['refreshed_at', ' 1700000000'],
            'overflow timestamp' => ['refreshed_at', '999999999999999999999999'],
        ];
    }

    #[DataProvider('invalidRecords')]
    public function test_invalid_record_is_unavailable_and_cannot_authorize(string $field, ?string $replacement): void
    {
        $record = $this->validRecord();

        if ($replacement === null) {
            unset($record[$field]);
        } else {
            $record[$field] = $replacement;
        }

        $this->writeRecord($record);
        $store = $this->store();
        $snapshot = $store->current($this->flagKey);

        $this->assertFalse($snapshot->available);
        $this->assertFalse($snapshot->value);
        $this->assertSame($this->flagKey, $snapshot->key);

        $gate = new DefaultMoneyWritesGate(
            source: new RedisBackedFlagSource($store, $this->flagKey),
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();
        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_GATE_UNAVAILABLE', $decision->code);
    }

    public function test_valid_false_is_disabled_instead_of_unavailable(): void
    {
        $record = $this->validRecord();
        $record['value'] = '0';
        $this->writeRecord($record);
        $store = $this->store();

        $this->assertTrue($store->current($this->flagKey)->available);

        $gate = new DefaultMoneyWritesGate(
            source: new RedisBackedFlagSource($store, $this->flagKey),
            maxAgeSeconds: 90,
        );

        $decision = $gate->check();
        $this->assertFalse($decision->allowed);
        $this->assertSame('MONEY_WRITES_DISABLED', $decision->code);
    }

    public function test_valid_true_authorizes_without_rewriting_validation_time(): void
    {
        $record = $this->validRecord();
        $this->writeRecord($record);
        $store = $this->store();

        $gate = new DefaultMoneyWritesGate(
            source: new RedisBackedFlagSource($store, $this->flagKey),
            maxAgeSeconds: 90,
        );

        $this->assertTrue($gate->check()->allowed);
        $this->assertSame((int) $record['refreshed_at'], $store->current($this->flagKey)->refreshedAt->getTimestamp());
        $this->assertSame($record, $this->redis->command('hgetall', [$this->snapshotKey]));
    }
}
