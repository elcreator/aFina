<?php

namespace Elcreator\aFina;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\Crypt;
use EvolutionCMS\ServiceProvider;

/**
 * Package composition.
 *
 * The kernel must install and run with neither sCommerce nor any Finance
 * provider present, so nothing here references them; optional adapters are
 * registered behind capability checks by the cards that add them.
 */
class aFinaServiceProvider extends ServiceProvider
{
    /** Translation and view namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFina';

    public function register(): void
    {
        // In `register()`: console workers resolve bindings before any boot method runs.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aFina.php', 'cms.settings.' . self::NAME);

        // Lazy: a missing key fails closed on first use, not while the site boots.
        $this->app->singleton(Crypt::class, static fn () => Crypt::fromEnvironment());
        $this->app->singleton(ConnectorRegistry::class);
        $this->app->singleton(ConnectionRepository::class);
        $this->app->singleton(ExternalReferenceRepository::class);
        $this->app->singleton(MappingRepository::class);
        $this->app->singleton(SubscriptionRegistry::class);
        $this->app->singleton(EventStore::class);
        $this->app->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher(
            $app->make(SubscriptionRegistry::class),
            (string) $app['config']->get('cms.settings.' . self::NAME . '.residency'),
        ));
        $this->app->singleton(Heartbeat::class);
        $this->app->singleton(DeliveryOperations::class);
        $this->app->singleton(DeliveryWorker::class, static function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME . '.delivery', []);

            return new DeliveryWorker(
                $app->make(SubscriptionRegistry::class),
                $app->make(EventStore::class),
                Backoff::fromConfig($config),
                $app->make(Heartbeat::class),
                (int) ($config['lease_seconds'] ?? 300),
                (int) ($config['batch_size'] ?? 50),
            );
        });
        $this->app->singleton(OperationRunner::class, static fn ($app) => new DatabaseOperationRunner(
            (int) $app['config']->get('cms.settings.' . self::NAME . '.operations.lease_seconds', 300),
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->commands([DeliverCommand::class]);

        // Capability guard: sCommerce needs PHP 8.4. Without it no adapter class is loaded.
        if (
            PHP_VERSION_ID >= 80400
            && $this->app['config']->get('cms.settings.' . self::NAME . '.scommerce.enabled', true)
            && class_exists('Seiger\sCommerce\Models\sOrder')
        ) {
            SCommerceBootstrap::register($this->app);
        }
    }
}
