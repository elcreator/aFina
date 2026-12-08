<?php

/**
 * Runtime smoke for the production baseline (PHP 8.3), separate from Pest,
 * which needs PHP 8.4:
 *
 *     php tests/smoke.php
 *
 * Loads the package on a bare container with neither sCommerce nor a Finance
 * provider installed and exits non-zero on any failure.
 */

require __DIR__ . '/autoload.php';

use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

$fail = static function (string $message): never {
    fwrite(STDERR, "aFina smoke FAILED: {$message}\n");
    exit(1);
};

if (PHP_VERSION_ID < 80300) {
    $fail('PHP ' . PHP_VERSION . ' is below the ^8.3 baseline');
}

try {
    $app = new Container();
    Container::setInstance($app);
    $app->instance('config', new Repository());

    $provider = new aFinaServiceProvider($app);
    $provider->register();
    $provider->boot();
} catch (Throwable $e) {
    $fail(get_class($e) . ': ' . $e->getMessage());
}

if ($app['config']->get('cms.settings.aFina.enabled') !== true) {
    $fail('defaults were not merged under cms.settings.aFina');
}

foreach (get_declared_classes() as $class) {
    // hybridauth is needed only once a connection is connected with OAuth, never to boot.
    if (str_starts_with($class, 'Elcreator\\aFina\\Finance\\') || stripos($class, 'scommerce') !== false || str_starts_with($class, 'Hybridauth\\')) {
        $fail("loaded optional class {$class}");
    }
}

echo 'aFina smoke OK on PHP ' . PHP_VERSION . PHP_EOL;
