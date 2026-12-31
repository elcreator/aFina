<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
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

    public static function register(Container $app, string $paymentModel = SCommerceBootstrap::PAYMENT_MODEL): void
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
            self::returnUrls($app),
            static fn (): ?string => is_callable([SCommerceBootstrap::FACADE, 'currentCurrency']) ? (string) call_user_func([SCommerceBootstrap::FACADE, 'currentCurrency']) : null,
        ));
        $app->singleton(LedgerMethods::class, static fn ($app) => new LedgerMethods($app->make(SCommerceAdapter::class), $app->make(ConnectionRepository::class), $app->make(CheckpointRepository::class), self::logger($app)));
        $app->singleton(LedgerSubscriber::class, static fn ($app) => new LedgerSubscriber($app->make(SCommerceAdapter::class), $app->make(SCommerceLedger::class), self::logger($app), $app->make(LedgerMethods::class)));

        if ($app->bound(PaymentRefunder::class)) {
            $app->singleton(PaymentOperations::class, static fn ($app) => new PaymentOperations($app->make(ConnectionRepository::class),
                $app->make(ProviderRegistry::class), $app->make(PaymentRefunder::class), $app->make(SCommerceLedger::class), self::logger($app)));
        }

        // Before any Minimiser is built from the config.
        LedgerSubscriber::installPolicy($app->make('config'));

        // Present in every process that publishes, so captures fan out to the ledger consumer.
        $subscribe = static fn (SubscriptionRegistry $registry) => $app->make(LedgerSubscriber::class)->register($registry, $app->make('config'));

        if ($app->resolved(SubscriptionRegistry::class)) {
            $subscribe($app->make(SubscriptionRegistry::class));
        }

        $app->afterResolving(SubscriptionRegistry::class, $subscribe);

        self::shopPayments($app, $paymentModel);

        if (class_exists(Artisan::class)) {
            Artisan::starting(static fn (Artisan $artisan) => $artisan->resolveCommands([AddPaymentMethodCommand::class]));
        }
    }

    /** Payments the shop took itself, unless `scommerce.shop_payments` is off; the scan command recovers missed ones. */
    private static function shopPayments(Container $app, string $paymentModel): void
    {
        if (!class_exists($paymentModel)) {
            return;
        }

        $app->singleton(ShopPayments::class, static fn ($app) => new ShopPayments(
            $paymentModel,
            $app->make(SCommerceAdapter::class),
            $app->make(InternalPayments::class),
            $app->make(CheckpointRepository::class),
            self::logger($app),
            (bool) $app->make('config')->get('cms.settings.aFina.scommerce.shop_payments', true),
            $app->make(ManualMoney::class),
            $app->make('config')->get('cms.settings.aFina.scommerce.paid_status', 'review') !== 'capture',
        ));

        $app->singleton(ManualMoney::class, static fn ($app) => new ManualMoney(
            $app->make(SCommerceAdapter::class),
            $app->make(InternalPayments::class),
            $app->make(ManualReceipts::class),
            static fn (int $row) => $app->make(ShopPayments::class)->counted($row),
        ));
        $app->singleton(EarlierCaptures::class, static fn ($app) => new EarlierCaptures($app->make(ManualMoney::class), $app->make(InternalPayments::class)));
        $reviews = static fn (ReviewSources $sources) => $sources->get(ManualMoneyReviews::KEY) === null
            && $sources->add(new ManualMoneyReviews($app->make(ManualMoney::class), $app->bound('translator') ? $app->make('translator') : null));

        if ($app->resolved(ReviewSources::class)) {
            $reviews($app->make(ReviewSources::class));
        }

        $app->afterResolving(ReviewSources::class, $reviews);

        // An accounting service's copy of a receipt recorded here, with the same reference, is that receipt.
        $recognise = static fn (ExternalMoneyLedger $ledger) => $ledger->recognise(static fn (string $payment): ?string => $app->make(ManualMoney::class)->referenceOf($payment));

        if ($app->resolved(ExternalMoneyLedger::class)) {
            $recognise($app->make(ExternalMoneyLedger::class));
        }

        $app->afterResolving(ExternalMoneyLedger::class, $recognise);

        // A refund recorded in the shop before the provider reports it is not refunded again through aFina.
        $outside = static fn (PaymentRefunder $refunder) => $refunder->countOutside(static fn (object $payment): array => $app->make(ManualMoney::class)->refundedOutside($payment));

        if ($app->resolved(PaymentRefunder::class)) {
            $outside($app->make(PaymentRefunder::class));
        }

        $app->afterResolving(PaymentRefunder::class, $outside);

        $app->singleton(ManualReceipts::class, static fn ($app) => new ManualReceipts(
            $app->make(SCommerceAdapter::class),
            $app->make(ProviderRegistry::class),
            (array) $app->make('config')->get('cms.settings.aFina.scommerce.manual_methods', ManualReceipts::EXTRA),
            static function (string $code) use ($app): ?string {
                $key = 'aFina::global.manual_method_' . $code;
                $text = $app->bound('translator') ? $app->make('translator')->get($key) : $key;

                return is_string($text) && $text !== $key ? $text : null;
            },
        ));

        $source = static fn (ProviderRegistry $providers) => $providers->registerInternalSource(ShopPayments::SOURCE);

        if ($app->resolved(ProviderRegistry::class)) {
            $source($app->make(ProviderRegistry::class));
        }

        $app->afterResolving(ProviderRegistry::class, $source);

        // sCommerce dispatches both after its commit, so the order is already paid when a consumer reads it.
        foreach (['sCommerce.PaymentRecorded' => true, 'sCommerce.PaymentStatusChanged' => false] as $event => $created) {
            $app->make('events')->listen($event, static function (array $payload = []) use ($app, $created): void {
                try {
                    $app->make(ShopPayments::class)->reported((int) ($payload['paymentId'] ?? 0), $created);
                } catch (\Throwable $e) {
                    self::logger($app)->warning('aFina could not record a sCommerce payment; the scan retries it.', ['exception' => $e::class]);
                }
            });
        }
    }

    /** From `scommerce.return_urls`, resolved against `scommerce.site_url` or else the site URL of Evolution CMS. */
    private static function returnUrls(Container $app): ReturnUrls
    {
        $config = $app->make('config');

        return new ReturnUrls(static fn (): array => (array) $config->get('cms.settings.aFina.scommerce.return_urls', []), static function () use ($app, $config): string {
            $configured = trim((string) $config->get('cms.settings.aFina.scommerce.site_url', ''));

            if ($configured !== '') {
                return $configured;
            }

            $site = function_exists('evo') ? (string) evo()->getConfig('site_url') : '';

            return $site !== '' || !$app->bound('url') ? $site : (string) $app->make('url')->to('/');
        }, self::logger($app));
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
