<?php

declare(strict_types=1);

namespace Tests;

use Domain\Identity\Models\Customer;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\Services\IssueSandboxToken;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Mockery;

abstract class TestCase extends BaseTestCase
{
    protected string $testTenantId = '00000000-0000-7000-8000-000000000002';

    protected string $testPrincipalId = '00000000-0000-7000-8000-000000000001';

    /**
     * Release Mockery mocks after each test.
     *
     * Every test that calls Log::spy() or creates a Mockery mock
     * registers it with Mockery's global container. Without this
     * cleanup, the mocks and their recorded calls accumulate for the
     * lifetime of the PHP process, and a test class with many tests
     * exhausts the CLI memory limit. The class_exists guard keeps the
     * base test working if Mockery is ever removed from require-dev.
     */
    protected function tearDown(): void
    {
        if (class_exists(Mockery::class)) {
            Mockery::close();
        }

        parent::tearDown();
    }

    protected function authenticateAsCustomer(): string
    {
        $le = LegalEntity::query()->firstOrFail();

        $existing = Customer::query()->find($this->testPrincipalId);

        if ($existing === null) {
            Customer::query()->create([
                'id' => $this->testPrincipalId,
                'legal_entity_id' => $le->id,
                'tenant_id' => $this->testTenantId,
                'identity_ref' => 'test-principal-1',
                'state' => 'NOT_STARTED',
                'risk_tier' => 'UNASSESSED',
                'kyc_version' => 'none',
            ]);
        }

        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: $this->testPrincipalId,
            tenantId: $this->testTenantId,
            label: 'test',
            ttlHours: 1,
        );

        return $issued['token'];
    }

    /**
     * @return array<string, string>
     */
    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    protected function authenticateAsCustomerInTenant(string $tenantId): string
    {
        $le = LegalEntity::query()->firstOrFail();

        $issued = app(IssueSandboxToken::class)->issue(
            subjectKind: 'CUSTOMER',
            subjectId: '00000000-0000-7000-8000-0000000000'.substr($tenantId, -2),
            tenantId: $tenantId,
            label: 'cross-tenant-test',
            ttlHours: 1,
        );

        return $issued['token'];
    }
}
