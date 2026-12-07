<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Wires sCommerce payment methods to Finance. Called by SCommerceBootstrap, so it runs only
 * behind the sCommerce capability guard; it does nothing unless sCommerce has payment methods
 * and Finance is registered.
 */
final class PaymentBridge
{
    public const BASE_METHOD = 'Seiger\sCommerce\Payment\BasePaymentMethod';

    public static function register(Container $app): void
    {
        if (!class_exists(self::BASE_METHOD) || !$app->bound(PaymentInitiator::class) || $app->bound(CheckoutPayments::class)) {
            return;
        }

        $app->singleton(SCommerceLedger::class);
        $app->singleton(PaymentMethodCatalog::class, static fn ($app) => new PaymentMethodCatalog($app->make(ConnectionRepository::class), $app->make(ProviderRegistry::class)));
        $app->singleton(CheckoutPayments::class, static fn ($app) => new CheckoutPayments(
            $app->make(SCommerceAdapter::class),
            $app->make(ConnectionRepository::class),
            $app->make(ProviderRegistry::class),
            $app->make(PaymentInitiator::class),
            self::logger($app),
        ));
        $app->singleton(LedgerSubscriber::class, static fn ($app) => new LedgerSubscriber($app->make(SCommerceAdapter::class), $app->make(SCommerceLedger::class), self::logger($app)));

        // Before any Minimiser is built from the config.
        LedgerSubscriber::installPolicy($app->make('config'));

        // Present in every process that publishes, so captures fan out to the ledger consumer.
        $subscribe = static fn (SubscriptionRegistry $registry) => $app->make(LedgerSubscriber::class)->register($registry, $app->make('config'));

        if ($app->resolved(SubscriptionRegistry::class)) {
            $subscribe($app->make(SubscriptionRegistry::class));
        }

        $app->afterResolving(SubscriptionRegistry::class, $subscribe);

        if (class_exists(Artisan::class)) {
            Artisan::starting(static fn (Artisan $artisan) => $artisan->resolveCommands([AddPaymentMethodCommand::class]));
        }
    }

    private static function logger(Container $app): LoggerInterface
    {
        try {
            $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
        } catch (\Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
    }
}
