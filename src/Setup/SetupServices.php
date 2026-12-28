<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Advice\AdviceNotes;
use Elcreator\aFina\Advice\Questionnaires;
use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Contracts\Container\Container;

/** The setup checks in the container, with aFina's own. */
final class SetupServices
{
    private const CHECKS = [Checks\WorkersCheck::class, Checks\ConnectionStatusCheck::class, Checks\PermissionsCheck::class, Checks\IssuersCheck::class, Checks\RoutesCheck::class,
        Checks\AddressesCheck::class, Checks\MappingsCheck::class, Checks\RefundsCheck::class, Checks\FeaturesCheck::class, Checks\SynchronizationCheck::class, Checks\DecisionsCheck::class,
        Checks\ProviderZoneCheck::class, Checks\BusinessZoneCheck::class];

    public static function register(Container $app): void
    {
        $app->singleton(SetupChecks::class, static function ($app) {
            $checks = new SetupChecks();

            foreach (self::CHECKS as $check) {
                $checks->add(new $check($app));
            }

            return $checks;
        });
        $app->singleton(AdviceNotes::class);
        $app->singleton(Questionnaires::class, static fn ($app) => new Questionnaires($app));
        $app->singleton(SetupHealth::class, static fn ($app) => new SetupHealth(
            $app->make(SetupChecks::class),
            new SetupState($app),
            aFinaServiceProvider::logger($app),
            (int) $app['config']->get('cms.settings.' . aFinaServiceProvider::NAME . '.setup.outdated_minutes', 60),
        ));
    }
}
