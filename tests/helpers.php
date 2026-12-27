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
        'prefix' => afinaTestTablePrefix(),
    ];

    return $driver === 'pgsql'
        ? $config + ['charset' => 'utf8', 'schema' => 'public']
        : $config + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
}

/** Settings that make a lock wait fail at once, as busy_timeout 0 does on SQLite. */
function afinaLockTimeoutSql(string $driver): string
{
    return $driver === 'pgsql' ? "set lock_timeout = '500ms'" : 'set session innodb_lock_wait_timeout = 1';
}

/** Whether the exception is a lock wait that gave up: SQLite "locked", PostgreSQL 55P03, MySQL 1205. */
function afinaIsLockTimeout(Throwable $e): bool
{
    $code = $e instanceof Illuminate\Database\QueryException ? (string) $e->getPrevious()?->getCode() : '';
    $driver = Illuminate\Support\Facades\DB::connection()->getDriverName();

    return match ($driver) {
        'pgsql' => $code === '55P03' || str_contains($e->getMessage(), '55P03'),
        'mysql', 'mariadb' => str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout'),
        default => str_contains($e->getMessage(), 'locked'),
    };
}

/**
 * Columns of every table: equal to the freshly migrated schema's means a test left the schema as it was.
 * With $remember, stores the current one as that baseline; returns whether it matches the baseline.
 */
function afinaServerSchemaFingerprint(bool $remember, Capsule $capsule): bool
{
    static $baseline = null;

    $connection = $capsule->getConnection();
    $rows = $connection->getDriverName() === 'pgsql'
        ? $connection->select("select table_name, column_name, data_type, is_nullable from information_schema.columns where table_schema = current_schema() order by 1, 2")
        : $connection->select('select table_name, column_name, column_type, is_nullable from information_schema.columns where table_schema = database() order by 1, 2');
    $current = md5(json_encode($rows));

    if ($remember) {
        $baseline = $current;
    }

    return $baseline === $current;
}

/**
 * Empties a server database for the next test: when no test changed the migrated schema its tables are only
 * emptied (fast), otherwise everything is dropped. The migrations run afterwards either way.
 */
function afinaResetServerSchema(Capsule $capsule, array $server, bool $peer): void
{
    static $previous = null;
    static $migrated = false;
    static $migratedPrefix = '';

    // Closing the last test's sessions rolls back what it left open and frees the server's connection slots.
    foreach ($previous === null ? [] : array_keys($previous->getDatabaseManager()->getConnections()) as $name) {
        $previous->getDatabaseManager()->disconnect($name);
    }

    $previous = $capsule;
    $manager = $capsule->getDatabaseManager();
    $sql = afinaLockTimeoutSql($server['driver']);

    foreach ($peer ? ['default', 'peer'] : ['default'] as $name) {
        $manager->connection($name)->getPdo()->exec($sql);
        // A reconnected session gets the short lock wait again.
        $manager->connection($name)->setReconnector(static function ($connection) use ($manager, $name, $sql): void {
            $manager->reconnect($name);
            $manager->connection($name)->getPdo()->exec($sql);
        });
    }

    $connection = $capsule->getConnection();

    // Another table prefix leaves the old tables, and the same fingerprint, behind: build the schema anew.
    if (!$migrated || $migratedPrefix !== $server['prefix'] || !afinaServerSchemaFingerprint(false, $capsule)) {
        $capsule->schema()->dropAllTables();
        $migrated = true;
        $migratedPrefix = $server['prefix'];

        return;
    }

    $pgsql = $server['driver'] === 'pgsql';
    $grammar = $connection->getQueryGrammar();
    // Physical names, prefix included: wrap() quotes one as it is, where wrapTable() and table() would prefix it again.
    $tables = array_column($capsule->schema()->getTables(), 'name');

    if ($tables === []) {
        return;
    }

    if ($pgsql) {
        // Every table: a test may have emptied one whose sequence has moved on.
        $connection->statement('truncate ' . implode(', ', array_map([$grammar, 'wrap'], $tables)) . ' restart identity cascade');

        return;
    }

    // Tables with rows, plus emptied ones whose AUTO_INCREMENT has moved on.
    try {
        // MySQL 8 caches the counters for a day; MariaDB has no such setting and always reads them fresh.
        $connection->statement('set session information_schema_stats_expiry = 0');
    } catch (PDOException|Illuminate\Database\QueryException) {
    }

    $advanced = array_column($connection->select(
        'select table_name as name from information_schema.tables where table_schema = database() and auto_increment > 1'
    ), 'name');
    $filled = array_values(array_filter($tables, static fn (string $t) => in_array($t, $advanced, true) || $connection->select('select 1 from ' . $grammar->wrap($t) . ' limit 1') !== []));

    $connection->statement('set foreign_key_checks = 0');

    foreach ($filled as $table) {
        $connection->statement('truncate ' . $grammar->wrap($table));
    }

    $connection->statement('set foreign_key_checks = 1');
}

/** After explicit-id inserts, move a PostgreSQL serial past the largest id so the next generated id is free. */
function afinaSyncSequence(string $table, string $column = 'id'): void
{
    $connection = \Illuminate\Support\Facades\DB::connection();

    if ($connection->getDriverName() === 'pgsql') {
        $connection->statement("select setval(pg_get_serial_sequence('{$table}', '{$column}'), coalesce(max({$column}), 1)) from {$table}");
    }
}

/** A value with associative keys sorted recursively (lists keep their order), to compare JSON that a server may reorder strictly by value. */
function afinaCanon(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map('afinaCanon', $value);

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

/** A SQL text without identifier quotes (double quotes or backticks), to match a query on any driver. */
function afinaPlainSql(string $sql): string
{
    return str_replace(['"', '`'], '', $sql);
}

/** Table prefix of the test connections: none, except inside afinaWithTablePrefix(); a string sets it. */
function afinaTestTablePrefix(?string $prefix = null): string
{
    static $current = '';

    return $current = $prefix ?? $current;
}

/**
 * Runs $test with the test connections on the table prefix $prefix, as on an Evolution CMS site (evo_), where raw SQL
 * naming an alias (q.status) misses the prefix the query builder gives the alias. Only tests written for it run so:
 * other tests issue raw SQL on unprefixed table names.
 */
function afinaWithTablePrefix(string $prefix, callable $test): mixed
{
    $previous = afinaTestTablePrefix();
    afinaTestTablePrefix($prefix);
    try {
        return $test();
    } finally {
        afinaTestTablePrefix($previous);
    }
}

/** Whether the suite runs on a server database instead of in-memory SQLite. */
function afinaOnServer(): bool
{
    return afinaServerConnection() !== null;
}

/**
 * A fresh container with an in-memory SQLite database whose schema is built by
 * the package's real migrations , plus an empty config repository.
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
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $file ?? ':memory:', 'prefix' => afinaTestTablePrefix(), 'busy_timeout' => 0]);
        $file !== null && $capsule->addConnection(['driver' => 'sqlite', 'database' => $file, 'prefix' => afinaTestTablePrefix(), 'busy_timeout' => 0], 'peer');
    }
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());

    $server === null || afinaResetServerSchema($capsule, $server, $file !== null);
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

    if ($server !== null) {
        afinaServerSchemaFingerprint(true, $capsule);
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

/** Sets the website's time zone the way a new request sees it: the setting, PHP's zone and the clock. Undo with null. */
function afinaSiteZone(?string $zone): void
{
    static $server = null;
    $server ??= date_default_timezone_get();

    if ($zone === null) {
        unset(AfinaTestCore::$config['site_timezone']);
        Carbon::setTestNow();
    } else {
        AfinaTestCore::$config['site_timezone'] = $zone;
        Carbon::setTestNow(Carbon::now()->setTimezone($zone));
    }

    date_default_timezone_set($zone ?? $server);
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

/**
 * Records the statements run from now on, with locking reads marked `/* for update *\/` (SQLite drops the lock
 * clause) and identifier quotes dropped, so a test can tell a locking read from a plain one on any driver.
 *
 * @return ArrayObject<int, string>
 */
function afinaLockedStatements(): ArrayObject
{
    $db = Illuminate\Support\Facades\DB::connection();

    // A server grammar writes `for update` itself; keep its own grammar there.
    if ($db->getDriverName() === 'sqlite') {
        $db->setQueryGrammar(new class($db) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
            protected function compileLock(Illuminate\Database\Query\Builder $query, $value)
            {
                return $value === true ? '/* for update */' : '';
            }
        });
    }
    $seen = new ArrayObject();
    $db->listen(static function ($query) use ($seen): void {
        $seen[] = afinaPlainSql(strtolower($query->sql));
    });

    return $seen;
}

/** Collects the selects that take no lock, also on SQLite, whose grammar leaves every lock out. */
trait AfinaCollectsUnlockedReads
{
    /** @var list<string> without identifier quotes */
    public array $unlocked = [];

    public function compileSelect(Illuminate\Database\Query\Builder $query): string
    {
        $sql = parent::compileSelect($query);

        if ($query->lock === null) {
            $this->unlocked[] = afinaPlainSql($sql);
        }

        return $sql;
    }
}

/** From now on collects the selects without a lock in `unlocked` of the returned grammar, in the SQL of the test's driver. */
function afinaUnlockedReads(): Illuminate\Database\Query\Grammars\Grammar
{
    $db = Illuminate\Support\Facades\DB::connection();
    $grammar = match ($db->getDriverName()) {
        'pgsql' => new class($db) extends Illuminate\Database\Query\Grammars\PostgresGrammar {
            use AfinaCollectsUnlockedReads;
        },
        'mysql' => new class($db) extends Illuminate\Database\Query\Grammars\MySqlGrammar {
            use AfinaCollectsUnlockedReads;
        },
        default => new class($db) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
            use AfinaCollectsUnlockedReads;
        },
    };
    $db->setQueryGrammar($grammar);

    return $grammar;
}

/**
 * Makes every insert into $table whose $column is $value fail: a real trigger on SQLite and PostgreSQL, a thrown
 * QueryException before the statement on MySQL (a trigger there needs privileges a test user may lack). Call the
 * returned closure to stop.
 */
function afinaRefuseInserts(string $table, string $column, string $value): Closure
{
    $db = Illuminate\Support\Facades\DB::connection();
    $name = 'afina_test_refuse_' . $column;
    $quoted = $db->getPdo()->quote($value);

    if ($db->getDriverName() === 'sqlite') {
        $db->unprepared("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} WHEN NEW.{$column} = {$quoted} BEGIN SELECT RAISE(ABORT, 'down'); END");

        return static fn () => $db->unprepared("DROP TRIGGER {$name}");
    }

    if ($db->getDriverName() === 'pgsql') {
        $db->unprepared("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.{$column} = {$quoted} THEN RAISE EXCEPTION 'down'; END IF; RETURN NEW; END \$\$;"
            . " CREATE TRIGGER {$name} BEFORE INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");

        return static fn () => $db->unprepared("DROP TRIGGER {$name} ON {$table}; DROP FUNCTION {$name}()");
    }

    $on = true;
    $db->beforeExecuting(static function (string $sql, array $bindings, $connection) use (&$on, $table, $value): void {
        if ($on && preg_match("/^insert (ignore )?into {$table} /", afinaPlainSql(strtolower($sql))) === 1 && in_array($value, $bindings, true)) {
            throw new Illuminate\Database\QueryException($connection->getName(), $sql, $bindings, new PDOException('down'));
        }
    });

    return static function () use (&$on): void {
        $on = false;
    };
}

/**
 * A readable 36-character row id for a fixture label: a shorter value in a char(36) id column comes back padded
 * with spaces on PostgreSQL, and real ids are uuids. Labels keep their order; `-` pads, so `u1` stays before `u10`.
 */
function afinaRowId(string $label): string
{
    return str_pad($label, 36, '-');
}

/** @return array<string, mixed> a frozen protocol fixture */
function afinaFixture(string $name): array
{
    return \Elcreator\aFina\Events\Jcs::decode(file_get_contents(afinaPath("tests/fixtures/protocol/{$name}.json")));
}
