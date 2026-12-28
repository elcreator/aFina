# Obligations

A delivered event can still leave an invoice, a correction, a settlement or a confirmation outstanding. The Obligations
tab shows what still has to happen on the accounting side, and keeps that apart from delivery: a delivery that succeeded
says that data arrived, not that the accounting service issued or confirmed anything. It is software that lists what
packages and settings report. It does not say that a shop meets any law; that is for you and your accountant to decide.

## States

| State | Meaning | Outstanding |
| --- | --- | --- |
| `due` | Not yet at its last day. | yes |
| `overdue` | Its last day ended. | yes |
| `blocked` | Cannot go on until a setting, a permission or a step outside is dealt with. | yes |
| `skipped` | Passed over without being done. | yes |
| `unknown` | Nobody has read the outcome, such as a read-back that failed or went stale. Never read as done. | yes |
| `manually_fulfilled` | A person says it was done, or set it aside, with a reason. | no |
| `verified` | The source of the duty reports the outcome. | no |

Only outstanding duties count in the badge, the totals and the reminder. A failing source is shown as failed and its
duties as unknown, never as zero; the badge of the tab then shows `?` instead of a number that may be short.

## What the kernel reports

| Source | Duties | Filters it applies |
| --- | --- | --- |
| `deadlines` | The deadlines packages recorded on documents ([Deadlines](legal-documents.md#deadlines)). `due` until the end of the last day in the deadline's own time zone, `overdue` after; read by the clock, so a list is right before the watcher ran. A fulfilled deadline is `verified`, a waived one `manually_fulfilled` (its reason stays on the Documents tab); one a package marked as no longer applying is no duty and not listed. The last check is the newest status the issuing package reported on the document. | entity (the issuer of the document), connection, environment, order, period (month of the last day), code (kind) |
| `polls` | Linked entities of a connection, legal entity and kind that were not read back from the accounting service for `obligations.poll_stale_days` days, whose last read failed, or that were never compared. The outcome is `unknown`; the last check is the newest read of any entity of the group. A group never read is also flagged as a historical gap. | entity, connection, environment |
| `configuration` | Work a package declares ([Accounting capabilities](accounting-capabilities.md)), each line asked in its own jurisdiction, that this connection cannot do as it is set up (lines for one kind of legal entity are left out): an export switched off (flag `disabled_export`), a missing permission, a connection that is not active. `blocked`, or `unknown` where the setting could not be read. The package's own manual route is the remedy. | connection, environment |
| `review_<key>` | Every open review of a [review source](integration/operator.md#operator-reviews): `overdue` once its deadline day is past (a calendar date, read in the [time zone of the business](business-time-zone.md)), `blocked` while a decision already taken waits for something outside, `due` otherwise. The review keeps its own decisions. | code |

A source that cannot apply a filter you set is left out and named under the list ("not filtered by the scope you
chose"), so a list never shows more than was asked for. Each source is paged on its own, 50 to a page; the duties done by hand that the source still reports as outstanding come first in that source's pages, 50 to a page too.

Every duty has a ref that changes when the duty does: a deadline with a new end, a review on a later revision and a
read-back group whose oldest unread entity was read are new duties, so a statement about the old one never covers them.

## Who sees what

- `afina_view` shows the tab and the duties. Amounts and the facts of a review, which may hold amounts, need
  `afina_documents_view`. No kernel source reports customer data; the link to the document opens the Documents tab,
  where the recipient needs `afina_documents_view` too.
- The evidence a source reports with a verified duty is free text and is shown on the manager pages with `afina_manage` only,
  as is who recorded a duty as done by hand, and their reason and evidence, and allows
  recording and reopening. The agent tools show only when. Both are free text from people: they are kept in
  `afina_obligation_marks`, are not part of any event, and a reason and evidence of a deadline are blanked when an erasure
  restricts its document. The other sources have no subject to follow: keep no personal data in them.

## Done by hand

A person can record that an outstanding duty was done outside aFina: the credit note was issued in the accounting
service, the accountant confirmed. The manager asks for a reason and the evidence (a document number, a link, the
accountant's note) and a confirmation. The statement writes nothing to any service, closes no review and never authorizes
a refund or a new document; it only moves the duty out of the work still to do. If the source later reports the outcome,
the duty shows as `verified`. *Reopen* ends the statement and keeps it in the record. Where a duty comes back as a new one,
the statement does not cover it. It is not offered for the duties of a review, which is decided in its own tab, nor for a
connection setting, which is changed and not claimed; both would outlive their cause.

An agent (`afina.obligation.fulfil`) passes `confirm=true` and may omit the reason or the evidence when the owner says to
skip it; that is stored as none, never as filler text, and shown as "none given".

## Reminders

`afina:reviews:digest` ([Reviews](manager.md)) also counts the obligations that are overdue, blocked, skipped or unknown,
apart from those of a review, which it counts already. It keeps a short hash of each duty it named and leaves it out of
the digests of the next `reviews.overdue_days` days, so a duty nobody dealt with does not repeat daily and a new one is
never held back. The mail carries counts and a link, no content. Delivery of the mail is not part of any duty.

## Adding a source

A package keeps its duties in its own tables and registers a source in its service provider's `boot()`:

```php
$this->app->make(\Elcreator\aFina\Obligations\ObligationSources::class)->add(new MyObligationSource());
```

`ObligationSource` has `key()`, `label()`, `filters()` (which of entity, connection, environment, order, period and code it
can apply in its query), `counts()`, a paged `page()` and `find()`. Report the outcome, never that something was sent: an
export that was delivered and left the invoice unissued is `due`, `blocked` or `unknown`, not `verified`. Report the
amount only when `ObligationScope::$amounts` is set, and no customer data. Keys `deadlines`, `polls`, `configuration` and
those starting `review_` are reserved. A source that throws shows as failed and never stops the others.

## Limits

- A review is a decision, an obligation is an outcome: recording a duty done by hand does not close its review, and
  closing the review is the way to decide it.
- The kernel does not yet report refund exports a connector skipped or external credit notes it waits for; those sources
  belong to the connectors.
- A count that includes statements of people looks at the 200 newest ones of a source.
