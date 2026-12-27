<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\OrderAddressWriter;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\SCommerce\Console\BackfillCommand;
use Elcreator\aFina\SCommerce\Console\ManualDaysCommand;
use Elcreator\aFina\SCommerce\Console\PaidStatusCommand;
use Elcreator\aFina\SCommerce\Console\ScanCommand;
use Elcreator\aFina\SCommerce\Payments\PaymentBridge;
use Elcreator\aFina\SCommerce\Payments\RecordedCaptures;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;

/**
 * Wires the adapter into a running site. Referenced only after the capability check in the
 * service provider (PHP 8.4 and the sOrder class), so a site without sCommerce never loads any class of this namespace.
 */
final class SCommerceBootstrap
{
    public const ORDER_MODEL = 'Seiger\sCommerce\Models\sOrder';
    public const PAYMENT_MODEL = 'Seiger\sCommerce\Models\sOrderPayment';
    public const FACADE = 'Seiger\sCommerce\sCommerce';
    /** Dispatched with the unsaved order by every checkout, the last hook before the order is stored. */
    public const BEFORE_ORDER_CREATE = 'sCommerce.BeforeOrderCreate';

    /** Dispatched with the rules both checkouts validate by. */
    public const VALIDATION_RULES = 'sCommerce.CheckoutValidationRules';

    public const SCAN_COMMAND = 'afina:scommerce:scan';

    /** sCommerce domain events (`order-events`) of orders and their ledger; each carries `orderId`. */
    public const DOMAIN_EVENTS = [
        'sCommerce.OrderCreated', 'sCommerce.OrderUpdated', 'sCommerce.OrderStatusChanged', 'sCommerce.OrderPaymentStatusChanged',
        'sCommerce.OrderCancelled', 'sCommerce.OrderDeleted', 'sCommerce.PaymentRecorded', 'sCommerce.PaymentStatusChanged',
    ];

    /** sCommerce ^1.4.2 declares the delegated payment operations the payment method implements. */
    public static function supported(): bool
    {
        return interface_exists('Seiger\\sCommerce\\Interfaces\\DelegatedPaymentOperationsInterface');
    }

    /**
     * Idempotent per container: listeners, observers, the legacy hook, the adapter binding, the scan command
     * (`afina:scommerce:scan`, every minute in the CMS scheduler) and the backfill (`afina:scommerce:backfill`
     * and its job type) are added once. Domain events are the primary source (committed, coalesced per operation); the observers, the hook and the scan are fallbacks. All of them
     * go through OrderIngest, so one change gives one event.
     *
     * OrderProviderInterface resolves to the adapter unless another order source bound it first.
     */
    public static function register(Container $app, string $orderModel = self::ORDER_MODEL, string $paymentModel = self::PAYMENT_MODEL): void
    {
        if ($app->bound(SCommerceAdapter::class)) {
            return;
        }

        if (!$app->bound(ElectronicReasons::class)) {
            $app->singleton(ElectronicReasons::class, static fn ($app) => new ElectronicReasons(self::logger($app)));
        }

        $app->singletonIf(AddressRule::class);
        $app->singletonIf(AddressRequests::class);
        $app->singleton(ElectronicDelivery::class, static fn ($app) => ElectronicDelivery::fromSettings(
            $app->bound('config') ? (array) $app['config']->get('cms.settings.aFina', []) : [],
            $app->make(ElectronicReasons::class),
        ));
        $app->singleton(BuyerDocuments::class, static fn ($app) => new BuyerDocuments(self::logger($app)));

        // One mapper for ingest and reads, so both fingerprint alike.
        if (!$app->bound(OrderMapper::class)) {
            $app->singleton(OrderMapper::class, static fn ($app) => OrderMapper::fromSettings(
                $app->bound('config') ? (array) $app['config']->get('cms.settings.aFina', []) : [],
                self::providerOf($app),
                $app->make(ElectronicDelivery::class),
            ));
        }

        if (!$app->bound(OrderSources::class)) {
            $app->singleton(OrderSources::class);
        }

        $app->make(OrderSources::class)->registerCaptureRecords(OrderMapper::SOURCE, new RecordedCaptures());

        $app->singleton(OrderIngest::class, static fn ($app) => new OrderIngest($app->make(EventPublisher::class), $app->make(OrderMapper::class),
            addresses: $app->make(AddressRequests::class)));
        $app->bindIf(OrderAddressWriter::class, static fn ($app) => new OrderAddresses($app->make(SCommerceAdapter::class)));
        $app->singleton(SCommerceAdapter::class, static function ($app) use ($orderModel) {
            $facade = self::FACADE;

            return new SCommerceAdapter($orderModel, $app->make(OrderMapper::class), $app->make(OrderIngest::class),
                static fn (string $key): bool => class_exists($facade) && $facade::supportsIntegration($key));
        });
        $app->bindIf(OrderProviderInterface::class, static fn ($app) => $app->make(SCommerceAdapter::class));
        $app->bindIf(OrderQueryProviderInterface::class, static fn ($app) => $app->make(SCommerceAdapter::class));
        $app->singleton(OrderScanner::class, static fn ($app) => new OrderScanner($app->make(SCommerceAdapter::class), $app->make(OrderIngest::class)));
        $app->singleton(OrderBackfill::class, static fn ($app) => new OrderBackfill(
            $app->make(SCommerceAdapter::class),
            $app->make(OrderIngest::class),
            $app->make(OrderScanner::class),
            $app->make(CheckpointRepository::class),
            $app->bound(TaskQueue::class) ? $app->make(TaskQueue::class) : new DatabaseTaskQueue($app->make(JobHandlerRegistry::class)),
            $app->make(SubscriptionRegistry::class),
            null,
            self::logger($app),
        ));

        // As Schedules: also when the registry was resolved before this boot.
        $jobs = static fn (JobHandlerRegistry $registry) => $registry->register(OrderBackfill::JOB_TYPE, OrderBackfillJob::class);
        $app->afterResolving(JobHandlerRegistry::class, $jobs);

        if ($app->resolved(JobHandlerRegistry::class)) {
            $jobs($app->make(JobHandlerRegistry::class));
        }

        $adapter = $app->make(SCommerceAdapter::class);
        $ingest = $app->make(OrderIngest::class);

        $orders = new OrderObserver($ingest, $adapter);

        foreach (['saved', 'deleted', 'restored'] as $event) {
            $orderModel::$event($orders);
        }

        if (class_exists($paymentModel)) {
            $payments = new OrderObserver($ingest, $adapter, 'order_id');
            $paymentModel::saved($payments);
            $paymentModel::deleted($payments);
        }

        $app->make('events')->listen(self::DOMAIN_EVENTS, static function (array $payload = []) use ($adapter, $ingest): void {
            try {
                // Payment events carry no order row, so every event re-reads the committed order.
                $row = isset($payload['orderId']) ? $adapter->row((string) $payload['orderId']) : null;

                if ($row !== null) {
                    $ingest->ingest($row);
                }
            } catch (\Throwable) {
                // The scan recovers it; sCommerce only logs listener failures.
            }
        });

        $app->make('events')->listen(self::BEFORE_ORDER_CREATE, static function (array $payload = []) use ($app): void {
            try {
                if (($payload['order'] ?? null) instanceof Model) {
                    $app->make(ElectronicDelivery::class)->applyTo($payload['order']);
                }
            } catch (\Throwable $e) {
                // The order is placed as before; its snapshot still tells the electronic delivery.
                self::logger($app)?->warning('aFina could not mark the electronic delivery of a new order.', ['exception' => $e::class]);
            }
        });

        $app->make('events')->listen(self::VALIDATION_RULES, static function (array $payload = []) use ($app): void {
            $app->make(CheckoutAddress::class)->rules($payload);
        });
        // Not caught: the exception is what keeps sCommerce from storing the order.
        $app->make('events')->listen(self::BEFORE_ORDER_CREATE, static function (array $payload = []) use ($app): void {
            if (($payload['order'] ?? null) instanceof Model) {
                $app->make(CheckoutAddress::class)->beforeCreate($payload['order'], (string) ($payload['source'] ?? ''));
            }
        });

        // Legacy Evolution hook of bulk and manager paths; the params carry the order as `item`.
        $app->make('events')->listen('evolution.sCommerceAfterOrderSave', static function (array $params = []) use ($adapter, $ingest): void {
            $item = $params['item'] ?? null;
            $id = is_object($item) ? ($item->id ?? null) : ($item['id'] ?? null);
            $row = $id === null ? null : $adapter->row((string) $id);

            if ($row !== null) {
                try {
                    $ingest->ingest($row);
                } catch (\Throwable) {
                    // The scan recovers it; a hook must not break the manager action.
                }
            }
        });

        // The scan is the fallback of every path above, so it has to run on its own.
        Artisan::starting(static fn ($artisan) => $artisan->resolveCommands([ScanCommand::class, BackfillCommand::class, PaidStatusCommand::class, ManualDaysCommand::class]));
        Schedules::everyMinute($app, self::SCAN_COMMAND);

        PaymentBridge::register($app, $paymentModel);
    }

    /**
     * The provider of an aFina connection by public id, for the payment method of a snapshot; null for a
     * connection that does not exist. Read each time (one unique-key lookup): a cached value would outlive a
     * deleted connection in a long-running worker and make its snapshots differ from other processes'.
     *
     * @return \Closure(string): ?string
     */
    private static function providerOf(Container $app): \Closure
    {
        return static function (string $publicId) use ($app): ?string {
            if (!$app->bound(ConnectionRepository::class)) {
                return null;
            }

            try {
                return $app->make(ConnectionRepository::class)->getByPublicId($publicId)->provider();
            } catch (ConnectionException) {
                return null;
            }
        };
    }

    /** The site's logger; null when its binding is missing or cannot be resolved. */
    private static function logger($app): ?\Psr\Log\LoggerInterface
    {
        try {
            $logger = $app->bound(\Psr\Log\LoggerInterface::class) ? $app->make(\Psr\Log\LoggerInterface::class) : null;
        } catch (\Throwable) {
            return null;
        }

        return $logger instanceof \Psr\Log\LoggerInterface ? $logger : null;
    }
}
