<?php

namespace AfinaTests\Connections {
    use Elcreator\aFina\Connections\Connection;
    use Elcreator\aFina\Connections\ConnectionInterface;
    use Elcreator\aFina\Connectors\ConnectorInterface;
    use Elcreator\aFina\Connectors\ConnectorManifest;

    /**
     * A connector whose health answer the test sets; it talks to nothing. Like aDolibarr it takes
     * its key from the environment variable named by the undeclared setting `api_key_env`, and
     * fails without any key.
     */
    final class FakeConnector implements ConnectorInterface
    {
        public const ID = 'fakeerp';

        /** @var array<string, mixed> */
        public static array $health = ['status' => 'active'];

        public static int $calls = 0;

        public static ?\Throwable $throw = null;

        /** Runs while the service is being asked, e.g. to change the connection meanwhile. */
        public static ?\Closure $during = null;

        public static function manifest(): ConnectorManifest
        {
            return new ConnectorManifest(
                id: self::ID,
                labelKey: 'Fake ERP',
                package: 'afina/tests',
                version: '1.0.0',
                type: 'erp',
                domains: ['product'],
                publicSettings: [
                    ['key' => 'base_url', 'type' => 'string', 'label' => 'Base URL', 'required' => true],
                    ['key' => 'verify_tls', 'type' => 'bool', 'label' => 'Verify TLS'],
                    ['key' => 'timeout', 'type' => 'int', 'label' => 'Timeout'],
                    ['key' => 'mode', 'type' => 'select', 'label' => 'Mode', 'options' => ['orders', 'invoices']],
                    ['key' => 'notes', 'type' => 'text', 'label' => 'Notes'],
                ],
                secretSettings: [['key' => 'api_key', 'type' => 'string', 'label' => 'API key', 'required' => true]],
                operations: [],
                environments: ['live', 'test'],
                connectorClass: self::class,
            );
        }

        public static function reset(): void
        {
            self::$health = ['status' => 'active'];
            self::$calls = 0;
            self::$throw = null;
            self::$during = null;
        }

        public function capabilities(ConnectionInterface $connection): array
        {
            return [];
        }

        public function health(ConnectionInterface $connection): array
        {
            self::$calls++;

            if (self::$throw !== null) {
                throw self::$throw;
            }

            if ($connection instanceof Connection && !$connection->hasCredentials() && !isset($connection->config()['api_key_env'])) {
                return ['status' => 'error', 'message' => 'No API key.'];
            }

            $answer = self::$health;

            if (self::$during !== null) {
                (self::$during)($connection);
            }

            return $answer;
        }
    }
}

namespace {
    require_once __DIR__ . '/manager.php';

    use AfinaTests\Connections\FakeConnector;
    use Elcreator\aFina\Connections\ConnectionManager;
    use Elcreator\aFina\Connections\ConnectionSources;
    use Elcreator\aFina\Connections\ConnectorConnectionSource;
    use Elcreator\aFina\Connectors\ConnectorRegistry;
    use Elcreator\aFina\Finance\Payments\ConnectionTester;
    use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
    use Elcreator\aFina\Finance\ProviderRegistry;
    use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
    use Elcreator\aFina\Operations\DatabaseOperationRunner;
    use Elcreator\aFina\Operations\OperationRunner;
    use Illuminate\Container\Container;

    /**
     * Connection management wiring: the manager module and MCP fixtures, the fake connector and
     * the Finance mock provider as connection kinds, wired as the two service providers do.
     */
    function afinaConnectionsBoot(): Container
    {
        $app = afinaManagerBoot();
        FakeConnector::reset();
        \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = false;

        $app->make(ConnectorRegistry::class)->register(FakeConnector::manifest());
        $app->singleton(OperationRunner::class, static fn () => new DatabaseOperationRunner(60));
        $app->singleton(ProviderRegistry::class);
        $app->singleton(ConnectionTester::class);
        $app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
        $app->singleton(MockPaymentProvider::class);
        $app->singleton(ConnectionSources::class, static function ($app) {
            $sources = new ConnectionSources();
            $sources->add(new ConnectorConnectionSource($app->make(ConnectorRegistry::class)));
            $sources->add(new FinanceConnectionSource($app->make(ProviderRegistry::class), static fn () => $app->make(ConnectionTester::class)));

            return $sources;
        });

        return $app;
    }

    function afinaConnections(): ConnectionManager
    {
        return Container::getInstance()->make(ConnectionManager::class);
    }

    /** A UI-managed fake ERP connection with an API key carrying the marker. */
    function afinaFakeConnection(string $account = 'acme', string $environment = 'live'): \Elcreator\aFina\Connections\Connection
    {
        return afinaConnections()->create(FakeConnector::ID, '', $environment, $account, ['base_url' => 'https://erp.example.test'], ['api_key' => AFINA_MCP_MARKER])->connection;
    }
}
