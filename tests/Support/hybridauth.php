<?php

/**
 * elcreator/hybridauth for the Pest run. On a site Composer installs it with aFina; the borrowed core does not
 * carry it, and nothing is copied into this package or committed. Taken, in this order, from:
 *
 * - `HYBRIDAUTH_PATH_TEST` (a checkout of the fork);
 * - this package's own `vendor/` after a `composer install` here;
 * - the `vendor/` of a checkout next to this one or next to one of its parents (such as aSocialAuth, which
 *   installs the same fork).
 *
 * Registered as a PSR-4 autoloader only when the class is not loadable already. Fails loudly when none is found:
 * the OAuth tests must not pass by being skipped. tests/smoke.php does not load this file, so it still proves that
 * booting aFina needs no hybridauth.
 */

if (!class_exists(\Hybridauth\Adapter\OAuth2::class)) {
    $package = dirname(__DIR__, 2);
    $candidates = array_filter([getenv('HYBRIDAUTH_PATH_TEST') ?: null, $package . '/vendor/elcreator/hybridauth']);

    for ($dir = $package, $depth = 0; $depth < 5 && dirname($dir) !== $dir; $depth++) {
        $dir = dirname($dir);

        foreach (glob($dir . '/*/vendor/elcreator/hybridauth', GLOB_ONLYDIR) ?: [] as $found) {
            $candidates[] = $found;
        }
    }

    $source = null;

    foreach ($candidates as $candidate) {
        if (is_file($candidate . '/src/Adapter/OAuth2.php')) {
            $source = rtrim(str_replace('\\', '/', $candidate), '/') . '/src/';

            break;
        }
    }

    if ($source === null) {
        fwrite(STDERR, "aFina tests need elcreator/hybridauth. Set HYBRIDAUTH_PATH_TEST to a checkout of it,\n"
            . "or run composer install in this package.\n");
        exit(1);
    }

    spl_autoload_register(static function (string $class) use ($source): void {
        if (str_starts_with($class, 'Hybridauth\\') && is_file($path = $source . str_replace('\\', '/', substr($class, strlen('Hybridauth\\'))) . '.php')) {
            require $path;
        }
    });
}
