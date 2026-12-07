<?php

namespace Elcreator\aFina;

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
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
    }
}
