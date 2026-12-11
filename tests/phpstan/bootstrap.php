<?php

/**
 * PHPStan bootstrap: borrows the autoloader of an Evolution CMS core, like the
 * test suite does, then declares the optional dependencies absent from it.
 * EVO_CORE_PATH points at the core directory; EVO_CORE_PATH_TEST is the fallback.
 */

$core = getenv('EVO_CORE_PATH') ?: getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 3) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');

if (!is_file($core . '/vendor/autoload.php')) {
    fwrite(STDERR, "PHPStan needs an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$core}\nSet EVO_CORE_PATH to point at one.\n");
    exit(1);
}

require $core . '/vendor/autoload.php';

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
