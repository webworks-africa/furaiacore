<?php

declare(strict_types=1);

namespace App\Providers;

use Aws\AppConfigData\AppConfigDataClient as AwsAppConfigDataClient;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Lambda\LambdaClient;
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
use Domain\Governance\Contracts\AppConfigClient;
use Domain\Governance\Contracts\FlagSnapshotStore;
use Domain\Governance\Contracts\FlagSource;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Services\DefaultMoneyWritesGate;
use Domain\Governance\Sources\AppConfigFlagSource;
use Domain\Governance\Sources\ConfigFileFlagSource;
use Domain\Governance\Sources\RedisBackedFlagSource;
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
use Domain\Reconciliation\Services\ExceptionResolutionScope;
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
use Domain\Staff\Services\ResolveCognitoStaffIdentity;
use Domain\Staff\Services\ResolveStaffCredential;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Services\PostgresBalanceGateway;
use Domain\Transactions\Services\PostgresIdempotencyStore;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;
use Infrastructure\Governance\AwsSdkAppConfigDataClient;
use Infrastructure\Governance\GovernanceRefresher;
use Infrastructure\Governance\RedisFlagSnapshotStore;
use Infrastructure\Governance\SdkAppConfigDataApi;
use Infrastructure\Staff\CognitoAccessTokenVerifier;
use Infrastructure\Staff\CognitoSessionCheck;
use Infrastructure\Staff\Contracts\CognitoUserApi;
use Infrastructure\Staff\LambdaCognitoUserApi;
use Infrastructure\Staff\SdkCognitoUserApi;
use Infrastructure\Staff\TrustedCognitoKeys;
use RuntimeException;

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
        $this->app->singleton(OutboxWorker::class, fn ($app) => new PostgresOutboxWorker(
            consumer: $app->make(OutboxConsumer::class),
            leaseSeconds: (int) config('outbox.lease_seconds', 300),
        ));

        // Staff authorization and maker-checker, bound before the
        // services that consume them.
        $this->app->singleton(StaffAuthorizationService::class, PostgresStaffAuthorizationService::class);
        $this->app->singleton(ResolveStaffCredential::class);
        $this->app->singleton(TrustedCognitoKeys::class, fn () => new TrustedCognitoKeys(
            path: (string) config('staff_cognito.jwks_bundle_path', ''),
            issuer: (string) config('staff_cognito.issuer', ''),
            maxAgeSeconds: (int) config('staff_cognito.jwks_max_age_seconds', 3600),
        ));
        $this->app->singleton(CognitoAccessTokenVerifier::class, fn ($app) => new CognitoAccessTokenVerifier(
            keys: $app->make(TrustedCognitoKeys::class),
            issuer: (string) config('staff_cognito.issuer', ''),
            clientId: (string) config('staff_cognito.client_id', ''),
        ));
        $this->app->singleton(CognitoUserApi::class, function (): CognitoUserApi {
            $transport = (string) config('staff_cognito.session_transport', 'direct');
            if ($transport === 'broker') {
                $account = (string) config('staff_cognito.session_broker_account', '');
                $arn = (string) config('staff_cognito.session_broker_arn', '');

                return new LambdaCognitoUserApi(
                    new LambdaClient(LambdaCognitoUserApi::workloadOptions(
                        environment: $this->app->environment(),
                        enabled: (bool) config('staff_cognito.session_broker_enabled', false),
                        debug: (bool) config('app.debug', false),
                        account: $account,
                        functionArn: $arn,
                    )),
                    functionArn: $arn,
                    account: $account,
                );
            }
            if ($transport !== 'direct') {
                throw new RuntimeException('Unknown staff session transport.');
            }

            return new SdkCognitoUserApi(new CognitoIdentityProviderClient([
                'region' => 'af-south-1', 'version' => '2016-04-18',
                // GetUser is bearer-token authorized, not IAM/SigV4 authorized.
                'credentials' => false, 'retries' => 0,
                'http' => ['timeout' => 5, 'connect_timeout' => 2],
            ]));
        });
        $this->app->singleton(CognitoSessionCheck::class, fn ($app) => new CognitoSessionCheck(
            api: $app->make(CognitoUserApi::class),
            enabled: (bool) config('staff_cognito.session_check_enabled', false),
        ));
        $this->app->singleton(ResolveCognitoStaffIdentity::class);

        $this->app->singleton(MakerCheckerService::class, function (): MakerCheckerService {
            return new MakerCheckerService(
                authorization: app(StaffAuthorizationService::class),
                audit: app(AuditSink::class),
            );
        });

        $this->app->singleton(MakerCheckerExecutor::class, function (): MakerCheckerExecutor {
            return new MakerCheckerExecutor(
                audit: app(AuditSink::class),
                authorization: app(StaffAuthorizationService::class),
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
                scope: app(ExceptionResolutionScope::class),
            );
        });

        $this->app->singleton(ExecuteExceptionResolution::class, function (): ExecuteExceptionResolution {
            return new ExecuteExceptionResolution(
                executor: app(MakerCheckerExecutor::class),
                resolver: app(ResolveReconciliationException::class),
                scope: app(ExceptionResolutionScope::class),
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
        $this->registerGovernance();
    }

    public function boot(): void
    {
        //
    }

    private function registerGovernance(): void
    {
        $this->registerGovernanceStore();
        $this->registerGovernanceSource();
        $this->registerGovernanceRefresher();
        $this->registerGovernanceGate();
    }

    private function registerGovernanceStore(): void
    {
        $this->app->singleton(FlagSnapshotStore::class, function (): FlagSnapshotStore {
            return new RedisFlagSnapshotStore(
                connection: static function (): Connection {
                    /** @var Connection $redis */
                    $redis = Redis::connection('governance');

                    return $redis;
                },
                snapshotKey: (string) config('governance.refresher.snapshot_key'),
                leaseKey: (string) config('governance.refresher.lease_key'),
            );
        });
    }

    /**
     * The AppConfig client used inside the refresher.
     *
     * The client is configured with explicit retry and timeout
     * settings so the maximum duration of a single refresh call is a
     * known quantity, computed by GovernanceRefresher and enforced
     * against the lease TTL at startup. Without these explicit
     * settings the SDK would use its own defaults (max_attempts = 3,
     * exponential delay with jitter) and the bound would not be
     * calculable.
     *
     * max_attempts = 1 disables SDK-level retries entirely. The
     * refresher's own loop is the retry mechanism, with its own
     * exponential backoff and logging.
     */
    private function registerGovernanceAppConfigClient(): void
    {
        $this->app->singleton(AppConfigClient::class, function (): AppConfigClient {
            /** @var AwsAppConfigDataClient $sdk */
            $sdk = new AwsAppConfigDataClient([
                'region' => (string) config('governance.appconfig.region', 'af-south-1'),
                'version' => 'latest',
                'max_attempts' => (int) config('governance.appconfig.max_attempts', 1),
                'http' => [
                    'timeout' => (int) config('governance.appconfig.refresh_timeout_seconds', 10),
                    'connect_timeout' => (int) config('governance.appconfig.connect_timeout_seconds', 3),
                ],
            ]);

            return new AwsSdkAppConfigDataClient(
                client: new SdkAppConfigDataApi($sdk),
                defaultNextPollSeconds: (int) config('governance.appconfig.min_poll_seconds', 30),
            );
        });
    }

    private function registerGovernanceSource(): void
    {
        $this->app->singleton(FlagSource::class, function (): FlagSource {
            if ($this->app->environment('local', 'testing')) {
                return new ConfigFileFlagSource(
                    key: (string) config('governance.appconfig.flag_key'),
                );
            }

            $appConfigEnvironment = (string) config('governance.appconfig.environment');

            if ($this->app->environment('production') && $appConfigEnvironment !== 'production') {
                throw new RuntimeException(
                    'APPCONFIG_ENVIRONMENT must be "production" when APP_ENV is production. '
                    .'Refusing to construct the governance source with environment "'
                    .$appConfigEnvironment.'".'
                );
            }

            return new RedisBackedFlagSource(
                store: app(FlagSnapshotStore::class),
                key: (string) config('governance.appconfig.flag_key'),
            );
        });

        $this->app->singleton(AppConfigFlagSource::class, function (): AppConfigFlagSource {
            $this->registerGovernanceAppConfigClient();

            return new AppConfigFlagSource(
                client: app(AppConfigClient::class),
                application: (string) config('governance.appconfig.application'),
                environment: (string) config('governance.appconfig.environment'),
                profile: (string) config('governance.appconfig.profile'),
                key: (string) config('governance.appconfig.flag_key'),
            );
        });
    }

    private function registerGovernanceRefresher(): void
    {
        $this->app->singleton(GovernanceRefresher::class, function (): GovernanceRefresher {
            return new GovernanceRefresher(
                source: app(AppConfigFlagSource::class),
                store: app(FlagSnapshotStore::class),
                leaseTtlSeconds: (int) config('governance.refresher.lease_ttl_seconds'),
                reacquireBackoffSeconds: (int) config('governance.refresher.reacquire_backoff_seconds'),
                minPollSeconds: (int) config('governance.appconfig.min_poll_seconds'),
                freshnessBoundSeconds: (int) config('governance.appconfig.max_snapshot_age_seconds'),
                clockSkewToleranceSeconds: (int) config('governance.refresher.clock_skew_tolerance_seconds'),
                refreshTimeoutSeconds: (int) config('governance.appconfig.refresh_timeout_seconds', 10),
                connectTimeoutSeconds: (int) config('governance.appconfig.connect_timeout_seconds', 3),
                maxAttempts: (int) config('governance.appconfig.max_attempts', 1),
                leaseSafetyMarginSeconds: (int) config('governance.refresher.lease_safety_margin_seconds', 10),
            );
        });
    }

    private function registerGovernanceGate(): void
    {
        $this->app->singleton(MoneyWritesGate::class, function (): MoneyWritesGate {
            return new DefaultMoneyWritesGate(
                source: app(FlagSource::class),
                maxAgeSeconds: (int) config('governance.appconfig.max_snapshot_age_seconds'),
            );
        });

        $this->app->singleton(ExecuteAdjustment::class, function (): ExecuteAdjustment {
            return new ExecuteAdjustment(
                posting: app(PostingGateway::class),
                gate: app(MoneyWritesGate::class),
            );
        });
    }
}
