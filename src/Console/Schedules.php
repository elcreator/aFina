<?php

namespace Elcreator\aFina\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;

/**
 * Adds recurring aFina commands to the CMS scheduler, so the site's `schedule:run` cron line runs them.
 * Idempotent per Schedule: a second boot or a re-resolution never adds a second entry.
 */
final class Schedules
{
    public static function everyMinute(Container $app, string $command): void
    {
        $add = static function (Schedule $schedule) use ($command): void {
            foreach ($schedule->events() as $event) {
                if ((string) ($event->description ?? '') === $command) {
                    return;
                }
            }

            $schedule->command($command)->everyMinute()->withoutOverlapping()->name($command);
        };

        // As ServiceProvider::callAfterResolving(): also when the Schedule was resolved before this boot.
        $app->afterResolving(Schedule::class, $add);

        if ($app->resolved(Schedule::class)) {
            $add($app->make(Schedule::class));
        }
    }
}
