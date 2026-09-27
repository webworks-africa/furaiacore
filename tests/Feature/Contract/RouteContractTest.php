<?php

declare(strict_types=1);

namespace Tests\Feature\Contract;

use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LegalEntitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RouteContractTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(LegalEntitySeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);

        $this->token = $this->authenticateAsCustomer();
    }

    public function test_unimplemented_methods_and_missing_headers_return_envelope(): void
    {
        $routes = [
            ['POST', '/api/v1/transfers/internal'],
            ['POST', '/api/v1/payouts'],
            ['POST', '/api/v1/collections'],
        ];

        foreach ($routes as [$method, $uri]) {
            $response = $this->json($method, $uri, [], $this->bearer($this->token));

            $this->assertNotNull(
                $response->headers->get('X-Request-Id'),
                "Response to {$method} {$uri} is missing X-Request-Id header."
            );

            $this->assertTrue(
                in_array($response->status(), [400, 401, 404, 409, 422, 500, 503], true),
                "Response to {$method} {$uri} unexpected status {$response->status()}."
            );
        }
    }

    public function test_get_endpoints_return_request_id(): void
    {
        $routes = [
            ['GET', '/api/v1/accounts'],
            ['GET', '/api/v1/operations'],
            ['GET', '/api/v1/operations/00000000-0000-7000-8000-000000000000'],
            ['GET', '/api/v1/accounts/00000000-0000-7000-8000-000000000000/statement'],
            ['GET', '/api/v1/me'],
        ];

        foreach ($routes as [$method, $uri]) {
            $response = $this->json($method, $uri, [], $this->bearer($this->token));

            $this->assertNotNull(
                $response->headers->get('X-Request-Id'),
                "Response to {$method} {$uri} is missing X-Request-Id header."
            );
            $this->assertNotNull($response->headers->get('RateLimit-Limit'));
        }
    }

    public function test_incoming_request_id_is_echoed_when_valid(): void
    {
        $id = '01a0df27-1fd6-7184-bb54-35031346402b';

        $response = $this->json('GET', '/api/v1/accounts', [], array_merge(
            $this->bearer($this->token),
            ['X-Request-Id' => $id],
        ));

        $this->assertSame($id, $response->headers->get('X-Request-Id'));
    }

    public function test_incoming_request_id_is_replaced_when_invalid(): void
    {
        $response = $this->json('GET', '/api/v1/accounts', [], array_merge(
            $this->bearer($this->token),
            ['X-Request-Id' => 'not-a-uuid'],
        ));

        $returned = (string) $response->headers->get('X-Request-Id');
        $this->assertNotSame('not-a-uuid', $returned);
        $this->assertNotEmpty($returned);
    }

    public function test_error_response_carries_request_id(): void
    {
        $response = $this->postJson('/api/v1/transfers/internal', [
            'source_account_id' => '00000000-0000-7000-8000-000000000010',
            'destination_account_id' => '00000000-0000-7000-8000-000000000011',
            'amount' => ['currency' => 'KES', 'amount_minor' => 1_000],
            'reference' => 'contract-1',
        ], $this->bearer($this->token));

        $response->assertStatus(400);
        $response->assertJsonPath('error.code', 'INVALID_REQUEST');
        $this->assertNotNull($response->headers->get('X-Request-Id'));
        $this->assertSame(
            $response->headers->get('X-Request-Id'),
            $response->json('error.request_id'),
        );
    }
}
