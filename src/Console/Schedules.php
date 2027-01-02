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
        self::every($app, $command, 1);
    }

    /** Once a day at $time (HH:MM, server time). */
    public static function daily(Container $app, string $command, string $time): void
    {
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1 ? $time : '08:00';

        $add = static function (Schedule $schedule) use ($command, $time): void {
            foreach ($schedule->events() as $event) {
                if ((string) ($event->description ?? '') === $command) {
                    return;
                }
            }

            $schedule->command($command)->dailyAt($time)->withoutOverlapping()->name($command);
        };

        $app->afterResolving(Schedule::class, $add);

        if ($app->resolved(Schedule::class)) {
            $add($app->make(Schedule::class));
        }
    }

    /**
     * Every $minutes minutes (1 to 60) from the top of the hour.
     *
     * @param int $blockedMinutes how long a run that died may hold up the next ones
     */
    public static function every(Container $app, string $command, int $minutes, int $blockedMinutes = 1440): void
    {
        $minutes = max(1, min(60, $minutes));

        $add = static function (Schedule $schedule) use ($command, $minutes, $blockedMinutes): void {
            foreach ($schedule->events() as $event) {
                if ((string) ($event->description ?? '') === $command) {
                    return;
                }
            }

            $event = $schedule->command($command);
            $minutes === 1 ? $event->everyMinute() : $event->cron(($minutes === 60 ? '0' : "*/{$minutes}") . ' * * * *');
            $event->withoutOverlapping($blockedMinutes)->name($command);
        };

        // As ServiceProvider::callAfterResolving(): also when the Schedule was resolved before this boot.
        $app->afterResolving(Schedule::class, $add);

        if ($app->resolved(Schedule::class)) {
            $add($app->make(Schedule::class));
        }
    }
}
