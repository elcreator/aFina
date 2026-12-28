# Versions of accounting settings

Which tax code a rate maps to, which service issues the invoices, how a connection books a payment: a change of such a
setting affects orders that wait, orders of tomorrow and the explanation of old ones. aFina keeps a version of every
change and lets a package preview, date, apply and take back changes.

Seven kinds of settings are covered by the kernel: the public settings of a **connection** (`connection`), a
**mapping** (`mapping`), the rules for who issues invoices (`document_issuers`, see
[One invoicing service per order](document-issuers.md#preview-plan-and-take-back)), the address for
[held adjustments of agents](accounting-periods.md#decided-by-agents) (`agent_notice`, changed by people only),
the [time zone of the business](business-time-zone.md) (`business_zone`, changed by people only),
[which e-mails buyers get](integration/buyer-mail.md#the-settings) (`buyer_mail`, changed by people only) and
[the texts of those aFina sends](integration/buyer-mail.md#the-texts) (`buyer_mail_template`, changed by people only). Packages add their own, see [A setting of your own](#a-setting-of-your-own). Credentials, the
status of a connection and its sync mode are not settings in this sense.

## What is recorded

Each write of a setting makes a version with the difference to the one before, and a change with the actor, the reason
and the time. A reason nobody gave and an actor nobody knows stay empty. Equal values in another key order make no
version. A difference over 256 KiB is not kept: it is one place with `omitted`, and the two versions tell what changed.

| Origin | What it means |
| --- | --- |
| `decision` | Previewed and applied as described below. |
| `direct` | Saved at once: the connection or mapping form, the console, an agent tool or a package. |
| `file` | Came from the configuration files, such as `afina:connections:sync`. |
| `remote` | Came from a connected or hosted service. |
| `outside` | Found different from the last version: somebody wrote to the database past aFina. Actor and time are not known; the time shown is when aFina found it. |
| `baseline` | What was stored when the history began. |

Connections and the settings of packages are compared with their history every minute by `afina:settings:activate`,
which the CMS scheduler runs. Mappings are compared when they are next used or changed.

**Secrets never enter the history or a preview.** Values under secret-like names, values that look like a credential
and the credentials of the connection, stored or saved together with the settings, are replaced by `********`. A place
that was hidden once stays hidden in later versions. The price: a hidden value that changed cannot be restored from the
history and has to be entered again. Text longer than 8000 bytes cannot be checked and is hidden too. Texts that are published anyway,
such as [those of e-mails](integration/buyer-mail.md#the-texts), are shown as they are.

To tell whether a hidden value is still the same, a version keeps a mark of it: an HMAC under a key derived from
`AFINA_SECRET`, bound to the setting and the place. It is not shown anywhere, and without the key no value can be guessed
from it. So a hidden value changed past aFina makes a version `outside` like any other change, and neither a revert nor a
started transaction takes the new value for the earlier one.

## Changing settings

```php
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingProposal;

$changes = app(SettingChanges::class);
$proposals = [
    new SettingProposal(MappingSettingKind::key('tax', 'SK-23', $connection->id(), $connection->environment()), 'S23'),
    new SettingProposal(ConnectionSettingKind::key($connection), ['mode' => 'invoices'] + $connection->config()),
];
$date = EffectiveDate::on('2027-01-01', 'Europe/Bratislava'); // null: at once

$preview = $changes->preview($proposals, $date);
// show $preview->toArray(), then with the token the operator confirmed:
$change = $changes->apply($proposals, $preview->token, 'manager:5', 'New accountant', $date);
```

The caller checks the permission first (`afina_manage`); these classes do not.

- **The preview** writes nothing. Per setting it has the current and the proposed value, the difference, the scope
  (environment and connection), who manages it, planned changes of the same setting, and what is affected. Show only
  `SettingPreview::toArray()`; the items themselves hold real values.
- **What is affected** comes in four areas: `new_transactions`, `queued_work`, `issued_documents` and `other`, each with
  the effect `new_version`, `keeps_version`, `needs_review` or `unknown`. The kernel counts what it stores. What a
  package does with a setting only the package knows: without an answer the effect is `unknown`, never "none". The
  counts are those of the preview and are kept with the change.
- **All or nothing.** The settings of one call are stored in one transaction. If one is refused, none changes.
- **A stale preview is refused** (`stale`): when any setting of the set moved since, also past aFina, or when other
  values are sent than were previewed. The same call sent twice returns the first change.
- **A setting in a configuration file** shows as `managed_elsewhere` with the place where it is changed, and the set
  cannot be applied.
- **Taking back.** `SettingChanges::revert()` returns the proposals that restore the values from before a change. They
  go through preview and apply like any other and make a new version. `SettingChanges::proposal()` does it for one
  setting and any version.

### A later date

A date is a business day in a named time zone, such as `Europe/Bratislava`; the change counts from the first moment of
that day there. A date that has begun is refused: nothing is changed for the past. `afina:settings:activate` applies
what is due every minute, and so do `afina:deliver` before each pass and `SettingUses::use()`, so nothing runs with the
old settings because the scheduler was late.

On its date the plan is checked again, without asking a connected service. When one of its settings was changed
meanwhile, is set in a file now or is no longer valid, nothing of the plan is applied and it appears under *Reviews* as
`SETTING_CHANGE_NOT_APPLIED`. Deliveries go on then; only transactions that ask for a setting of that plan wait (see
[below](#the-version-a-transaction-uses)). A setting has one plan at a time; `SettingChanges::cancel()` withdraws it. A hidden value
cannot wait for a date, because it is not kept.

When a fault, not a refusal, keeps a due plan from being applied, such as a database that takes no writes for a moment,
the plan stays `scheduled` and is tried again at every call. Until it is applied, `afina:deliver` hands out **no delivery
of any consumer**, live or history, because it cannot tell which of them depend on the setting; they stay queued, use up
no attempt and go out with the new settings. Background jobs (`afina:jobs:drain`) are not held. The operator sees the
number of the plan in the output of `afina:deliver`, an error in the log, and the fault in `SettingChange::$message`. After
15 minutes from the first failed attempt the plan goes to *Reviews* like a refused one (reason `failed`), so a lasting
fault never stops the deliveries for longer. `SettingChanges::cancel()` ends the wait at once.

### What a change never does

A change stores settings and their versions. It rewrites no document, entry or earlier version. It publishes no event,
wakes no parked delivery, retries no failed one and does not tell `MappingRepository::onSaved()` listeners: work that
stopped for a missing mapping stays stopped until somebody retries it. A parked delivery runs at its next recheck, as it
would have without the change. Saving a mapping or a connection in its own form works as before and does resume such
work.

After the commit a changed connection is checked, as after a save in its form.

## The version a transaction uses

A package asks for the version before its first write to the service and again at every retry:

```php
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\SettingSubject;
use Elcreator\aFina\Settings\SettingUses;

$use = app(SettingUses::class)->use(
    new SettingSubject('scommerce', 'order', '42', $connection->environment(), 'invoice'),
    ConnectionSettingKind::key($connection),
    $orderedAt, // the business time; null: now
);

if ($use->needsReview()) {
    return DeliveryOutcome::park($use->review, 'The settings for this order are not decided yet.');
}

$settings = $use->value;
```

| Work | Version |
| --- | --- |
| Asked before, then retried after a switch | Keeps the version it started with. |
| Waited and never asked | The version in force at its business time, also when it runs after the switch. |
| Takes place after the switch | The new version. |
| Older than the history | The first recorded version, marked `assumed`: what counted then is not known. |
| Its date is on or after a plan that changes the setting and was not applied | Needs review (`SETTING_PLAN_OPEN`) until the plan is withdrawn or its review closed. Nothing is fixed. |
| Its version has a hidden value that changed since | Needs review (`SETTING_VALUE_GONE`). |

`SettingUses::of()` lists the versions a transaction used, for explaining it later. Work of packages that do not ask
has no recorded version. `SettingHistory::at()` then says which version was in force, which is not proof of what was used.

A mapping is asked for by its exact key. A package that falls back to the wildcard key or the default scope asks for each
key it looked at, so that a mapping added later does not change a started transaction.

Ask outside database transactions, and use the value only for the work at hand: unlike the history it holds the real
values.

## A setting of your own

A package whose rules live in its configuration file, such as "which service issues the invoices for which country",
gets a stored, versioned and dated setting by extending `StoredSettingKind`:

```php
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Settings\StoredSettingKind;

final class RoutingRules extends StoredSettingKind
{
    public static function key(string $environment): SettingKey
    {
        return new SettingKey('example_routing', 'rules', $environment);
    }

    public function kind(): string
    {
        return 'example_routing';
    }

    protected function fileValue(SettingKey $key): mixed
    {
        return config('cms.settings.aExample.rules.' . $key->environment) ?: null;
    }

    protected function label(SettingKey $key): string
    {
        return 'Invoice routing (' . $key->environment . ')';
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        return $this->valid($value) ? $value : throw new SettingException(SettingException::INVALID, 'Rule 2 names an unknown service.', $key);
    }

    public function watched(): iterable
    {
        return [self::key('live'), self::key('test')];
    }
}
```

Register it with `SettingKinds::add()` after that service is resolved. Then:

- Only for texts everybody gets, override `openText()` with the bytes one may have: they are kept and shown without looking for credentials.
- While the file sets rules, the file counts: the setting is shown, versioned and not changed here. An empty file leaves
  it to the manager.
- The package reads the rules through `SettingUses::use()` with the order's time and keeps the version number beside
  its decision, or with `value()` where no transaction is involved. "Rule 2" means something only together with the
  version of the list.
- One `SettingKey` per environment, with the whole ordered list as its value: the order of rules matters, so they are
  previewed and replaced together.
- A setting of one connection names it in the key's fourth argument. Kind, id, environment and connection together
  identify a setting: the same id for two connections is two settings.
- Orders that wait because no rule fits are not woken by the change. Wake them in `applied()` if they wait for this very
  setting, and say so in the impact.

`SettingImpacts::add()` takes a `SettingImpactSource` that says what a change means for the package's work, for its own
settings and for those of its connections. Name the consumer as the workflow: the answer then replaces the kernel's
`unknown` for it.

A kind with a table of its own implements `SettingKind` and calls `SettingRecorder::record()` in the transaction of
every write.

## The manager and agent tools

Everything above has a face for people and for agents. Both need `afina_manage`, the history included, and both answer
only with previews, changes and versions, which hold no hidden value: a credential is no setting and never appears.
Both go through `Admin\SettingAdmin`, so they share arguments, refusals and audit trail (`manager:5` or `mcp:5`).

### The page

*Modules > aFina > Setting history* shows

- **Planned changes**: those that wait for their business day, and those whose day came without them being applied
  (*Needs a decision*, also under *Reviews*). A plan is withdrawn there with a reason.
- **Latest changes**: when, how it came (the origins above), who and why. A change opens to its difference, what it
  affected when it was decided and the versions it made. *Review taking it back* previews the revert.

The connection form (its public settings) and the mapping forms (change, new, remove, the quick save of a missing
mapping) no longer save at once: **Review before saving** shows the preview first: the old and the new value by place,
the scope, who manages the setting, a plan that already waits, and what is affected, each as *Take the new settings*,
*Keep the settings they have*, *Need a decision* or *Not known*. Not known is never shown as none. Then:

| Chosen | What the confirmation does |
| --- | --- |
| No date | Checks that nothing moved since the preview (otherwise the preview is shown again as it is now), then saves with the form's own save as before: the version has the origin `direct`, and work that stopped for a missing mapping runs again. |
| A business day and a time zone | Stores the decision for that day (`decision`): it wakes nothing. The zone is never taken from the server: the date alone is refused. |
| Taking back a change | Stores a new version by decision, also for a day if you give one; wakes nothing. |

A value with a hidden part, such as a mapping with a token inside, is never put in the confirmation: the field is
entered again there, and a change of such a value cannot wait for a later day. Credentials stay out of the settings form
altogether: they are saved with their own button.

### The tools

| Tool | Does |
| --- | --- |
| `afina.setting.preview` | What a set of `settings` (or a `revert` of a change) would change and who is affected; writes nothing; returns the `token` of exactly this preview. |
| `afina.setting.apply` | Applies the previewed set at once. |
| `afina.setting.plan` | Applies it for `effective_on` in `time_zone`. |
| `afina.setting.cancel` | Withdraws a planned change or closes one that needs a decision. |
| `afina.setting.revert` | Takes a change back as a new version. |
| `afina.setting.history` | The latest changes, one change with its versions, or the versions of one setting. |

A set is a list of at most 20 of: a connection with its `config` (only what changes; `null` removes a setting;
`replace: true` makes it the whole), a mapping (`connection`, `domain`, `key`, `value`, `json`, `source`, or `remove`),
or a setting of a package (`kind`, `id`, `environment`, `connection_id`, `value` or `remove`). The same set and date go to
the preview and to the change; the token binds them, so a stale preview is refused (`afina.conflict`, `setting_error:
stale`). Refusals carry `setting_error` with the codes of `SettingException`, such as `managed_elsewhere`.

The write tools follow the rule of the other agent tools: they need `confirm: true`, which the agent passes after the
owner agreed to exactly this or told it to skip asking, and `reason` is the owner's own words or **absent**: when the
owner skips it, none is recorded and no filler is made up. The page always asks for a reason. The tools wake nothing: to
save one mapping and let its stopped deliveries run again, use `afina.mapping.save`.

A mapping its connector declares an
[accounting decision](integration/accounting-erp.md#mappings-only-people-decide) is refused to an agent (`setting_error:
people_only`): it can preview the change, and a person applies it, plans it, takes it back or withdraws its plan.

The audit log has one line per call (`aFina settings change`: actor, action, change, kinds, outcome), never a value.

## Limits

- Writes straight to the database are found later.
- Without a usable `AFINA_SECRET` hidden values have no marks, and marks made with a key that is no longer in
  `AFINA_SECRET_PREVIOUS` cannot be checked. Then only the setting's own revision number tells of a write: when it was
  raised without a version, the hidden values count as changed; a write straight to the database that left it alone is
  not noticed.
- A value saved as an ordinary setting and entered as a credential only later stays readable in the versions from before.
  Saved together, it is hidden. A package that stores settings and credentials in two steps passes the credentials as
  `ConnectionChange::$secrets` with the first.
- The history is not shortened by a retention run. It holds manager ids and settings, no customer data, as long as
  nobody enters such data into a setting.
- The page and the tools change connections, mappings and the settings of packages that name themselves; a package
  with a form of its own (such as the rules of who issues invoices) shows its own preview with these classes.
- A plan that needs a decision appears both on the page and under *Reviews*.
