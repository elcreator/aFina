# Manager module

**Modules → aFina** in the EVO manager lets the shop owner see and fix the integrations without a console. It is a
routing module: its routes sit behind the manager's `mgr` middleware, so the identity is the signed-in manager and
every change is a POST that carries the session's CSRF token (the OAuth callback, a GET from the provider, is
checked by its one-time state instead). `manager.enabled = false` removes it. Tabs:

- **Overview**: delivery and job workers (with the cron line to add while one is not running: `afina:deliver` needs
  its own, `afina:jobs:drain` runs from the CMS scheduler), the queue, paused consumers and failures of the last
  24 hours by error code and consumer, and a warning while the encryption key is missing, unreadable or malformed.
  The components list names the optional [hosted transport](transport.md) only while one is enabled.
- **Setup**: what is missing for the accounting work, per connection and environment, with the person who can settle it,
  the next step and what goes on meanwhile. Overview shows the numbers. *Check again* needs the permission to
  manage ([Setup checks](setup-checks.md)). The section *Questions to an accountant* lists the requests; with a connection
  chosen in the filter, a manager drafts, shares and reviews them there, and a viewer sees them without names,
  explanations, current or proposed values ([Asking an accountant](setup-checks.md#asking-an-accountant)).
- **Connections**: provider, environment, status (with the last check's reason, the reason and time of its last
  change by the connector and the end of a rate-limit window still in the future), sync mode and whether
  credentials are present, never the credentials or settings. *Add connection* and *Edit* (see **Creating
  connections**); connections managed in config are read-only. *Edit* also shows the webhook address to enter at the
  service, with the events to subscribe to where the package names them. An OAuth connection's card has *Connect* and the
  redirect URI (see **Connecting with OAuth**). With the sCommerce payment bridge active, the aFina
  payment methods of the checkout and
  "Add payment method to sCommerce" for each live payment connection.
  Where a package explains a setting, its question opens below the field ([Help beside settings](settings-help.md));
  aFina's own worked examples are at the top of this tab and of *Mappings*, with the
  [rules by country and registration](guidance.md) that the installed packages know.
- **Deliveries**: filters by consumer, status, error code and order; the error code and the connector's remedy in
  the manager's language; "Retry" for failed or closed deliveries and "Close without delivery" (confirmed,
  irreversible) for waiting or failed ones. Details show the event in its observe view and the action history.
  Parked deliveries show as *Waiting for a condition* with their code, reason, what they wake on, since when and
  when they give up. "Retry now" runs a waiting one at the next pass, "Retry all with code" (with an error code
  filter) retries every failed or waiting delivery with that code, and "Wake by order or payment" wakes a subject.
- **Mappings**: per connection, the keys failed deliveries wait for, the mappings with their revision; save (a
  replacement needs the revision shown) and delete (confirmed). A connector class implementing
  `Connectors\MappingValueValidator` checks a value before it is saved here or by `afina.mapping.save`: an invalid
  value is refused with the connector's translated reason (and a suggested value where it found one), a value it
  cannot check is not saved (the validator throws `MappingCheckFailed` with the reason `unavailable`,
  `permission_denied` or `failed`, which picks the message), and a normalized value is stored instead of the typed one.
- **Payments**: by order and status, with amounts, the pending stage, provider facts, refunds with their status
  (an `unknown` one keeps its amount reserved), environment and the ids connected services hold for the order; no
  customer data. Above them, payment notifications in quarantine by their metadata, with how to replay or dismiss
  them from the console; the tab shows how many wait. Then refund requests (see Finance, "Refund requests"), waiting
  ones first, by status and paged: amount, reason, requester, note and evidence, their age, and those waiting longer than
  `finance.refund_request_old_days` (7) marked, since a customer kept waiting may open a chargeback. With
  `afina_refund`, "Approve and refund" (the amount may be lowered; confirmed) and "Reject" (with a reason). An
  approval with no linked refund (the approving call died) offers "Send the approved refund": it repeats the
  stored decision under the same refund key, so the money goes back at most once. With `afina_capture`, "Report
  money recorded in an accounting service" takes a payment, credit or write-off seen in a service no package reads,
  with its evidence, for one order; it asks to confirm the amount and the order, and the ledger's rules decide
  ([Reported by a person](external-money.md#reported-by-a-person)).
- **Documents**: legal documents by order, number and approaching or overdue deadline, with the status of each
  dimension and its history, links, identifiers, deadlines with their state, the retention end and the files; the
  tab shows how many documents have an overdue deadline. Under "Seen later in the service" it lists edits, voids and
  deletions packages saw after the issue (filter "Changed after issue"); the issued document stays as it was. "Waive" sets a deadline aside with a reason. With
  `afina_documents_view`, the recipient, the reasons and the download of each file (an attachment, checked against
  its hash).
  A document with corrections also shows them: status, route, amount, correcting document, what settled them and
  what is still to do (evidence, notes and who decided need `afina_documents_view`). With `afina_refund`, a manager
  records what settled a credit note (a refund made through aFina or elsewhere, or the amount the document still had
  open), records a reserved correction as issued by hand, or releases a blocked reservation that will get no
  correction. The money of a withdrawn correction is moved to one that stands or released; money that is no aFina refund
  is then handed over to external settlement, with a reason, and aFina does not confirm that it was returned.
  Each is confirmed and none moves money ([Decisions by hand](legal-documents.md#decisions-by-hand)).
- **Invoicing**: which service issues the invoice of an order when several can: the services, the rules of live and
  test orders (add, change, move, delete, copy from the config file), with their mistakes, the buyers without a rule
  and the last changes; "Check an order" says who issues for it and why, and gives it to another service. The tab and
  the overview warn while new orders get no invoice because rules are missing or wrong. See
  [One invoicing service per order](document-issuers.md).
- **Obligations**: what still has to happen on the accounting side, by source (document deadlines, reading back the
  accounting service, connection settings that switch work off, open reviews and what packages add), with its state
  (due, overdue, blocked, skipped, unknown, done by hand, verified), where it comes from, when its source last looked
  and links to the document, the connection or the review; the tab shows how many duties are outstanding. With
  `afina_manage`, *Done by hand* records that a person did a duty outside aFina, with a reason and the evidence, and
  *Reopen* takes it back. See [Obligations](obligations.md).
- **E-mail**: per purpose (invoice, proforma, correction, thank you) whether buyers get it and who sends, live and test
  apart; what each connected service can send, with warnings (a connector outside aFina's control, a chosen service that
  cannot send, orders that are never e-mailed, an empty site sender address); and aFina's texts per purpose and language in
  the CMS's editor (a plain textarea without one), with placeholders, a sample preview, the default text back and a test
  e-mail that goes only to the signed-in manager's own address. Changes go through the settings' preview and history
  (afina_manage; a viewer reads). The log lists every e-mail with its order, document, sender, masked address and how it ended or
  why it was not sent; the Documents tab shows the ones of a document. *Send again* sends one more, after a confirmation, and
  *It was sent* closes the question about an unclear one. See [E-mailing the buyer](integration/buyer-mail.md#sending-again).
  Below it *E-mails of other packages* lists, read only, what they [sent through aFina](integration/package-mail.md), by package and by order or reference;
  an agent reads the same with `afina.package_mail.list`.
- **Setting history**: the changes of connection settings and mappings that wait for their business day or for a
  decision, and the latest ones with who made them and why; a change opens to its difference and versions and can be
  taken back. The connection and mapping forms show a preview of what changes and who is affected before they save,
  and can plan the change for a day in a named time zone (afina_manage). The [time zone of the business](business-time-zone.md) is set here too. See
  [Versions of accounting settings](settings-history.md#the-manager-and-agent-tools).
- **Reviews**: the open cases packages hand over through `Review\ReviewSource` (a possible duplicate refund, say),
  by source and code, with the remedy and a few safe facts; the tab shows how many are open. Resolve and Dismiss
  need `afina_manage`, a reason and a confirmation; so do a review's own decision buttons, and a review marked
  `actions_only` closes only through one of them; `reviews.confirm_all_actions: false` limits the confirmation of decision
  buttons to the ones the source flagged ([Review actions](integration/operator.md#review-actions)). A decision with a preview
  first shows what it does with the values entered, and runs only as shown. A daily digest (`afina:reviews:digest`, to `operator_email`)
  counts them. A difference to the accounting system has a page that compares both sides ([Decisions](reconciliation.md#decisions)); see [Operator reviews](integration/operator.md#operator-reviews).
- **Consumers**: subscriptions, live pauses (resume), a live lane retrying after errors (shown as *Retrying*, not
  paused) and the history lane (pause, resume), with their history.
- **sCommerce**: with the sCommerce order adapter, the backfill of existing orders: count, start (confirmed),
  progress and cancel (see "Existing orders").

`afina_view` shows the pages; actions need `afina_manage` and are not shown without it. Refunds are shown, not
started: they start from the sCommerce order screen. The one money action here is the decision on a refund request,
which needs `afina_refund`. The pages and the MCP tools below are thin layers over the same `Admin\Operations`: the same permission
checks, field allowlist, reasons and audit trail, recorded as `manager:<user id>` (pages) or `mcp:<user id>` (tools).

## Package tabs

Another package can add a tab to the module, after the built-in ones, instead of a module of its own. It registers
the tab in its service provider's `boot()`:

```php
$this->app->make(\Elcreator\aFina\Manager\PackageTabs::class)->register(
    'plans',                          // key: lower-case, not a built-in tab
    'aExample::global.tab_plans',     // label: a translation key of the package or plain text
    'aexample_view',                  // permission: the tab is listed and rendered only with it
    fn (array $filters, \Elcreator\aFina\Manager\Ui $ui): string => view('aExample::plans', compact('filters', 'ui'))->render(),
    ['plan', 'page'],                 // query parameters the tab gets and keeps in its links
);
```

The callback returns the tab's HTML, which the package escapes itself; `$ui->url()` builds links that keep the
tab. The module has no routes for a package's changes: a package that posts forms registers its own routes and
can use `$ui->csrf` as their token. A built-in key or one taken already is refused. A tab that
throws shows as an error inside the module (an `AdminFailure` with its message), never breaking the other tabs.

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [Overview](videos.md#overview)
- [A failed delivery with a remedy](videos.md#a-failed-delivery-with-a-remedy)
- [A mapping fixes the export](videos.md#a-mapping-fixes-the-export)
- [Consumers](videos.md#consumers)
