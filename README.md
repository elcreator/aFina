# aFina

An integration kernel for [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5.9+: durable events,
connections and recoverable operations between a site and external accounting, ERP and payment services.

> **Status: early development.** This is the package scaffold. The kernel services are added step by step and
> nothing here is ready for production use yet.

## Requirements

- PHP 8.3+ with `ext-json`, `ext-mbstring`, `ext-openssl` and `ext-pdo`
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

## Secrets

Connection credentials are encrypted with AES-256-GCM (`ext-openssl`). The key comes from the `AFINA_SECRET`
environment variable, or else from `core/custom/afina.secret`: 32 random bytes encoded as base64 or hex. Keep that
file out of version control and web-readable backups. A missing key fails closed. To rotate, set the new key in
`AFINA_SECRET` and the old one in `AFINA_SECRET_PREVIOUS` (comma-separated, at most three); values are rewritten
under the new key when read or by the rotation run, after which the old key can be removed. Changing keys needs a
restart of long-running workers.

## Events

`ElcreatorFina\Events` holds the protocol v1 envelope (`IntegrationEvent`), the stored form with transport
metadata (`EventRecord`), RFC 8785 canonical JSON (`Jcs`) and `Money` in minor units. Optional envelope members are
present with a value or omitted, never null. The canonical payload is limited to 256 KiB. The protocol vectors used by
the tests live in `tests/fixtures/protocol`.

`EventPublisher::publish()` is a transactional outbox. It writes the event and one queued delivery per subscribed
consumer (`SubscriptionRegistry`) on the kernel database connection. Called inside an open transaction on that same
connection, it joins it, so a rollback leaves nothing behind. `stream_seq` is taken from a locked counter row, so
positions follow commit order without gaps. The cost is that concurrent publishers wait for each other's commit, so
publish late in the source transaction. `aggregate_seq` counts per `(source, source_entity_type, source_entity_id)`.
Each record carries the residency label from the `residency` setting.

## No guarantees

aFina is a technical integration tool. It does **not** certify or guarantee compliance with any law, regulation or
standard, including tax, accounting, payment-services, data-protection or card-industry rules. Whether a setup
meets the obligations that apply to you is for you and your advisers to decide.

The software is provided without warranty. See [LICENSE](LICENSE) for details.

## Development

The test suite has no vendor directory of its own. It borrows the autoloader of an Evolution CMS 3.5.x checkout that
has its dev dependencies installed, including Pest 4. Never run Composer inside that CMS checkout. The suite runs on
PHP 8.3 and 8.4.

```sh
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.4 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage

# Optional runtime smoke on the PHP 8.3 baseline
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 tests/smoke.php
```

Tests use an isolated in-memory SQLite database, whose schema comes from the package's migrations as they are added. See
[CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)
