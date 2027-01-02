<?php

namespace Elcreator\aFina;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Commerce\JournalOrderStatusHistory;
use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Console\ConnectionCommand;
use Elcreator\aFina\Console\ConnectionsSyncCommand;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Console\DeliveriesCommand;
use Elcreator\aFina\Console\DocumentDeadlinesCommand;
use Elcreator\aFina\Console\DocumentIssuerCommand;
use Elcreator\aFina\Console\DocumentIssuersCommand;
use Elcreator\aFina\Console\JobsDrainCommand;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Console\SubjectEraseCommand;
use Elcreator\aFina\Console\SubjectExportCommand;
use Elcreator\aFina\Console\SubjectFindCommand;
use Elcreator\aFina\Console\SubjectReviewCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\HistoryLane;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\DeadlineWatcher;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentRetention;
use Elcreator\aFina\Documents\Issuers\AddressDuty;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerReviews;
use Elcreator\aFina\Documents\Issuers\IssuerRuleSetting;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Facts\FactQueries;
use Elcreator\aFina\Hooks\EdgeBypass;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationHandlers;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationRegistry;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationSourceInterface;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Transport\EventBatch;
use Elcreator\aFina\Transport\NullRemoteTransport;
use Elcreator\aFina\Transport\RemoteBackfill;
use Elcreator\aFina\Transport\RemoteDeliverySubscriber;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\QueuedWebhookHandoff;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookController;
use Elcreator\aFina\Webhooks\WebhookEndpoints;
use Elcreator\aFina\Webhooks\WebhookUrls;
use Elcreator\aFina\Webhooks\WebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookJobHandler;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use EvolutionCMS\ServiceProvider;
use Illuminate\Http\Client\Factory as HttpFactory;
use Elcreator\aFina\Manager\OrderReceiptForm;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Package composition.
 *
 * The kernel must install and run with neither sCommerce nor any Finance
 * provider present, so nothing here references them; optional adapters are
 * registered behind capability checks by the cards that add them.
 */
class aFinaServiceProvider extends ServiceProvider
{
    /** Translation and view namespace, the config key under `cms.settings` and the manager module name. */
    public const NAME = 'aFina';

    /**
     * Menu icons, best first: Tabler names need their SVG in the installed blade-tabler-icons
     * (`cash-banknote-code` arrived in 3.54), the last one is Font Awesome 5 (the 3.5 manager ships FA 5 free).
     */
    public const MODULE_ICONS = ['tabler-cash-banknote-code', 'tabler-cash-banknote', 'fa fa-money-bill'];

    public function register(): void
    {
        // In `register()`: console workers resolve bindings before any boot method runs.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aFina.php', 'cms.settings.' . self::NAME);

        // Lazy: a missing key fails closed on first use, not while the site boots.
        $this->app->singleton(Crypt::class, static fn () => Crypt::fromEnvironment());
        $this->app->singleton(ConnectorRegistry::class);
        $this->app->singleton(Manager\PackageTabs::class);
        $this->app->singleton(Guidance\SettingHelps::class);
        $this->app->bind(Guidance\LinkProbe::class, Guidance\StreamLinkProbe::class);
        $this->app->singleton(Guidance\GuidanceLibrary::class, static function () {
            $library = new Guidance\GuidanceLibrary();
            $library->register(Guidance\KernelGuidance::PACKAGE, Guidance\KernelGuidance::records(...));

            return $library;
        });
        $this->app->singleton(Review\ReviewSources::class);
        $this->callAfterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Fx\FxReviews::KEY) === null
            ? $sources->add(new Fx\FxReviews($app->make(Fx\FxRegistry::class), $app->make(Fx\FxQueries::class), $app->bound('translator') ? $app->make('translator') : null)) : null);
        $this->callAfterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Periods\PeriodReviews::KEY) === null
            ? $sources->add(new Periods\PeriodReviews($app->make(Periods\PeriodRegistry::class), $app->make(Periods\PeriodQueries::class), $app->make(DocumentQueries::class),
                $app->bound('translator') ? $app->make('translator') : null)) : null);
        $this->callAfterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Periods\AgentDecisions::KEY) === null
            ? $sources->add(new Periods\AgentDecisions($app->make(Periods\PeriodRegistry::class), $app->make(Periods\PeriodQueries::class),
                $app->bound('translator') ? $app->make('translator') : null)) : null);
        $this->callAfterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Settlement\SettlementReviews::KEY) === null
            ? $sources->add(new Settlement\SettlementReviews($app->make(Settlement\SettlementLedger::class), $app->bound('translator') ? $app->make('translator') : null)) : null);
        // Here, not in the shop adapter: packages declare their electronic lines whether or not a shop is installed.
        $this->app->singleton(Commerce\ElectronicReasons::class, static fn ($app) => new Commerce\ElectronicReasons(self::logger($app)));
        $this->app->bind(Review\DigestMailer::class, Review\EvoDigestMailer::class);
        $this->app->bind(Review\ReviewDigest::class, static fn ($app) => new Review\ReviewDigest(
            $app->make(Review\ReviewSources::class),
            $app->make(Review\DigestMailer::class),
            $app->bound('translator') ? $app->make('translator') : null,
            (string) $app['config']->get('cms.settings.' . self::NAME . '.operator_email', ''),
            (int) $app['config']->get('cms.settings.' . self::NAME . '.reviews.overdue_days', 3),
            ($base = Manager\OAuthCallback::moduleBase()) === '' ? '' : $base . '?tab=reviews',
            $app->make(Obligations\Obligations::class),
        ));
        $this->app->singleton(Obligations\ObligationSources::class);
        $this->app->bind(Obligations\Obligations::class, static fn ($app) => new Obligations\Obligations(
            $app->make(Obligations\ObligationSources::class),
            $app->make(Review\ReviewSources::class),
            new Obligations\ObligationMarks(),
            new Obligations\DeadlineObligations(),
            new Obligations\PollObligations((int) $app['config']->get('cms.settings.' . self::NAME . '.obligations.poll_stale_days', Obligations\PollObligations::DEFAULT_STALE_DAYS)),
            new Obligations\ConfigurationObligations($app->make(Capabilities\CapabilityRegistry::class), static fn () => $app->make(Connections\ConnectionRepository::class)->list()),
            self::logger($app),
        ));
        $this->registerSettings();
        $this->app->singleton(Capabilities\CapabilityRegistry::class, static function () {
            $registry = new Capabilities\CapabilityRegistry();
            $registry->registerKernel(Capabilities\KernelCapabilities::PROVIDER, Capabilities\KernelCapabilities::declaration(...));

            return $registry;
        });
        $this->app->singleton(ConnectionRepository::class);
        $this->app->bind(Connections\AutomaticChecks::class, static fn ($app) => new Connections\AutomaticChecks(
            $app->make(Connections\ConnectionChecks::class), $app->make(Connections\ConnectionManager::class), self::logger($app)));
        // Other packages add their kinds with afterResolving (Finance: payment providers).
        $this->app->singleton(ConnectionSources::class, static function ($app) {
            $sources = new ConnectionSources();
            $sources->add(new ConnectorConnectionSource($app->make(ConnectorRegistry::class)));

            return $sources;
        });
        // OAuth connect (OAuthConnectionSource): hybridauth is loaded only when a connection is actually connected or refreshed.
        $this->app->singleton(OAuthStates::class);
        // Not a singleton: the HTTP factory is resolved per use, so a test fake swapped in later reaches it.
        $this->app->bind(OAuthClient::class, static fn ($app) => new HybridOAuthClient(
            $app->make(HttpFactory::class),
            max(1, (int) $app['config']->get('cms.settings.' . self::NAME . '.oauth.timeout_seconds', 20)),
        ));
        $this->app->bind(OAuthConnect::class, static fn ($app) => new OAuthConnect(
            $app->make(ConnectionRepository::class),
            $app->make(ConnectionManager::class),
            $app->make(OAuthStates::class),
            $app->make(OAuthClient::class),
            self::logger($app),
        ));
        $this->app->singleton(ExternalReferenceRepository::class);
        $this->app->singleton(MappingRepository::class);
        // A saved mapping may be what a parked delivery waits for: wake the consumers it may concern.
        $this->app->afterResolving(MappingRepository::class, static function (MappingRepository $mappings, $app) {
            $mappings->onSaved(static function (MappingSaved $saved) use ($app) {
                try {
                    $app->make(DeliveryOperations::class)->wakeParkedFor($app->make(SubscriptionRegistry::class), $saved->connectionId, $saved->environment, 'mapping_saved');
                } catch (\Throwable $e) {
                    // The save is durable and the park's recheck covers a missed wake.
                    self::logger($app)->warning('aFina could not wake parked deliveries after a mapping save', ['error' => (new \ReflectionClass($e))->getShortName()]);
                }
            });
        });
        $this->app->singleton(SubscriptionRegistry::class);
        $this->app->singleton(EventStore::class);
        $this->app->singleton(CheckpointRepository::class);
        $this->app->bindIf(OrderStatusHistoryInterface::class, static fn () => new JournalOrderStatusHistory());
        $this->app->singleton(Minimiser::class, static fn ($app) => Minimiser::fromConfig(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.minimisation', []),
        ));
        $this->app->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher(
            $app->make(SubscriptionRegistry::class),
            (string) $app['config']->get('cms.settings.' . self::NAME . '.residency'),
        ));
        $this->app->singleton(SubjectData::class, static fn ($app) => new SubjectData(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.minimisation.erase_keep', ['amount_minor', 'currency', 'status']),
        ));
        $this->app->singleton(Heartbeat::class);
        $this->app->singleton(ConsumerPauses::class, static fn ($app) => ConsumerPauses::fromConfig(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.delivery.pause', []),
            self::logger($app),
        ));
        $this->app->singleton(HistoryLane::class, static fn ($app) => HistoryLane::fromConfig(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.transport.history', []),
            $app->make(ConsumerPauses::class)->logger(),
        ));
        $this->app->singleton(Parking::class, static fn ($app) => Parking::fromConfig(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.delivery.park', []),
        ));
        $this->app->singleton(DeliveryOperations::class, static fn ($app) => new DeliveryOperations(
            null,
            $app->make(ConsumerPauses::class),
            $app->make(HistoryLane::class),
        ));
        $this->app->singleton(DeliveryQueries::class, static fn ($app) => new DeliveryQueries($app->make(Minimiser::class)));
        $this->app->singleton(DeliveryWorker::class, static function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME . '.delivery', []);
            $waitLimit = (array) ($config['wait_limit'] ?? []);

            return new DeliveryWorker(
                $app->make(SubscriptionRegistry::class),
                $app->make(EventStore::class),
                Backoff::fromConfig($config),
                $app->make(Heartbeat::class),
                (int) ($config['lease_seconds'] ?? 300),
                (int) ($config['batch_size'] ?? 50),
                null,
                $app->make(Minimiser::class),
                $app->make(RemoteBackfill::class),
                $app->make(ConsumerPauses::class),
                $app->make(HistoryLane::class),
                max(0, (int) ($waitLimit['waits'] ?? 50)),
                max(0, (int) round(3600 * (float) ($waitLimit['hours'] ?? 24))),
                $app->make(Parking::class),
            );
        });
        $this->app->singleton(OperationRunner::class, static fn ($app) => new DatabaseOperationRunner(
            (int) $app['config']->get('cms.settings.' . self::NAME . '.operations.lease_seconds', 300),
        ));

        // Fallback backend only: core 3.5 has no public generic task enqueue API.
        $this->app->singleton(JobHandlerRegistry::class, static function () {
            $registry = new JobHandlerRegistry();
            $registry->register(WebhookJobHandler::TYPE, WebhookJobHandler::class);

            return $registry;
        });
        $this->app->singleton(TaskQueue::class, static fn ($app) => new DatabaseTaskQueue($app->make(JobHandlerRegistry::class)));
        $this->app->singleton(JobWorker::class, static function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME . '.jobs', []);

            return new JobWorker(
                $app->make(JobHandlerRegistry::class),
                $app->make(Heartbeat::class),
                (int) ($config['lease_seconds'] ?? 300),
                (int) ($config['batch_size'] ?? 50),
            );
        });
        // Optional transport: never replace one an adapter bound first. The `remote` consumer exists
        // only while the bound transport reports itself enabled, in every process that fans out.
        if (!$this->app->bound(RemoteTransportInterface::class)) {
            $this->app->singleton(RemoteTransportInterface::class, NullRemoteTransport::class);
        }
        $this->app->afterResolving(SubscriptionRegistry::class, static function (SubscriptionRegistry $registry, $app) {
            $transport = $app->make(RemoteTransportInterface::class);

            if ($transport->capabilities()->enabled) {
                $config = (array) $app['config']->get('cms.settings.' . self::NAME . '.transport', []);
                $batch = (int) ($config['batch_size'] ?? 100);
                // Every environment: the service tells test from live by payload.environment.
                $registry->register(
                    new RemoteDeliverySubscriber($transport, max(1, min(EventBatch::MAX_RECORDS, $batch)), max(0, (int) ($config['linger_seconds'] ?? 30))),
                    '',
                    SubscriptionRegistry::ALL,
                );
            }
        });
        $this->app->singleton(RemoteBackfill::class, static function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME . '.transport.backfill', []);
            $history = (array) $app['config']->get('cms.settings.' . self::NAME . '.transport.history', []);

            return new RemoteBackfill(
                $app->make(SubscriptionRegistry::class),
                $app->make(RemoteTransportInterface::class),
                $app->make(CheckpointRepository::class),
                max(0, (int) ($config['max_events'] ?? 10000)),
                max(0, (int) ($config['max_days'] ?? 30)),
                null,
                max(1, (int) ($history['chunk'] ?? 200)),
                max(1, (int) ($history['max_days'] ?? 30)),
                $app->make(ConsumerPauses::class)->logger(),
                max(1, (int) round(60 * (float) ($history['log_minutes'] ?? 5))),
            );
        });
        $this->app->singleton(OperationRegistry::class);
        $this->app->singleton(OperationHandlers::class);
        $this->app->singleton(OperationQueries::class);
        $this->app->alias(OperationRegistry::class, OperationSourceInterface::class);

        $this->app->singleton(CanonicalFactRegistry::class, DatabaseFactRegistry::class);
        $this->app->singleton(FactQueries::class);
        $this->app->singleton(DocumentFiles::class, static fn ($app) => DocumentFiles::fromSettings(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.documents', []),
        ));
        $this->app->singleton(Reconciliation\ReconciliationSources::class);
        $this->app->singleton(Reconciliation\ReconciliationQueries::class);
        $this->app->singleton(Reconciliation\Reconciliation::class, static fn ($app) => new Reconciliation\Reconciliation(
            new Reconciliation\Values(static fn () => $app->make(Crypt::class)),
            $app->make(Reconciliation\ReconciliationQueries::class),
        ));
        $this->app->singleton(Reconciliation\ReconciliationPoller::class, static fn ($app) => new Reconciliation\ReconciliationPoller(
            $app->make(Reconciliation\Reconciliation::class),
            $app->make(Reconciliation\ReconciliationQueries::class),
            $app->make(CheckpointRepository::class),
            $app->make(Reconciliation\ReconciliationSources::class),
            self::logger($app),
        ));
        $this->app->afterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Reconciliation\ReconciliationReviews::KEY) === null
            && $sources->add(new Reconciliation\ReconciliationReviews($app->make(Reconciliation\Reconciliation::class), $app->make(Reconciliation\ReconciliationQueries::class),
                $app->make(Reconciliation\ReconciliationPoller::class), $app->make(Reconciliation\ReconciliationSources::class), $app->bound('translator') ? $app->make('translator') : null,
                self::logger($app))));
        $this->app->singleton(DocumentQueries::class);
        $this->app->singleton(Documents\Corrections\CorrectionQueries::class);
        $this->app->singleton(Documents\Corrections\CorrectionLedger::class, static fn ($app) => new Documents\Corrections\CorrectionLedger($app->make(Documents\Corrections\CorrectionQueries::class)));
        $this->app->singleton(Documents\Corrections\CorrectionDecisions::class, static fn ($app) => new Documents\Corrections\CorrectionDecisions(
            $app->make(Documents\Corrections\CorrectionQueries::class), $app->make(Documents\Corrections\CorrectionLedger::class), null, $app->make(EventPublisher::class)));
        $this->app->singleton(DocumentRegistry::class, static fn ($app) => new DocumentRegistry(
            $app->make(EventPublisher::class),
            DocumentRetention::fromSettings((array) $app['config']->get('cms.settings.' . self::NAME . '.documents', [])),
            $app->make(DocumentQueries::class),
        ));
        $this->app->singleton(Periods\PeriodQueries::class, static fn ($app) => Periods\PeriodQueries::fromSettings(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.periods', []),
        ));
        $this->app->singleton(Periods\PeriodRegistry::class, static fn ($app) => new Periods\PeriodRegistry($app->make(Periods\PeriodQueries::class)));
        $this->app->bind(Periods\StandingAnswers::class, static fn ($app) => new Periods\StandingAnswers($app->make(Periods\PeriodRegistry::class)));
        $this->app->bind(Periods\AgentHoldNotices::class, static fn ($app) => new Periods\AgentHoldNotices(
            $app->make(Periods\AgentNoticeSetting::class),
            $app->make(Review\DigestMailer::class),
            self::logger($app),
            $app->bound('translator') ? $app->make('translator') : null,
            ($base = Manager\OAuthCallback::moduleBase()) === '' ? '' : $base . '?' . http_build_query(['tab' => 'reviews', 'source' => Periods\AgentDecisions::KEY]),
        ));
        $this->app->singleton(Fx\FxQueries::class);
        $this->app->singleton(Fx\FxRegistry::class, static fn ($app) => Fx\FxRegistry::fromSettings(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.fx', []),
            $app->make(Fx\FxQueries::class),
        ));
        $this->app->singleton(Settlement\SettlementSources::class);
        $this->app->singleton(Settlement\SettlementQueries::class, static fn () => new Settlement\SettlementQueries());
        $this->app->singleton(Settlement\SettlementLedger::class, static fn () => new Settlement\SettlementLedger());
        $this->app->singleton(ServicePeriods\ServicePeriodQueries::class);
        $this->app->singleton(ServicePeriods\ServicePeriodRegistry::class, static fn ($app) => new ServicePeriods\ServicePeriodRegistry(
            $app->make(ServicePeriods\ServicePeriodQueries::class)));
        $this->app->singleton(IssuerRegistry::class);
        $this->app->singleton(IssuerRuleStore::class, static fn ($app) => new IssuerRuleStore($app->make(IssuerRegistry::class),
            static fn () => $app['config']->get('cms.settings.' . self::NAME . '.document_issuers.rules'), self::logger($app), recorder: $app->make(Settings\SettingRecorder::class)));
        $this->app->singleton(IssuerRuleSetting::class, static fn ($app) => new IssuerRuleSetting($app->make(IssuerRuleStore::class), $app->make(Settings\SettingHistory::class),
            $app->make(Settings\SettingRecorder::class), static fn () => $app->make(Settings\SettingChanges::class)));
        $this->app->singleton(DocumentIssuers::class, static fn ($app) => new DocumentIssuers(
            $app->make(IssuerRegistry::class),
            static fn (string $environment, ?\DateTimeInterface $at = null, bool $record = false) => $app->make(IssuerRuleSetting::class)->inForce($environment, $at, $record),
            $app->make(DocumentQueries::class),
            $app->make(DeliveryOperations::class),
            $app->make(CheckpointRepository::class),
            max((int) $app['config']->get('cms.settings.' . self::NAME . '.delivery.lease_seconds', 300), (int) $app['config']->get('cms.settings.' . self::NAME . '.operations.lease_seconds', 300)),
            self::logger($app),
            addressRule: $app->make(Addresses\AddressRule::class),
            addressRequests: $app->make(Addresses\AddressRequests::class),
        ));
        $this->registerAddresses();
        Setup\SetupServices::register($this->app);
        $this->app->afterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(IssuerReviews::KEY) === null
            && $sources->add(new IssuerReviews($app->make(DocumentIssuers::class), $app->make(IssuerRegistry::class), $app->bound('translator') ? $app->make('translator') : null)));
        $this->app->singleton(BuyerMail\BuyerMailSenders::class);
        $this->app->singleton(BuyerMail\BuyerMailSetting::class);
        $this->app->singleton(BuyerMail\BuyerMails::class);
        $this->app->singleton(BuyerMail\MailTemplateSetting::class);
        $this->app->singleton(BuyerMail\PackageMails::class, static fn ($app) => new BuyerMail\PackageMails(new BuyerMail\SiteHtmlMail(), self::logger($app)));
        $this->app->bindIf(BuyerMail\BuyerMailTransport::class, static fn ($app) => new BuyerMail\SiteMailTransport($app->make(BuyerMail\MailTemplateSetting::class)));
        $this->app->bind(BuyerMail\BuyerMailRun::class, static fn ($app) => new BuyerMail\BuyerMailRun(
            $app->make(BuyerMail\BuyerMails::class),
            $app->make(BuyerMail\BuyerMailSenders::class),
            $app->make(BuyerMail\BuyerMailTransport::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentFiles::class),
            static fn () => $app->bound(Commerce\OrderProviderInterface::class) ? $app->make(Commerce\OrderProviderInterface::class) : null,
            self::logger($app),
        ));
        $this->app->afterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(BuyerMail\BuyerMailReviews::KEY) === null
            && $sources->add(new BuyerMail\BuyerMailReviews($app->make(BuyerMail\BuyerMails::class), $app->bound('translator') ? $app->make('translator') : null)));
        $this->app->singleton(DeadlineWatcher::class, static fn ($app) => DeadlineWatcher::fromSettings(
            (array) $app['config']->get('cms.settings.' . self::NAME . '.documents', []),
            $app->make(EventPublisher::class),
        ));
        $this->app->singleton(WebhookRegistry::class);
        $this->app->singleton(WebhookReceipts::class);
        // Inline by default; `queued` fails closed without store_body.
        $this->app->singleton(WebhookHandoff::class, static fn ($app) => $app['config']->get('cms.settings.' . self::NAME . '.webhooks.handoff') === 'queued'
            ? new QueuedWebhookHandoff($app->make(TaskQueue::class), (bool) $app['config']->get('cms.settings.' . self::NAME . '.webhooks.store_body'))
            : $app->make(SynchronousWebhookHandoff::class));
        $this->app->singleton(ConnectorWebhookIntake::class, static function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME . '.webhooks', []);

            return new ConnectorWebhookIntake(
                $app->make(ConnectionRepository::class),
                $app->make(WebhookRegistry::class),
                $app->make(WebhookReceipts::class),
                $app->make(WebhookHandoff::class),
                (int) ($config['max_body_bytes'] ?? 262144),
                (int) ($config['replay_tolerance_seconds'] ?? 300),
                (bool) ($config['store_body'] ?? false),
                self::logger($app),
            );
        });
        // Same site URL as the sCommerce return URLs, so callbacks and return pages share one origin.
        $this->app->singleton(WebhookUrls::class, static fn ($app) => new WebhookUrls(static function () use ($app): string {
            $configured = $app->bound('config') ? trim((string) $app['config']->get('cms.settings.' . self::NAME . '.scommerce.site_url', '')) : '';

            return $configured !== '' ? $configured : (function_exists('evo') ? (string) evo()->getConfig('site_url') : '');
        }));
        $this->app->singleton(WebhookEndpoints::class);
        $this->app->bind(WebhookController::class, static fn ($app) => new WebhookController(
            $app->make(ConnectorWebhookIntake::class),
            (int) $app['config']->get('cms.settings.' . self::NAME . '.webhooks.max_seconds', 20),
        ));
    }

    /** Versions of accounting settings: previewed changes, planned ones, and what each transaction used. */
    private function registerSettings(): void
    {
        $this->app->singleton(Settings\SettingHistory::class);
        $this->app->singleton(Settings\SettingRecorder::class, static fn ($app) => new Settings\SettingRecorder($app->make(Settings\SettingHistory::class), static fn () => $app->make(Crypt::class)));
        $this->app->singleton(Settings\SettingKinds::class, static function ($app) {
            $kinds = new Settings\SettingKinds();
            $kinds->add(new Settings\Kinds\ConnectionSettingKind($app));
            $kinds->add(new Settings\Kinds\MappingSettingKind($app, $app->make(MappingRepository::class)));
            $kinds->add($app->make(IssuerRuleSetting::class));
            $kinds->add($app->make(Periods\AgentNoticeSetting::class));
            $kinds->add($app->make(Periods\BusinessZoneSetting::class));
            $kinds->add($app->make(BuyerMail\BuyerMailSetting::class));
            $kinds->add($app->make(BuyerMail\MailTemplateSetting::class));

            return $kinds;
        });
        $this->app->singleton(Settings\SettingImpacts::class, static function ($app) {
            $impacts = new Settings\SettingImpacts($app->make(SubscriptionRegistry::class), self::logger($app));
            $impacts->add($app->make(IssuerRuleSetting::class));

            return $impacts;
        });
        $this->app->singleton(Settings\SettingChanges::class, static fn ($app) => new Settings\SettingChanges(
            $app->make(Settings\SettingKinds::class),
            $app->make(Settings\SettingHistory::class),
            $app->make(Settings\SettingRecorder::class),
            $app->make(Settings\SettingImpacts::class),
            self::logger($app),
        ));
        $this->app->singleton(Settings\SettingUses::class);
        $this->app->singleton(Profiles\SettingProfiles::class, static fn ($app) => new Profiles\SettingProfiles($app));
        $this->callAfterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Settings\SettingReviews::KEY) === null
            ? $sources->add(new Settings\SettingReviews($app->make(Settings\SettingChanges::class), $app->make(Settings\SettingHistory::class),
                $app->bound('translator') ? $app->make('translator') : null)) : null);
    }

    /** The site's logger, or its `delivery.log_channel` channel; a NullLogger when none is usable. */
    public static function logger($app): LoggerInterface
    {
        try {
            $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
            $channel = (string) $app['config']->get('cms.settings.' . self::NAME . '.delivery.log_channel', '');

            if ($logger !== null && $channel !== '' && method_exists($logger, 'channel')) {
                $logger = $logger->channel($channel);
            }
        } catch (\Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
    }

    /** Every order needs the payer's address: one check for checkout, payments and documents of all order sources. */
    private function registerAddresses(): void
    {
        $app = $this->app;
        $orders = static fn () => $app->bound(Commerce\OrderProviderInterface::class) ? $app->make(Commerce\OrderProviderInterface::class) : null;
        $this->app->singletonIf(Commerce\OrderSources::class);
        $this->app->singleton(Addresses\AddressRule::class);
        $this->app->singleton(Addresses\AddressRequests::class);
        $this->app->singleton(Addresses\PaymentAddresses::class, static fn ($app) => new Addresses\PaymentAddresses(
            $app->make(Addresses\AddressRule::class), $app->make(Addresses\AddressRequests::class), $orders));
        $this->app->bind(AddressDuty::class, static fn ($app) => new AddressDuty($app->make(Addresses\AddressRule::class), $app->make(DocumentIssuers::class),
            $app->make(ConnectionRepository::class), static fn () => $app->make(IssuerRuleStore::class)->setting('live'), self::logger($app)));
        $this->app->bind(Addresses\AddressReviews::class, static fn ($app) => new Addresses\AddressReviews(
            $app->make(Addresses\AddressRule::class),
            $app->make(Addresses\AddressRequests::class),
            $app->make(DocumentIssuers::class),
            $orders,
            static fn () => $app->bound(Addresses\OrderAddressWriter::class) ? $app->make(Addresses\OrderAddressWriter::class) : null,
            $app->make(Commerce\OrderSources::class),
            $app->bound('translator') ? $app->make('translator') : null,
        ));
        $this->app->afterResolving(Review\ReviewSources::class, static fn (Review\ReviewSources $sources, $app) => $sources->get(Addresses\AddressReviews::KEY) === null
            && $sources->add($app->make(Addresses\AddressReviews::class)));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadViewsFrom(dirname(__DIR__) . '/views', self::NAME);
        $this->ensureTranslationFallback();
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->commands([DeliverCommand::class, JobsDrainCommand::class, SubjectFindCommand::class, SubjectExportCommand::class, SubjectEraseCommand::class, SubjectReviewCommand::class,
            DeliveriesCommand::class, ...ConnectionCommand::COMMANDS, ConnectionsSyncCommand::class, Console\ConnectionsCheckCommand::class, DocumentDeadlinesCommand::class,
            DocumentIssuersCommand::class, DocumentIssuerCommand::class, Console\OrderAddressRuleCommand::class, Console\ServicePeriodsExportCommand::class,
            Console\SetupCheckCommand::class, Console\ReviewsDigestCommand::class, Console\AgentHoldNoticesCommand::class, Console\BuyerMailsCommand::class, Console\WebhookBodiesPurgeCommand::class, Console\SecretCreateCommand::class, Console\SecretRotateCommand::class,
            Console\SettingsActivateCommand::class, Console\GuidanceReportCommand::class]);
        Schedules::everyMinute($this->app, 'afina:jobs:drain');
        Schedules::everyMinute($this->app, 'afina:settings:activate');
        Schedules::everyMinute($this->app, 'afina:periods:notices');
        Schedules::everyMinute($this->app, 'afina:buyer-mails:send');
        Schedules::every($this->app, 'afina:documents:deadlines',
            (int) $this->app['config']->get('cms.settings.' . self::NAME . '.documents.deadlines.every_minutes', 5));
        Schedules::everyMinute($this->app, 'afina:documents:issuers');
        Schedules::everyMinute($this->app, 'afina:setup:check --due');
        Schedules::every($this->app, 'afina:webhooks:purge-bodies', 60);
        Schedules::every($this->app, 'afina:connections:check', 5, 20);
        Schedules::daily($this->app, 'afina:reviews:digest', (string) $this->app['config']->get('cms.settings.' . self::NAME . '.reviews.digest_at', '08:00'));

        // Capability guard: sCommerce needs PHP 8.4. Without it no adapter class is loaded.
        if (
            PHP_VERSION_ID >= 80400
            && $this->app['config']->get('cms.settings.' . self::NAME . '.scommerce.enabled', true)
            && class_exists('Seiger\sCommerce\Models\sOrder')
        ) {
            // sCommerce ^1.4.2 carries the delegated payment operations; an older one gets no bridge, not a fatal.
            if (SCommerceBootstrap::supported()) {
                SCommerceBootstrap::register($this->app);
            } else {
                self::logger($this->app)->warning('aFina: the sCommerce bridge is off, sCommerce ^1.4.2 is required.');
            }
        }

        // After the sCommerce guard: the provider lists the sCommerce tools only while the bridge is bound.
        $this->registerMcpTools();

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/webhooks.php');
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/public.php');
        }

        $this->registerSoftListeners();
        $this->registerManagerModule();
    }

    /** Answers to string events of packages aFina never requires; nobody fires them unless those packages exist. */
    private function registerSoftListeners(): void
    {
        // Once per container, however often the provider boots.
        if ($this->app->bound('events') && !$this->app->bound(EdgeBypass::class)) {
            $this->app->instance(EdgeBypass::class, new EdgeBypass());
            $this->app->make('events')->listen(SoftEvents::COLLECT_BYPASS, $this->app->make(EdgeBypass::class));
        }
    }

    /**
     * The module under Modules in the manager. `registerRoutingModule()` refuses outside the
     * backend and wraps the routes in the `mgr` middleware (session, CSRF) and the module ACL.
     */
    private function registerManagerModule(): void
    {
        if ($this->app['config']->get('cms.settings.' . self::NAME . '.manager.enabled', true) && method_exists($this->app, 'registerRoutingModule')) {
            $id = $this->app->registerRoutingModule(self::NAME, dirname(__DIR__) . '/routes/manager.php', $this->moduleIcon());

            if ($id) {
                $this->registerOrderReceiptForm((string) $id);
            }
        }
    }

    /** "How was it paid?" on sCommerce's order page, with its route. */
    private function registerOrderReceiptForm(string $moduleId): void
    {
        // Once per container, however often the provider boots.
        if (!$this->app->bound('events') || $this->app->bound(OrderReceiptForm::class)) {
            return;
        }

        Route::middleware('mgr')->prefix('modules/' . $moduleId)->group(dirname(__DIR__) . '/routes/receipts.php');
        $this->app->singleton(OrderReceiptForm::class, static fn ($app) => new OrderReceiptForm($app));
        $app = $this->app;
        $app->make('events')->listen(OrderReceiptForm::EVENT, static function (array $params = []) use ($app): ?array {
            try {
                return $app->make(OrderReceiptForm::class)->render($params);
            } catch (\Throwable $e) {
                // The order page works without the form.
                self::logger($app)->warning('aFina could not show the payment form on the order page.', ['exception' => $e::class]);

                return null;
            }
        });
    }

    /** The first of MODULE_ICONS the manager can draw: `svg()` throws on a Tabler name the installed set lacks. */
    protected function moduleIcon(): string
    {
        $dir = function_exists('svg') ? $this->tablerSvgDir() : null;
        foreach (self::MODULE_ICONS as $icon) {
            if (!str_starts_with($icon, 'tabler-')) {
                return $icon;
            }
            if ($dir !== null && is_file($dir . '/' . substr($icon, 7) . '.svg')) {
                return $icon;
            }
        }

        return 'fa fa-cube';
    }

    protected function tablerSvgDir(): ?string
    {
        $package = 'secondnetwork/blade-tabler-icons';
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            return null;
        }
        $path = \Composer\InstalledVersions::getInstallPath($package);

        return $path === null ? null : $path . '/resources/svg';
    }

    /** Only English ships: a manager in another language reads English, not raw keys. */
    private function ensureTranslationFallback(): void
    {
        try {
            $translator = $this->app->bound('translator') ? $this->app['translator'] : null;

            if ($translator !== null && method_exists($translator, 'getFallback') && (string) $translator->getFallback() === '') {
                $translator->setFallback('en');
            }
        } catch (\Throwable) {
            // No translator yet: nothing to set.
        }
    }

    /**
     * Offers aFina to AI agents when eMCP (evolution-cms/emcp) is installed. A soft dependency:
     * the tool classes extend Laravel MCP's Tool, which exists only alongside eMCP.
     */
    private function registerMcpTools(): void
    {
        $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

        if (!$this->app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true)
            || !interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') || !class_exists($registry)) {
            return;
        }

        Mcp\Compat::ensure();
        $this->app->make($registry)->register(new Mcp\ToolProvider());
    }
}
