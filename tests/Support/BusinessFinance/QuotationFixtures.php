<?php

declare(strict_types=1);

namespace Tests\Support\BusinessFinance;

use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Domain\BusinessFinance\Services\QuotationService;
use Domain\Identity\Models\LegalEntity;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

trait QuotationFixtures
{
    private string $business;

    private string $buyer;

    private string $token;

    private function prepareQuotes(): void
    {
        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->token = $this->authenticateAsCustomer();
        $this->business = Uuid::v7()->toRfc4122();
        $this->buyer = Uuid::v7()->toRfc4122();
        DB::table('bf_businesses')->insert(['id' => $this->business, 'tenant_id' => $this->testTenantId,
            'legal_entity_id' => LegalEntity::query()->firstOrFail()->id, 'owner_customer_id' => $this->testPrincipalId,
            'environment' => 'SANDBOX', 'state' => 'ACTIVE']);
        DB::table('bf_memberships')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId,
            'customer_id' => $this->testPrincipalId, 'state' => 'ACTIVE',
            'permissions' => '["finance.view","documents.draft","documents.issue"]']);
        DB::table('bf_contacts')->insert(['id' => $this->buyer, 'business_id' => $this->business,
            'tenant_id' => $this->testTenantId, 'content' => '{"name":"Original buyer","delivery_preference":"NONE"}']);
        DB::table('bf_settings')->insert(['business_id' => $this->business, 'tenant_id' => $this->testTenantId,
            'content' => '{"display_name":"Original seller","tax_rules":[{"id":"EXAMPLE","label":"Configured example","rate_percent":"16"}]}']);
    }

    /** @return array<string, mixed> */
    private function draftInput(): array
    {
        return ['contact_id' => $this->buyer, 'currency' => 'KES', 'valid_until' => now()->utc()->addDay()->format('Y-m-d\TH:i:s\Z'),
            'terms' => 'Synthetic terms', 'lines' => [['description' => 'Service', 'quantity' => '1.5', 'unit_minor' => '101', 'discount_percent' => '10', 'tax_rule_id' => 'EXAMPLE']]];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function command(string $action, ?string $id, array $input, string $key): array
    {
        return app(QuotationService::class)->mutate(new SandboxPrincipal('CUSTOMER', $this->testPrincipalId, $this->testTenantId),
            $this->business, $action, $id, $input, $key);
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/businesses/'.$this->business.'/finance/quotations'.$suffix;
    }

    /** @return array<string, string> */
    private function headers(string $key = 'quote-key'): array
    {
        return [...$this->bearer($this->token), 'Idempotency-Key' => $key];
    }
}
