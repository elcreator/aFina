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

## Wording

`tests/Unit/WordingTest.php` refuses unsupported legal and tax claims in the published files and in a rendered manager
page. The same check runs without the suite, on this package or on another one:

```sh
php8.3 tests/wording.php /path/to/package
```

What to write instead is in [Wording](wording.md).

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

The sCommerce tests run on stubs of the sCommerce after 1.4.2. `AFINA_TEST_SCOMMERCE=1.4` gives the stubs the API of
1.4.2; run `tests/Unit/SCommercePaymentBridgeTest.php` both ways after a change there. With PHP 8.4 and the real
`Seiger\sCommerce` classes on the autoload path the same file uses those, and then also refunds through the order
page's own service.

Tests use an isolated in-memory SQLite database by default, whose schema comes from the package's migrations as they
are added.

## PostgreSQL and MySQL

SQLite has no row locks and a different savepoint behaviour, so the suite can also run on a server database. Set
`AFINA_TEST_DB` to `pgsql` or `mysql`; `AFINA_TEST_DB_HOST` (default `127.0.0.1`), `AFINA_TEST_DB_PORT` (5432 or 3306),
`AFINA_TEST_DB_NAME`, `AFINA_TEST_DB_USER` and `AFINA_TEST_DB_PASS` (all three default to `afina`) pick the server. Every
test drops all tables of that database and runs the migrations again, so point it at a database used for nothing else.
The second `peer` session some tests open connects to the same database. Tests that only make sense on SQLite are
skipped with a reason.

The server lanes need the PostgreSQL fixes of the stacked `card/QA16` branch (for example the aggregate sequence lock in
`OutboxPublisher`) to pass.

```sh
docker.exe run -d --name afina-qa-pg -p 127.0.0.1:55432:5432 -e POSTGRES_DB=afina -e POSTGRES_USER=afina -e POSTGRES_PASSWORD=afina postgres:16
docker.exe run -d --name afina-qa-mysql -p 127.0.0.1:53306:3306 -e MYSQL_DATABASE=afina -e MYSQL_USER=afina -e MYSQL_PASSWORD=afina -e MYSQL_ROOT_PASSWORD=afina mysql:8.4

export EVO_CORE_PATH_TEST=/path/to/evolution/core

AFINA_TEST_DB=pgsql AFINA_TEST_DB_PORT=55432 php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
AFINA_TEST_DB=mysql AFINA_TEST_DB_PORT=53306 php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
```

PHP needs `pdo_pgsql` or `pdo_mysql` for the chosen server. See
[CONTRIBUTING.md](../CONTRIBUTING.md) before you send a change, and [SECURITY.md](../SECURITY.md) to report a
vulnerability.
