# Development

The test suite has no vendor directory of its own. It borrows the autoloader of an Evolution CMS 3.5.x checkout that
has its dev dependencies installed, including Pest 4. Never run Composer inside that CMS checkout. The suite runs on
PHP 8.3 and 8.4.

```sh
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.4 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage

# Optional runtime smoke on the PHP 8.3 baseline
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 tests/smoke.php
```

`EVO_CORE_PATH_TEST` points at the `core` directory of that checkout; without it the suite looks for a sibling
`evolution/core`. Packages built on aFina (aDolibarr, aVoucher) use the same borrowed-core harness and also read
`AFINA_PATH_TEST`, the aFina checkout whose source they load, else a sibling `aFina/`. aFina's own suite does not
need it.

## Static analysis

PHPStan runs at level 5 over `src/`. `tests/phpstan/bootstrap.php` borrows the core autoloader (`EVO_CORE_PATH`, else
`EVO_CORE_PATH_TEST`; without either it uses this package's own `vendor/` after `composer install`), `tests/phpstan/stubs.php` and the test stubs declare the optional dependencies (sCommerce, eMCP,
laravel/json-schema), and `tests/phpstan/baseline.neon` holds what is left. Fix new errors rather than extending the
baseline.

```sh
EVO_CORE_PATH=/path/to/evolution/core php8.3 /path/to/phpstan.phar analyse --memory-limit=2G
```

A borrowed core does not carry `elcreator/hybridauth`. The bootstrap finds it the same way the test suite does
(`tests/Support/hybridauth.php`): `HYBRIDAUTH_PATH_TEST` pointing at a checkout of the fork, this package's own
`vendor/`, or the `vendor/` of a sibling package that installs it; without one of them the analysis stops at bootstrap.

Where Composer is run on this package, `composer phpstan` does the same. The MySQL/MariaDB test lane is the server
database switch of the suite itself, not a separate setup.

Tests use an isolated in-memory SQLite database, whose schema comes from the package's migrations as they are added. See
[CONTRIBUTING.md](../CONTRIBUTING.md) before you send a change, and [SECURITY.md](../SECURITY.md) to report a
vulnerability.
