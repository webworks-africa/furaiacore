<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ApiErrorFormatTest extends TestCase
{
    public function test_unknown_api_route_returns_json_without_accept_header(): void
    {
        $this->get('/api/unknown-test-route')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_unknown_web_route_still_returns_html_by_default(): void
    {
        $this->get('/unknown-test-route')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
