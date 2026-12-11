<?php

/**
 * PHPStan bootstrap: borrows the autoloader of an Evolution CMS core, like the
 * test suite does, then declares the optional dependencies absent from it.
 * EVO_CORE_PATH points at the core directory; EVO_CORE_PATH_TEST is the fallback.
 */

$core = getenv('EVO_CORE_PATH') ?: getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 3) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');
// After a `composer install` in this package its own autoloader carries the dependencies.
$package = dirname(__DIR__, 2) . '/vendor/autoload.php';

if (is_file($core . '/vendor/autoload.php')) {
    require $core . '/vendor/autoload.php';
} elseif (is_file($package)) {
    require $package;
} else {
    fwrite(STDERR, "PHPStan needs an autoloader: run `composer install` here or set EVO_CORE_PATH to an Evolution CMS core.\n"
        . "Looked in: {$core}\n");
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Elcreator\\aFina\\';

    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require $path;
        }
    }
});

// elcreator/hybridauth, located the same way the test suite does.
require __DIR__ . '/../Support/hybridauth.php';
