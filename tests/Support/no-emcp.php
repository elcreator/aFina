<?php

/**
 * Boots the kernel and Finance providers on a bare container without eMCP, in a fresh process,
 * and prints the declared classes of the MCP layer and of Laravel MCP as JSON (expected: `[]`).
 */

require dirname(__DIR__) . '/autoload.php';

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

$app = new Container();
Container::setInstance($app);
$app->instance('config', new Repository());
$app->instance('events', new Dispatcher($app));

(new FinanceServiceProvider($app))->register();
$provider = new aFinaServiceProvider($app);
$provider->register();
$provider->boot();

echo json_encode(array_values(array_filter([...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class) => str_contains($class, 'aFina\\Mcp\\') || str_starts_with($class, 'Laravel\\Mcp\\') || str_starts_with($class, 'EvolutionCMS\\eMCP\\'))));
