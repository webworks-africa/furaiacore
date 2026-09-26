<?php

declare(strict_types=1);

namespace App\Providers;

use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\Services\PostgresPostingGateway;
use Illuminate\Support\ServiceProvider;

final class DomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PostingGateway::class, PostgresPostingGateway::class);
    }

    public function boot(): void
    {
        //
    }
}