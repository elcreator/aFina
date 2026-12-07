# aFina

An integration kernel for [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5.9+: durable events,
connections and recoverable operations between a site and external accounting, ERP and payment services.

> **Status: early development.** This is the package scaffold. The kernel services are added step by step and
> nothing here is ready for production use yet.

## Requirements

- PHP 8.3+ with `ext-json`, `ext-openssl` and `ext-pdo`
- Evolution CMS 3.5.9+

Optional, never required:

- `ext-sodium`: signing for the optional hosted transport. Without it, that capability stays disabled and local
  direct mode keeps working.
- sCommerce: an optional adapter is planned. The kernel does not require sCommerce.
- Finance providers: the kernel installs and runs without any of them.

## Installation

aFina is a Composer package that you install into an Evolution CMS core. Its service provider registers itself
through Laravel package discovery. Public defaults live in `config/aFina.php`
and are merged under `cms.settings.aFina`. Credentials never go into configuration files.

## No guarantees

aFina is a technical integration tool. It does **not** certify or guarantee compliance with any law, regulation or
standard, including tax, accounting, payment-services, data-protection or card-industry rules. Whether a setup
meets the obligations that apply to you is for you and your advisers to decide.

The software is provided without warranty. See [LICENSE](LICENSE) for details.

## Development

The test suite has no vendor directory of its own. It borrows the autoloader of an Evolution CMS core that has its
dev dependencies installed. Never run Composer inside that CMS checkout.

```sh
# Pest 4, needs PHP 8.4+
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.4 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage

# Runtime smoke on the PHP 8.3 baseline
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 tests/smoke.php
```

Tests use an isolated in-memory SQLite database, whose schema comes from the package's migrations as they are added. See
[CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)
