# Contributing

Thanks for helping. Please read this before opening a pull request.

## Developer Certificate of Origin

This project uses the [Developer Certificate of Origin 1.1](https://developercertificate.org/) (DCO) instead of a
contributor licence agreement. Every commit must be signed off. A sign-off certifies that you wrote the change, or
otherwise have the right to submit it, under the project's licence (GPL-3.0-or-later):

```
Signed-off-by: Your Name <you@example.com>
```

`git commit -s` adds the line for you. Use your real name. Pull requests with unsigned commits cannot be merged.

## Ground rules

- Use English in code, comments and commit messages. Docblocks explain *why*.
- User-visible text goes through `aFina::global.*` keys. Only `lang/en/global.php` is edited by hand; the other
  locales are produced from it.
- Never claim a legal or tax result the code cannot know. [docs/wording.md](docs/wording.md) shows what to write instead;
  `tests/Unit/WordingTest.php` checks it.
- Never add secrets, real credentials, customer data or payment data to code, fixtures or issues. Use invented
  values in tests.
- The kernel must install and run without sCommerce, any Finance provider or the hosted service. Optional
  integrations load only after a capability check.
- Production code must run on PHP 8.3. Pest 4 runs the suite on PHP 8.3 and 8.4.
- A client IP comes from `request()->ip()` only, never from `ClientIp::fromServer()` or forwarded headers read
  directly. Events for other packages carry no request bodies, secrets or card data.

## Tests

Every change comes with tests. See [docs/development.md](docs/development.md) for how to run the suite
against a borrowed Evolution CMS core, and never run Composer inside that CMS checkout.

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md), not in a public issue or pull
request.
