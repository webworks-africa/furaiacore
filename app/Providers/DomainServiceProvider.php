<?php

declare(strict_types=1);

namespace App\Providers;

use Domain\Adjustments\Services\ExecuteAdjustment;
use Domain\Adjustments\Services\ExecuteAdjustmentCase;
use Domain\Adjustments\Services\ProposeAdjustment;
use Domain\Audit\Contracts\AuditSink;
use Domain\Audit\Contracts\InboxStore;
use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Contracts\OutboxPublisher;
use Domain\Audit\Contracts\OutboxWorker;
use Domain\Audit\Services\DispatchingOutboxConsumer;
use Domain\Audit\Services\PostgresAuditSink;
use Domain\Audit\Services\PostgresInboxStore;
use Domain\Audit\Services\PostgresOutboxPublisher;
use Domain\Audit\Services\PostgresOutboxWorker;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Services\DefaultMoneyWritesGate;
use Domain\Governance\Sources\ConfigFileFlagSource;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\Services\PostgresPostingGateway;
use Domain\Rail\Contracts\CallbackVerifier;
use Domain\Rail\Contracts\RailAdapter;
use Domain\Rail\Scenarios\RailScenarioStore;
use Domain\Rail\Services\FakeRailAdapter;
use Domain\Rail\Services\HmacCallbackVerifier;
use Domain\Rail\Services\RailCallbackIngestor;
use Domain\Rail\Services\RailSubmitConsumer;
use Domain\Reconciliation\Contracts\DailyReconciliationService;
use Domain\Reconciliation\Contracts\ReconciliationAlertSink;
use Domain\Reconciliation\Contracts\ReconciliationEngine;
use Domain\Reconciliation\Contracts\StatementSource;
use Domain\Reconciliation\Services\ExecuteExceptionResolution;
use Domain\Reconciliation\Services\FakeStatementSource;
use Domain\Reconciliation\Services\LogReconciliationAlertSink;
use Domain\Reconciliation\Services\PostgresDailyReconciliationService;
use Domain\Reconciliation\Services\PostgresReconciliationEngine;
use Domain\Reconciliation\Services\ProposeExceptionResolution;
use Domain\Reconciliation\Services\ReconciliationRunner;
use Domain\Reconciliation\Services\ResolveReconciliationException;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\Services\MakerCheckerExecutor;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\Services\PostgresStaffAuthorizationService;
use Domain\Staff\Services\ResolveStaffCredential;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Services\PostgresBalanceGateway;
use Domain\Transactions\Services\PostgresIdempotencyStore;
use Illuminate\Support\ServiceProvider;

final class DomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Ledger
        $this->app->singleton(PostingGateway::class, PostgresPostingGateway::class);

        // Accounts and transactions
        $this->app->singleton(BalanceGateway::class, PostgresBalanceGateway::class);
        $this->app->singleton(IdempotencyStore::class, PostgresIdempotencyStore::class);

        // Audit, outbox, inbox
        $this->app->singleton(AuditSink::class, PostgresAuditSink::class);
        $this->app->singleton(OutboxPublisher::class, PostgresOutboxPublisher::class);
        $this->app->singleton(InboxStore::class, PostgresInboxStore::class);

        // Rail
        $this->app->singleton(RailScenarioStore::class);

        $this->app->singleton(CallbackVerifier::class, function (): HmacCallbackVerifier {
            /** @var array<string, string> $keys */
            $keys = config('rail.fake_keys', []);
            $skew = (int) config('rail.max_skew_seconds', 300);

            return new HmacCallbackVerifier($keys, $skew);
        });

        $this->app->singleton(RailAdapter::class, FakeRailAdapter::class);
        $this->app->singleton(RailSubmitConsumer::class);
        $this->app->singleton(RailCallbackIngestor::class);

        // Outbox pipeline
        $this->app->singleton(OutboxConsumer::class, DispatchingOutboxConsumer::class);
        $this->app->singleton(OutboxWorker::class, PostgresOutboxWorker::class);

        // Staff authorization and maker-checker, bound before the
        // services that consume them.
        $this->app->singleton(StaffAuthorizationService::class, PostgresStaffAuthorizationService::class);
        $this->app->singleton(ResolveStaffCredential::class);

        $this->app->singleton(MakerCheckerService::class, function (): MakerCheckerService {
            return new MakerCheckerService(
                authorization: app(StaffAuthorizationService::class),
                audit: app(AuditSink::class),
            );
        });

        $this->app->singleton(MakerCheckerExecutor::class, function (): MakerCheckerExecutor {
            return new MakerCheckerExecutor(
                audit: app(AuditSink::class),
            );
        });

        // Reconciliation
        $this->app->singleton(ReconciliationEngine::class, PostgresReconciliationEngine::class);
        $this->app->singleton(DailyReconciliationService::class, PostgresDailyReconciliationService::class);

        $this->app->singleton(FakeStatementSource::class);
        $this->app->alias(FakeStatementSource::class, StatementSource::class);
        $this->app->singleton(ReconciliationAlertSink::class, LogReconciliationAlertSink::class);

        $this->app->singleton(ReconciliationRunner::class, function (): ReconciliationRunner {
            return new ReconciliationRunner(
                source: app(StatementSource::class),
                engine: app(ReconciliationEngine::class),
                alerts: app(ReconciliationAlertSink::class),
                audit: app(AuditSink::class),
            );
        });

        $this->app->singleton(ResolveReconciliationException::class, function (): ResolveReconciliationException {
            return new ResolveReconciliationException(
                audit: app(AuditSink::class),
            );
        });

        $this->app->singleton(ProposeExceptionResolution::class, function (): ProposeExceptionResolution {
            return new ProposeExceptionResolution(
                makerChecker: app(MakerCheckerService::class),
            );
        });

        $this->app->singleton(ExecuteExceptionResolution::class, function (): ExecuteExceptionResolution {
            return new ExecuteExceptionResolution(
                executor: app(MakerCheckerExecutor::class),
                resolver: app(ResolveReconciliationException::class),
            );
        });

        // Adjustments
        $this->app->singleton(ProposeAdjustment::class, function (): ProposeAdjustment {
            return new ProposeAdjustment(
                makerChecker: app(MakerCheckerService::class),
            );
        });

        // NOTE: ExecuteAdjustment is bound exactly once, under Governance
        // below, because it depends on MoneyWritesGate. Do not add a second
        // binding here.

        $this->app->singleton(ExecuteAdjustmentCase::class, function (): ExecuteAdjustmentCase {
            return new ExecuteAdjustmentCase(
                executor: app(MakerCheckerExecutor::class),
                adjustment: app(ExecuteAdjustment::class),
            );
        });

        // Governance
        $this->app->singleton(FlagSource::class, ConfigFileFlagSource::class);

        $this->app->singleton(MoneyWritesGate::class, function (): MoneyWritesGate {
            return new DefaultMoneyWritesGate(
                source: app(FlagSource::class),
                maxAgeSeconds: (int) config('governance.max_snapshot_age_seconds', 90),
            );
        });

        $this->app->singleton(ExecuteAdjustment::class, function (): ExecuteAdjustment {
            return new ExecuteAdjustment(
                posting: app(PostingGateway::class),
                gate: app(MoneyWritesGate::class),
            );
        });
    }

    public function boot(): void
    {
        //
    }
}
