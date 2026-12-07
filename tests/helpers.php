<?php

use Carbon\Carbon;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/**
 * Shared setup for the suite. Helpers are prefixed `afina` so they never
 * collide with another package's.
 */

/** The package root, for tests that read its files. */
function afinaPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/**
 * A fresh container with an in-memory SQLite database whose schema is built by
 * the package's real migrations, plus an empty config repository.
 *
 * With a file path, a second connection `peer` opens the same file, for tests
 * that need two sessions. Lock waits fail at once instead of blocking.
 */
function afinaBoot(?string $file = null): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    // Own container: the capsule keeps its connection settings in that container's config.
    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $file ?? ':memory:', 'prefix' => '', 'busy_timeout' => 0]);

    if ($file !== null) {
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 0], 'peer');
    }
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    AfinaTestCore::$config = [];
    AfinaTestCore::$loginUserId = 0;
    AfinaTestCore::$permissions = [];

    $files = glob(afinaPath('database/migrations/*.php')) ?: [];
    sort($files);
    // Each require of a migration declares a new anonymous class that is never freed: load each once.
    static $migrations = [];

    foreach ($files as $file) {
        ($migrations[$file] ??= require $file)->up();
    }

    return $container;
}

/** Moves the test clock forward. */
function afinaAdvance(int $seconds): void
{
    Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
}

function afinaRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}
