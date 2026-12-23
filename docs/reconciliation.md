# Reconciliation

An accountant corrects an invoice in the accounting system, and somebody edits the order in the shop. aFina compares both
sides with the pair they last agreed on, so a package can tell the two apart and does not write over a correction.

It is optional. A package registers a `ReconciliationSource`; one that does not works as before. aFina only reads and
records here: no comparison, poll or decision writes to a service, publishes an event or wakes a delivery.

## What a comparison says

| Classification | Meaning | Review |
|---|---|---|
| `unchanged` | both sides are as agreed, also when an accepted difference is between them | no |
| `converged` | something changed, or nothing was agreed yet, and both are equal now | no |
| `local_only` | the shop changed | only when an accepted difference would be undone |
| `external_only` | the service changed | yes, unless the service owns the field |
| `conflicting` | both changed and differ; in one group also when they changed different fields | yes |
| `missing` | one side is proven deleted | yes |
| `unknown` | a required value cannot be read, or the sides differ and nothing was agreed before | yes, but not for an outage |

Content, status and balance are classified each by itself: an invoice that was paid or sent is no change of its content.

Unknown is never empty, zero or deleted. A timeout, a refusal, a page that was cut short or an entity a list does not
name says nothing about the entity; only `DeletionEvidence` makes it `missing`. "Not found" counts as evidence when the
same connection is proven to read that scope.

## Fields

`schema()` lists the fields of an entity type as `FieldSpec` objects. Both sides are told in the same words: the package
translates them, such as a tax id of the service into the code of the shop.

- **Group**: `content`, `status` or `balance`.
- **Owner**: `external` for what the service may change by itself, such as its number, *paid* or the open balance. Such a
  change is followed without a decision. A change the service makes to a `shared` or `local` field waits for a person.
- **Required**: an optional field, or column of rows, that cannot be read is reported as unverified and does not make the
  comparison unknown.
- **Type**: text, decimal, integer, bool, date or rows. Pass decimal strings or minor units; a float is refused. Trailing
  zeros and the order of rows say nothing, the number of equal rows does.
- **Hidden texts**: a text is stored as a keyed fingerprint, so a change is found and the value is not kept. Set `clear`
  only for codes, ids and numbers that say nothing about a person.
- **Version**: raise it when the package writes the same value differently. The field is then compared as if nothing had
  been agreed on it, and the others are not touched.

```php
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;

$schema = new EntitySchema([
    FieldSpec::text('currency', clear: true),
    FieldSpec::decimal('total'),
    FieldSpec::text('customer'),
    FieldSpec::rows('lines', [
        FieldSpec::text('sku', clear: true),
        FieldSpec::decimal('qty'),
        FieldSpec::decimal('unit_net'),
        FieldSpec::text('tax_code', clear: true),
        FieldSpec::text('account', required: false, clear: true),
    ]),
    FieldSpec::text('status', FieldSpec::STATUS, FieldSpec::EXTERNAL, clear: true),
    FieldSpec::bool('voided', FieldSpec::STATUS, FieldSpec::LOCAL),
    FieldSpec::decimal('balance', FieldSpec::BALANCE, FieldSpec::EXTERNAL),
]);
```

## The source

Implement `ReconciliationSource` and register it when the package boots. Every method only reads.

```php
use Elcreator\aFina\Reconciliation\ReconciliationSources;

$this->app->afterResolving(ReconciliationSources::class, static fn (ReconciliationSources $sources) => $sources->get('example') === null
    && $sources->add(new ExampleReconciliationSource()));
```

`readExternal()` and `readLocal()` answer with an `Observation`:

```php
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\Unavailable;

$read = Observation::present(['total' => '120.00', 'currency' => 'EUR', 'customer' => new Unavailable(Unavailable::NOT_EXPOSED)], revision: '2026-12-01T10:00:00Z');
$down = Observation::unavailable(Unavailable::TIMEOUT);
$gone = Observation::deleted(DeletionEvidence::notFoundById('GET /organizations/1'));
```

A field that is left out counts as not reported. `null` means known to be empty.

An entity is identified by `EntityIdentity`: provider, connection, environment, organization, entity type and an id the
service never gives to another entity. The same id in another organization is another entity.

## Around an export

1. Right after the entity was created in the service, call `agree()` with what was sent and what was read back. Both may
   differ, as by a rounding the package accepts.
2. Before a later write, take `token()`, read both sides and call `observe()`. Go on only when the answer is `writable()`.
3. Announce the write with `beginWrite()` at the revision that was compared. It refuses when anything changed since,
   another write is on its way, or a difference waits for a person.
4. Write, read back, and call `finishWrite()`. When nobody knows whether the write arrived, call `abandonWrite()`: the
   next reading finds out.

```php
use Elcreator\aFina\Reconciliation\Reconciliation;

$reconciliation = $this->app->make(Reconciliation::class);
$token = $reconciliation->token();
$seen = $reconciliation->observe($identity, $schema, $order, $source->readLocal($order, $identity), $source->readExternal($identity), $token);

if ($seen->writable()) {
    $ticket = $reconciliation->beginWrite($identity, $seen->record->revision, $operationKey);
    // the write and the reading back are the package's own
    $reconciliation->finishWrite($ticket, $schema, $sent, $readBack);
}
```

Between steps 3 and 4 readings of the entity are dropped and repeated later, so a poll does not see half of a write. A
ticket lasts 15 minutes unless `seconds` says otherwise.

An answer says `writable()` when nothing stands against a write. It is not a request to write.

**Links from before.** An entity without an agreed pair is agreed on at its first reading where both sides are equal.
Where they differ, nobody can say who changed, and a person is asked. When an older version of the package kept what it
had sent, pass it to `agree()` with `imported: true` before the first reading.

## Polling

`ReconciliationPoller::poll()` runs on the package's own schedule. It asks `scan()` for the changed entities page by page,
stores the cursor after every page and goes on there next time; a page repeated after a crash changes nothing. An entity
whose list row does not hold every required field is read by its id, unless its revision is the one already known and the
shop's side did not change either. After the list it reads the entities that are due: asked for, dropped, failed before, or not checked for `staleDays`.

`maxPages`, `maxReads` and `goOn` bound a run. What `maxReads` leaves over is due in the next run. `goOn` is asked before
each request; a run it ends inside a page lists that page again, so let it allow at least one page with its readings.
Failed readings wait 5 minutes, then twice as long each time, up to a day.

An entity without a local link is not read and opens no review: it may be the accountant's own, or its link is about to
be stored. aFina keeps its identity for 7 days after a list last named it, asks `links()` for it 5 minutes later and then
after twice as long each time, and reads the entity once the link is there. One run asks for at most 2000 of them, in
batches of 200, the longest waiting first; those of a scope nobody polls any more are deleted after 30 days. A package that links an
entity after the 7 days, such as when a person matches old invoices, calls `Reconciliation::requestRecheck()` with the local entity right after it stored the link; otherwise
the entity is compared when the service lists it again.

For one entity there are two ways: `Reconciliation::requestRecheck()` asks for a reading at the next poll and fits a
webhook; `ReconciliationPoller::recheck()` reads it now.

For a list row with a known revision only the shop's side is read, and both are compared when it changed. An edit in the
shop of an entity no list names is found by the export or by the next reading of the entity.

## Decisions

Open differences are in the *Reviews* tab as *Differences to the accounting system*. An operator can have both sides read
again or accept the difference. *Compare both sides* shows every field with what the shop and the service have now and
what was agreed, the rows that differ one by one, and who decided what before. There `(empty)` is a value known to be
empty, a reason in brackets such as `(timeout)` one that could not be read, and `-` means that nothing is recorded.

A decision counts for exactly what was shown. Each change of the entity is a new revision and the form names the one it
was made for, so a page that was open before, and the same form sent twice, are refused. Before a difference is accepted
both sides are read again; when one cannot be read, or is not any more as it was shown, nothing is decided.

### Decisions of a package

A source that also implements `OffersDecisions` adds to each review what the package can do about it:

```php
use Elcreator\aFina\Reconciliation\CaseAction;
use Elcreator\aFina\Reconciliation\CaseOffer;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationCase;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewLink;
use Elcreator\aFina\Security\Permissions;

public function caseOffer(ReconciliationCase $case): CaseOffer
{
    $evidence = new ReviewActionInput('evidence', 'text', 'aExample::global.evidence');
    $number = new ReviewActionInput('credit_note', 'text', 'aExample::global.credit_note', required: true);
    $actions = [CaseAction::note('request_correction', 'aExample::global.ask', inputs: [$evidence])];

    if ($case->code === Reconciliation::EXTERNAL_CHANGE) {
        $actions[] = CaseAction::settle('correction_entered', 'aExample::global.entered', 'aExample::global.entered_confirm', [$number]);
        $actions[] = CaseAction::write('restore_local', 'aExample::global.restore', 'aExample::global.restore_confirm', Permissions::MANAGE);
    }

    return new CaseOffer(
        $actions,
        links: [new ReviewLink('aExample::global.open_invoice', 'https://books.example.com/invoices/' . rawurlencode($case->record->identity->stableId))],
        deadline: $this->deadlineOf($case),
        consequence: 'aExample::global.not_exported',
    );
}
```

| Decision | What it does | Both sides read again first |
|---|---|---|
| `note()` | is kept in the history; the difference stays open and no write may rely on it | no |
| `settle()` | the pair as just read becomes the agreed one and the review closes | yes |
| `write()` | the difference stays open and the package may write for it | yes |

- `caseOffer()` is asked for every review a page lists and again when a decision is sent. Read local data only. An action
  it does not offer any more is refused. When it throws, only another reading is offered and the log names the error.
- Taking a decision calls neither the package nor its service. The package finds it in its own export with
  `ReconciliationQueries::decided('example', 'restore_local')`, with what the person entered in `decision['inputs']`,
  checks it, reads both sides and passes the action to `beginWrite()`. That call refuses a note, and every decision whose
  difference changed since. A decision stays listed until the difference changes or closes, or another decision replaces it;
  a note replaces it too and so takes it back.
- `write()` names a permission, and the others may. It is needed besides `afina_manage` and checked on the server. Use
  `afina_refund` for what pays money back, and say in the confirmation what will be written or created.
- With `peopleOnly: true` only a person in the manager takes the decision; an agent sees it and is refused
  ([People only](integration/operator.md#previews-tables-and-notices)).
- `settle()` is not offered while a required value is unknown, and neither it nor `write()` while the entity cannot be read.
- `accept: false` withholds the plain *Accept the difference*, such as where a decision has to say how it was booked.
- aFina knows no deadline by itself. A `deadline` is a day as `YYYY-MM-DD`, shown as overdue once that day is over in UTC.
  Neither it nor the consequence does anything.
- Inputs are ids, codes and references of at most 500 characters, no personal data. One that looks like a credential,
  such as 32 letters and digits in a row, is refused and not stored masked. An input `evidence` is kept as the evidence.
- A link is an `http(s)` address without credentials, or a tab of the module such as `?tab=mappings&connection=...` where
  a mapping is corrected.

### Who sees and decides what

| | Permission |
|---|---|
| Both sides with hidden texts as asterisks, amounts, who decided what and when | `afina_view` |
| Reasons, evidence and inputs of decisions; taking a decision | `afina_manage` |
| *Show personal values* | `afina_documents_view` |
| A decision that names a permission | `afina_manage` and that one |

*Show personal values* reads both sides once for that answer. Nothing of it is stored, only who asked is logged, and it is
not offered to AI agents. Amounts, dates and texts marked `clear` are shown to everybody who may view aFina, so leave a
text with bank or card details hidden.

### Without reviews

A package can also record a decision with `Reconciliation::decide()`. It needs the revision the person saw; one revision
takes one decision, and the next one is refused as stale. This call reads nothing again.

- With `settles: true` the pair as last read becomes the agreed one. What could not be read stays unknown, and a change
  of the shop that the review did not show is still one to export.
- With `settles: false` the difference stays open and the decision stands on it until it changes. A package that is to
  restore its own version passes the action to `beginWrite()`, which refuses any other. `writes: false` lets no write rely
  on it.

An accepted difference is kept from the next export too. When the shop changes after it, writing the new version would
undo what was accepted, so the entity is not `writable()` and a person is asked again. A pair the package itself vouched
for with `agree()` or `finishWrite()`, such as one rounded by the service, is no accepted difference and does not ask.

### What is not covered

- aFina offers the frame. Linking, allocating, correcting a mapping or restoring a version exist only where a package offers
  them, and its export does the work.
- Rows have no id. Equal ones are put together and the others by likeness, up to 100 of each side, so a pair shown side by
  side may be two different lines. At most 100 differing rows are shown. The comparison itself does not depend on it.
- The agreed personal values are not kept, so they cannot be shown.
- A deadline is shown in the tab only; the daily digest does not name it.

`ReconciliationQueries` reads the records: `find()`, `ofLocal()` for all entities of an order, `shown()` for both sides and
the agreed pair, and `history()` for every change with actor and reason. Observations, agreed pairs and history are only
ever added to.

## Personal data

Hidden texts are stored as fingerprints under the encryption key, also under the previous keys while they are configured;
see [Data minimisation and data subjects](privacy.md). Erasing a subject deletes the records of its own entities, such as
its customer in the service, and they are not recorded again while the source still reports the link, whatever form their
ids have. They do not wait for a link either, and those that did are deleted. The same id in another organization,
environment, connection or entity type is another entity and is recorded.

Where an erasure cannot tell them apart, it keeps the erased person out, and other entities with the same id too:

- A reference knows provider, connection and entity type, but no organization. An entity erased by its reference is kept
  out of every organization of the connection, and of both environments unless the reference names `live` or `test`; records
  with its id are deleted there as well. So name entity types in the source as in the package's references.
- An id that an erasure only knew from a webhook, or that was erased before the version with reconciliation, is kept out
  of the whole connection. Of those, ids under 6 characters or of digits only are not recognised: remove such a link in the
  package too.

Records of documents and orders stay. Use ids and codes in evidence and reasons, no names.
