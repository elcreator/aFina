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
 * The connection settings of the opt-in server database (`AFINA_TEST_DB=pgsql|mysql`, with
 * `AFINA_TEST_DB_HOST/PORT/NAME/USER/PASS`), or null for the default in-memory SQLite.
 */
function afinaServerConnection(): ?array
{
    $driver = getenv('AFINA_TEST_DB') ?: 'sqlite';

    if ($driver === 'sqlite') {
        return null;
    }

    if (!in_array($driver, ['pgsql', 'mysql'], true)) {
        throw new InvalidArgumentException("AFINA_TEST_DB must be sqlite, pgsql or mysql, got {$driver}.");
    }

    $env = static fn (string $key, string $default): string => getenv('AFINA_TEST_DB_' . $key) ?: $default;
    $config = [
        'driver' => $driver,
        'host' => $env('HOST', '127.0.0.1'),
        'port' => $env('PORT', $driver === 'pgsql' ? '5432' : '3306'),
        'database' => $env('NAME', 'afina'),
        'username' => $env('USER', 'afina'),
        'password' => $env('PASS', 'afina'),
        'prefix' => '',
    ];

    return $driver === 'pgsql'
        ? $config + ['charset' => 'utf8', 'schema' => 'public']
        : $config + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
}

/** Whether the suite runs on a server database instead of in-memory SQLite. */
function afinaOnServer(): bool
{
    return afinaServerConnection() !== null;
}

/**
 * A fresh container with an in-memory SQLite database whose schema is built by
 * the package's real migrations (or a dropped-and-rebuilt server schema), plus an empty config repository.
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
    $server = afinaServerConnection();

    if ($server !== null) {
        $capsule->addConnection($server);
        // The peer is a second session on the same database.
        $file !== null && $capsule->addConnection($server, 'peer');
    } else {
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $file ?? ':memory:', 'prefix' => '', 'busy_timeout' => 0]);
        $file !== null && $capsule->addConnection(['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 0], 'peer');
    }
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());

    // A server database keeps its tables between tests: start from an empty schema.
    $server !== null && $capsule->schema()->dropAllTables();
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    // A real sCommerce on the autoload path would switch the bridge on in a bare container (no events bus, no engine).
    // Tests of the bridge itself build their own container.
    if (afinaRealSCommerce()) {
        $container['config']->set('cms.settings.aFina.scommerce.enabled', false);
    }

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

/**
 * One rule for every sCommerce test support file: the real sCommerce on PHP 8.4+ when installed, else stubs and fakes.
 * Decided once, before any stub can declare the interface (the stubs would otherwise look like the real package).
 */
function afinaRealSCommerce(): bool
{
    static $real = null;

    return $real ??= PHP_VERSION_ID >= 80400 && interface_exists('Seiger\\sCommerce\\Interfaces\\PaymentMethodInterface');
}

afinaRealSCommerce();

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

/** Binds a real Schedule (with no-op mutexes) as the container's singleton, resolved before any provider boots. */
function afinaSchedule(Container $app): Illuminate\Console\Scheduling\Schedule
{
    // The Schedule builds its mutexes from the global container.
    $app->instance(Illuminate\Console\Scheduling\EventMutex::class, new class implements Illuminate\Console\Scheduling\EventMutex {
        public function create(Illuminate\Console\Scheduling\Event $event): bool
        {
            return true;
        }

        public function exists(Illuminate\Console\Scheduling\Event $event): bool
        {
            return false;
        }

        public function forget(Illuminate\Console\Scheduling\Event $event): void
        {
        }
    });
    $app->instance(Illuminate\Console\Scheduling\SchedulingMutex::class, new class implements Illuminate\Console\Scheduling\SchedulingMutex {
        public function create(Illuminate\Console\Scheduling\Event $event, DateTimeInterface $time): bool
        {
            return true;
        }

        public function exists(Illuminate\Console\Scheduling\Event $event, DateTimeInterface $time): bool
        {
            return false;
        }
    });
    $app->singleton(Illuminate\Console\Scheduling\Schedule::class, static fn () => new Illuminate\Console\Scheduling\Schedule('UTC'));

    return $app->make(Illuminate\Console\Scheduling\Schedule::class);
}

/** @return list<Illuminate\Console\Scheduling\Event> the scheduled events that run $command */
function afinaScheduled(Container $app, string $command): array
{
    return array_values(array_filter(
        $app->make(Illuminate\Console\Scheduling\Schedule::class)->events(),
        static fn ($event) => str_contains((string) $event->command, $command),
    ));
}

/**
 * Calls a command's handle() with options and its dependencies, as artisan would.
 *
 * @return array{0: int, 1: string} exit code and trimmed output
 */
function afinaRunCommand(Illuminate\Console\Command $command, array $options, mixed ...$dependencies): array
{
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $input = new Symfony\Component\Console\Input\ArrayInput($options, $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new Illuminate\Console\OutputStyle($input, $output));

    return [$command->handle(...$dependencies), trim($output->fetch())];
}
