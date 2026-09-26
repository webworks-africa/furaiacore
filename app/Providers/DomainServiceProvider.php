<?php

declare(strict_types=1);

namespace App\Providers;

use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\InboxStore;
use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Audit\Services\LogOutboxConsumer;
use Domain\Audit\Services\PostgresAuditSink;
use Domain\Audit\Services\PostgresInboxStore;
use Domain\Audit\Services\PostgresOutboxPublisher;
use Domain\Audit\Services\PostgresOutboxWorker;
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
        $this->app->singleton(AuditSink::class, PostgresAuditSink::class);
        $this->app->singleton(OutboxPublisher::class, PostgresOutboxPublisher::class);
        $this->app->singleton(InboxStore::class, PostgresInboxStore::class);
        $this->app->singleton(OutboxConsumer::class, LogOutboxConsumer::class);
        $this->app->singleton(OutboxWorker::class, PostgresOutboxWorker::class);
    }

    public function boot(): void
    {
        //
    }
}
