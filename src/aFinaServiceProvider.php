<?php

namespace Elcreator\aFina;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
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
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
    }
}
