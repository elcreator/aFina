<?php

namespace Elcreator\aFina\Finance;

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\PaymentAddresses;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Finance\Console\ProcessReceiptsCommand;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMoneyReviews;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFina\Finance\External\ManualEvidence;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\TreatmentDecisions;
use Elcreator\aFina\Finance\Payments\ConnectionTester;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\Payments\CaptureErrors;
use Elcreator\aFina\Finance\Payments\LateCaptures;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PendingPayments;
use Elcreator\aFina\Finance\Payments\RefundReconciliation;
use Elcreator\aFina\Finance\Payments\TreatmentReviews;
use Elcreator\aFina\Finance\Payments\UnclearCreates;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
use Elcreator\aFina\Finance\Webhooks\PaymentWebhookUrls;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Payments\ExternalMoneyReports;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFina\Payments\PaymentSettlements;
use Elcreator\aFina\Payments\RefundRequestDecisions;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\EncryptedColumns;
use EvolutionCMS\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Finance composition, discovered on its own: the kernel provider never
 * references Finance. Provider packages call
 * `app(ProviderRegistry::class)->registerProvider($manifest, $class)` from their
 * own provider; nothing is enabled or contacted at boot. Internal payment sources
 * register with `registerInternalSource($id)` and record through InternalPayments.
 */
class FinanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProviderRegistry::class);
        $this->app->singleton(SubscriptionInvoices::class);
        $this->app->singleton(SubscriptionStates::class, static fn ($app) => new SubscriptionStates(
            $app->make(EventPublisher::class),
            (bool) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.subscriptions.trialing_as_active', true) : true),
        ));
        $this->app->singleton(RecurringPayments::class, static fn ($app) => new RecurringPayments(
            $app->make(ConnectionRepository::class),
            $app->make(ProviderRegistry::class),
            $app->make(OperationRunner::class),
            $app->make(SubscriptionStates::class),
            $app->bound(AddressRule::class) ? $app->make(AddressRule::class) : null,
        ));
        $this->app->singleton(PaymentJournal::class);
        $this->app->singleton(PaymentQueries::class, static fn ($app) => new PaymentQueries(
            sources: $app->bound(OrderSources::class) ? $app->make(OrderSources::class) : null,
        ));
        $this->app->singleton(RefundQueries::class);
        $this->app->when([ReceiptProcessor::class, WebhookReceiver::class])->needs(LoggerInterface::class)
            ->give(static fn ($app) => aFinaServiceProvider::logger($app));
        $this->app->singleton(ReceiptProcessor::class);
        EncryptedColumns::add(ReceiptProcessor::TABLE, 'payload');
        $this->app->singleton(ReceiptQuarantine::class);
        $this->app->singleton(WebhookReceiver::class);
        $this->app->singleton(PaymentWebhookUrls::class);
        $this->app->singleton(PaymentInitiator::class, static fn ($app) => new PaymentInitiator(
            $app->make(ConnectionRepository::class),
            $app->make(ProviderRegistry::class),
            $app->make(OperationRunner::class),
            $app->make(EventPublisher::class),
            (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.max_failed_attempts', 5) : 5),
            (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.failed_attempts_window_minutes', 1440) : 1440),
            $app->make(PendingPayments::class),
            $app->bound(PaymentAddresses::class) ? $app->make(PaymentAddresses::class) : null,
        ));
        $this->app->singleton(PendingPayments::class, static fn ($app) => new PendingPayments(
            $app->make(ConnectionRepository::class),
            $app->make(ProviderRegistry::class),
            $app->make(PaymentJournal::class),
            firstAfterMinutes: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.pending_poll_after_minutes', 10) : 10),
            maxMinutes: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.recover_max_minutes', 360) : 360),
            logger: $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
        ));
        $this->app->singleton(ConnectionTester::class);
        $this->app->singleton(ApprovalCaptures::class);
        $this->app->singleton(PaymentCancels::class);
        $this->app->bind(PaymentCancellations::class, PaymentCancels::class);
        $this->app->singleton(UnclearCreates::class);
        $this->app->bind(PaymentSettlements::class, UnclearCreates::class);
        // As callAfterResolving(): also when the sources were resolved before Finance registered.
        $this->callAfterResolving(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get(LateCaptures::KEY) === null
            && $sources->add(new LateCaptures($app->bound('translator') ? $app->make('translator') : null)));
        $this->callAfterResolving(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get(CaptureErrors::KEY) === null
            && $sources->add(new CaptureErrors($app->bound('translator') ? $app->make('translator') : null)));
        $this->callAfterResolving(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get(TreatmentReviews::KEY) === null
            && $sources->add(new TreatmentReviews($app->make(TreatmentDecisions::class), $app->bound('translator') ? $app->make('translator') : null)));
        $this->app->afterResolving(ConnectionSources::class, static fn (ConnectionSources $sources, $app) => $sources->add(
            new FinanceConnectionSource($app->make(ProviderRegistry::class), static fn () => $app->make(ConnectionTester::class)),
        ));
        $this->callAfterResolving(CapabilityRegistry::class, static fn (CapabilityRegistry $registry) => $registry->registerKernel(FinanceCapabilities::PROVIDER, FinanceCapabilities::declaration(...)));
        $this->app->singleton(InternalPayments::class);
        $this->app->singleton(ExternalOrigins::class);
        $this->app->singleton(ExternalMoneyLedger::class);
        $this->app->bind(ExternalMoneyReports::class, ManualEvidence::class);
        // Money a person reports with evidence from a service no package reads (afina.external_money.report).
        $this->callAfterResolving(ProviderRegistry::class, static function (ProviderRegistry $providers): void {
            if (!$providers->has(ManualEvidence::SOURCE)) {
                $providers->registerInternalSource(ManualEvidence::SOURCE);
            }
        });
        $this->callAfterResolving(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get(ExternalMoneyReviews::KEY) === null
            && $sources->add(new ExternalMoneyReviews($app->make(ExternalMoneyLedger::class), $app->bound('translator') ? $app->make('translator') : null)));
        $this->app->singleton(PaymentRefunder::class, static fn ($app) => new PaymentRefunder(
            $app->make(ConnectionRepository::class),
            $app->make(ProviderRegistry::class),
            $app->make(OperationRunner::class),
            $app->make(PaymentJournal::class),
            recoverMaxMinutes: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.recover_max_minutes', 360) : 360),
            providerPendingMaxDays: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.provider_pending_max_days', 30) : 30),
            logger: aFinaServiceProvider::logger($app),
        ));
        $this->app->singleton(RefundReconciliation::class, static fn ($app) => new RefundReconciliation(
            $app->make(ConnectionRepository::class),
            $app->make(ProviderRegistry::class),
            $app->make(PaymentJournal::class),
            days: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.refund_scan_days', 30) : 30),
            firstAfterHours: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.refund_scan_first_hours', 24) : 24),
            maxDays: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.refund_scan_max_days', 3) : 3),
            logger: aFinaServiceProvider::logger($app),
        ));
        $this->app->singleton(RefundRequests::class, static fn ($app) => new RefundRequests(
            $app->make(PaymentRefunder::class),
            $app->make(EventPublisher::class),
            bankDays: (int) ($app->bound('config') ? $app['config']->get('cms.settings.aFina.finance.refund_bank_days', 10) : 10),
        ));
        // The admin layer decides requests through this kernel contract, never through Finance classes.
        $this->app->bind(RefundRequestDecisions::class, RefundRequests::class);
    }

    public function boot(): void
    {
        require __DIR__ . '/routes.php';
        $this->commands([ProcessReceiptsCommand::class, RecoverCommand::class]);
        // Stored receipts, unclear refunds and owed captures settle only through these runs.
        Schedules::everyMinute($this->app, 'afina:finance-receipts');
        Schedules::everyMinute($this->app, 'afina:finance:recover');
    }
}
