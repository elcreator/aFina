<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Events\EventPublisher;
use Illuminate\Contracts\Container\Container;

/**
 * Wires the adapter into a running site. Referenced only after the capability check in the
 * service provider (PHP 8.4 and the sOrder class), so a site without sCommerce never loads any class of this namespace.
 */
final class SCommerceBootstrap
{
    public const ORDER_MODEL = 'Seiger\sCommerce\Models\sOrder';
    public const PAYMENT_MODEL = 'Seiger\sCommerce\Models\sOrderPayment';
    public const FACADE = 'Seiger\sCommerce\sCommerce';

    /** Idempotent per container: observers, the legacy hook and the adapter binding are added once. */
    public static function register(Container $app, string $orderModel = self::ORDER_MODEL, string $paymentModel = self::PAYMENT_MODEL): void
    {
        if ($app->bound(SCommerceAdapter::class)) {
            return;
        }

        $app->singleton(OrderIngest::class, static fn ($app) => new OrderIngest($app->make(EventPublisher::class)));
        $app->singleton(SCommerceAdapter::class, static function ($app) use ($orderModel) {
            $facade = self::FACADE;

            return new SCommerceAdapter($orderModel, new OrderMapper(), $app->make(OrderIngest::class),
                static fn (string $key): bool => class_exists($facade) && method_exists($facade, 'supportsIntegration') && $facade::supportsIntegration($key));
        });
        $app->singleton(OrderScanner::class, static fn ($app) => new OrderScanner($app->make(SCommerceAdapter::class), $app->make(OrderIngest::class)));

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
    }
}
