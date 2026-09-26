<?php

declare(strict_types=1);

namespace App\Providers;

use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\Services\PostgresPostingGateway;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Services\PostgresBalanceGateway;
use Domain\Transactions\Services\PostgresIdempotencyStore;
use Illuminate\Support\ServiceProvider;

final class DomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PostingGateway::class, PostgresPostingGateway::class);
        $this->app->singleton(IdempotencyStore::class, PostgresIdempotencyStore::class);
        $this->app->singleton(BalanceGateway::class, PostgresBalanceGateway::class);
    }

    public function boot(): void
    {
        //
    }
}
