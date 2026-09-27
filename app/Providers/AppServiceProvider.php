<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Force PHP's default timezone to UTC so every `now()` and every
        // timestamp comparison uses the same absolute instant, regardless of
        // the framework's configured display timezone.
        date_default_timezone_set('UTC');

        config(['app.timezone' => 'UTC']);
    }
}
