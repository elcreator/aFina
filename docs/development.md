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

Tests use an isolated in-memory SQLite database, whose schema comes from the package's migrations as they are added. See
[CONTRIBUTING.md](../CONTRIBUTING.md) before you send a change, and [SECURITY.md](../SECURITY.md) to report a
vulnerability.
