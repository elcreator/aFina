# Setup checks

The **Setup** tab answers one question: what is missing before the connected services can do the accounting work you
expect of them. Every check looks at one connection, one environment or the whole site, and gives one answer:

| Answer | What it means |
| --- | --- |
| Passed | This check found nothing to do. It does not say that the books are right or complete. |
| Needs attention | Something is missing or switched off; work goes on without it. |
| Blocked | The affected work waits until somebody settles it. |
| Unknown | aFina cannot tell: the check failed, its answer is out of date, or the package does not say. Never counted as passed. |
| Does not apply | Nothing here needs this check, for example no invoicing package is connected. Left out of the progress. |

Each finding names the work it affects, whether that work goes on meanwhile, who can settle it, the next step with a link to the
setting, and a deadline where the package knows one and its source. Single orders, payments and documents that need a
person are not here: they are in the [Reviews](manager.md) and Deliveries tabs.

The answers are information for people. No sale, payment, delivery or document looks at them, so a blocked check stops
nothing by itself.

## What is checked

| Check | Looks at |
| --- | --- |
| `workers` | `afina:deliver` and `afina:jobs:drain` reported in during the last 10 minutes |
| `connection` | The status, and a successful test of the present settings and secrets in the last `setup.evidence_days` days |
| `permissions` | The permissions that the [declared capabilities](accounting-capabilities.md) of the package need |
| `issuers` | [Who issues the invoices](document-issuers.md): services without rules, wrong rules, buyers no rule matches |
| `routes` | Two accounts of one service in one environment that may both take an order; rules that are never used |
| `addresses` | Whether the [rule for addresses](scommerce-adapter.md#the-address-every-order-needs) is on |
| `mappings` | Mappings the package needs, and the keys that deliveries stopped on |
| `refunds` | Whether the connection records refunds as it is set up now |
| `features` | Other accounting work that a setting switches off |
| `synchronization` | Paused consumers, late deliveries and the regular runs of the package |
| `decisions` | Settings with an explained choice and no value, and the open questions of the package |

A package that does not declare its capabilities or describe its setup leaves the matching checks unknown. aFina does not
know the country or the kind of company of the seller. Capabilities declared for one of them are therefore unknown too.

## When the checks run

- After a change on the Connections, Mappings, Invoicing, Reviews or Consumers tab, and after connecting with OAuth.
- With **Check again** on the Setup tab. It needs the permission to manage.
- With `php artisan afina:setup:check`.
- On the CMS scheduler: within a minute after a setting changed elsewhere, such as in the console or by an agent, and
  otherwise every `setup.every_minutes` minutes.

The checks read this site's database and settings. They call no service: what a service confirmed comes from the last
test of the connection, with its date. To ask it now, open the connection and test it. Opening the Setup tab runs
nothing and writes nothing.

When a setting changed after a check, or the answer is older than `setup.outdated_minutes`, the tab says so. An
out-of-date "passed" is shown as unknown; a gap stays visible until a new check settles it.

The options are in [Configuration](configuration.md#setup-checks).

## For packages

Say what one of your connections needs. This also answers aFina's own checks:

```php
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Setup\MappingNeed;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SyncNeed;

$this->app->afterResolving(SetupChecks::class, function (SetupChecks $checks): void {
    $checks->describe('example_books', fn (Connection $connection): PackageSetup => new PackageSetup(
        mappings: [new MappingNeed('tax_code', $this->taxKeysOfTheShop(), 'Tax codes', who: SetupRole::ACCOUNTANT)],
        syncs: [new SyncNeed('Paid invoices', $this->lastImport($connection), maxAgeMinutes: 60)],
        questions: isset($connection->config()['gift_cards']) ? [] : [new OpenQuestion(
            'connection:example_books.gift_cards',
            'When is tax recorded for a gift card?',
            SetupRole::TAX_ADVISER,
            affects: 'The export of gift card sales.',
        )],
        oneRoute: true,
    ));
});
```

- Leave an argument out when you do not know: aFina shows unknown. An empty list says that there is nothing.
- `oneRoute` is `true` only when your package sends an order to exactly one of several accounts.
- The closure reads local data. It runs often, so it must not call the service.
- Permissions, switches and refunds come from the [capability declaration](accounting-capabilities.md#declaring-the-capabilities-of-a-package)
  and its live state.

For a question of your own, implement `Setup\SetupCheck` and add it with `SetupChecks::add()`. Start its key with the name of the
package. Return `SetupResult::of($findings)`, or `SetupResult::inapplicable('…')` with the reason. A check that throws is
shown as unknown with the class of the error; the message is not stored. Texts are masked like error messages, but keep
customers' data and secrets out of them.
