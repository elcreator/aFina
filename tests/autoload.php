<?php

/**
 * Borrowed-core autoloading, shared by the Pest bootstrap and the runtime smoke.
 *
 * aFina has no vendor directory of its own: it is installed into an Evolution
 * CMS core and borrows that core's autoloader (Illuminate, Pest). The core is
 * taken from `EVO_CORE_PATH_TEST`, else from the sibling `evolution/` checkout.
 * Composer is never run in that checkout.
 */

$core = getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 2) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');

if (!is_file($core . '/vendor/autoload.php')) {
    fwrite(STDERR, "aFina tests need an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$core}\n"
        . "Set EVO_CORE_PATH_TEST to point at one.\n");
    exit(1);
}

require $core . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Elcreator\\aFina\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
