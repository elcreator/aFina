# Changelog

## Unreleased

- Added: on the Setup tab, an accepted [accountant's answer](docs/setup-checks.md#asking-an-accountant) has buttons to undo it, with a preview of what that
  changes, and to record that you disagree, which changes no setting. Both need `afina_manage`. No agent tool does either.
- Fixed: `afina.advice.ask` has `action=subjects`, so an account with `afina_manage` and no `afina_view` can list the connections,
  subject ids and labels a question may be about. It changes nothing.
- Added: aFina [tests every connection by itself](docs/connections.md#automatic-tests), read-only, once every 7 days (`connection_checks.interval_days`; `connection_checks.enabled` switches
  it off). A failed test is repeated after 1 hour, 6 hours, then daily, and **never changes the status or stops a payment**. A warning appears only after at least 3 failed tries over 3 days,
  or after a login was refused twice. A rate limit reported during such a test defers only the next test, and a shorter interval or a test by hand does not bring it forward. A token refresh refused during it keeps the stored access token. A success takes a connection out of `error`, as a test by hand does.
- Added: the Connections and Setup tabs and `afina.connection.list` (`tests`) show when a connection was tested last and how, when it last worked and when it is tested next.
- Changed: the setup check of a connection relies on the newest successful test, by hand or automatic. A test by hand that says the service did not answer or refused the login is no success, also when it leaves the connection `active`.
- **Upgrade:** run migration `2027_02_09_000001_create_afina_connection_checks`. Until then nothing is tested automatically.
- **For packages:** say [what a check showed](docs/connections.md#automatic-tests) with an `outcome` (`accepted`, `refused`, `unreachable`, `not_asked`, `misconfigured`). Without one, aFina reads it
  from the status; `needs_reauth` is a refused login. `degraded` without an outcome is neither a success nor a failure of an automatic test.
- Added: event `CorrectionDecided` (v1, entity `document_correction`), published once for every decision a person takes about a correction on the Documents tab: settled, recorded as
  issued by hand, abandoned, moved or released. It has ids, codes and amounts only and [is no refund](docs/legal-documents.md#the-event-of-a-decision). The decision and its event are
  stored together, so a decision fails when the event cannot be stored. No released package subscribes to it; one that takes every type gets it. No migration.
- Added for packages: a [notice after a review action](docs/integration/operator.md#previews-tables-and-notices) may link to a screen of aFina (`ReviewLink::screen()`, feature `notice_link`): a tab,
  its filters and an anchor, never another address. `afina.review.act` returns it as `link` of the `notice`. A notice without a link stays as it was.
- Added: *Edit* of a connection shows its webhook address with a *Copy* button as soon as the connection exists, for payment providers and connectors that receive webhooks.
  While the address of the site is unknown, it names the setting to fill in (`scommerce.site_url`) instead. aFina still registers no webhook at a service.
- Added for packages: a payment provider or a connector's webhook verifier that implements `Webhooks\NamesWebhookEvents` has its events listed next to that address. A
  package with a webhook route of its own implements `Connections\WebhookConnectionSource`.
- Added: the Reviews tab lists payments that were counted from a paid status alone, and a person with `afina_manage` and `afina_capture`
  [confirms](docs/scommerce-adapter.md#checking-earlier-captures) one at a time that it agrees with the bank. Nothing in Finance changes. One that is not right stays in the list;
  aFina cannot correct it yet. An agent only reads the list (`earlier_captures` of `afina.review.list`). No migration.
- Fixed: what a connection check answers is withheld when it holds a stored secret shorter than 4 characters, which cannot be masked. Before, it could be stored and shown. The operation record of a payment provider's check is masked before it is written; before, it held the answer and the error as the provider gave them.
- Fixed: a connection check that renews an OAuth token has the new token masked in what it answers too.
- Fixed: a payment health check that ended without an answer no longer keeps its connection from being deleted.
- Fixed: erasing a buyer's data also blanks what people wrote when they decided on money of the buyer's orders. The bank reference stays.
- Fixed: `afina:scommerce:paid-status` shows the time the money was counted for. Before, it showed when aFina recorded the payment, which can be the next day.
- Changed: `afina:scommerce:paid-status` also lists a payment whose paid status the shop took back later, when marking the order paid had made its row.
- Added: for a ledger whose accounting system tells nothing about its periods, a person with `afina_manage` can say once in the Reviews tab that it is
  [open until they say otherwise](docs/accounting-periods.md#open-until-you-say-otherwise), instead of answering for every posting. It never answers for a reported lock, a refusal, a
  missing date or a posting only people decide about. An agent sees it in `afina.review.list` (`open_ledgers`) and cannot change it.
- **Upgrade:** run migration `2027_02_08_000001_create_afina_period_answers`. Until then every such posting asks as before.
- Fixed: undoing an accepted answer withdraws its confirmation in the decision evidence too, not only its activation. The confirmation itself stays as it was recorded, followed by the
  withdrawal. Answers undone before this version keep a confirmation that nothing withdrew.
- **Changed:** `afina.refund_request.approve` and paying operations of `afina.operation.run` are marked for the spend control of eMCP (`SpendsMoney`). With an eMCP that has it, turn on **Allow tools that spend money** and issue a token with `mcp:spend`, or an agent can no longer call them. Nothing changes with an older eMCP.
- **Changed:** canceling a payment at its provider needs `afina_capture` instead of `afina_manage`, and only a person does it. A role that has only `afina_manage` loses the
  *Cancel payment* button until it gets `afina_capture`; the Administrator role needs that permission granted too. The tool `afina.payment.cancel` stays, but it cancels nothing any more: it answers who can.
- Added: a payment whose create got no answer (`created`, `unknown`) can be looked up at its provider by a person with `afina_capture`. Found, it goes on as a pending payment; proven never
  to have arrived, it ends with the code `create_never_arrived` (`PaymentFailed`, outcome `canceled`), which does not count as a failed attempt. aFina never sends the create again for it.
- Added: the Payments tab and `afina.payment.list` say why a payment cannot be ended (`cancel_blocked`), and *Check now* asks the provider about a pending payment at once. `can_cancel` is
  now false while a capture is queued or in flight, and when the connection is not active. No migration.
- Added for packages: `Finance\Contracts\TellsPaymentDeadline` tells about until when an open payment of a provider without a cancel call can be paid.
- **For payment packages:** `RecoversCreate::recovery()` now also gets requests with empty `metadata`: a person's read-only lookup, for which it must send nothing that writes.
- Fixed: a connection check that was still waiting for the service while its credentials were replaced could mark the new, unchecked ones `active` (or refuse good ones). Its
  outcome is no longer stored; the connection is checked once more with the credentials stored now. `ConnectionRepository::recordCheck()` writes nothing when the check names
  a `credentials_revision` that is not the current one any more.
- Added for packages: `ExternalMoneyLedger::bound()`, the counterpart of `unbound()`. Called just before `attach()` when an invoice is linked to its order again, it closes
  the review about the unlinked invoice and counts a credit or write-off again, as the next report of the money would. A package that does not report the money needs it.
- Added for packages: `MovementState` also tells the day a movement was counted with (`countedDay`), the day shown last (`shownDay`), whether a person took it out of
  Finance (`takenOut`) and the question that waits behind an unlinked invoice (`waitingCode`). `ExternalMoneyLedger::tracksDays()` tells whether the ledger watches the days, and
  `ExternalOrigins::remotesOf()` names the payments of the accounting services a Finance payment came from or was linked to.
- Added: the review of money from an accounting service that is not counted yet shows the day it would be counted with.
- Changed: when a service takes a credit or write-off off an invoice that was unlinked before, the ledger keeps that as an event, so linking the invoice again does not count it.
- Changed: a refund aFina records because an accounting service reversed, moved, lowered or unlinked a payment asks for no credit note any more. The Documents tab
  shows it as *No correction needed* instead of *Money returned without a correction* (`CorrectionPosition::$mirrored`). A package asks
  `Documents\Corrections\MirroredRefunds::follows($event)` before it issues a credit note for a `PaymentRefunded`. aFina goes by its own record of who made the refund, not by the reason.
- Added: when an accounting service lowered a payment, a person can *Take out the difference* in the review: Finance refunds the exact amount confirmed, once, and the
  rest keeps counting for the order. Only the books of aFina change. It needs `afina_capture`; an agent sees the question and can neither decide nor propose it.
  A package that listens to `afina.ExternalMoneyDecided` gets the new decision `take_difference`.
- **Upgrade:** stop the workers and run migration `2027_02_07_000001_add_afina_finance_external_money_refund`. It finds the refunds of earlier take-outs and closes the duties
  they had open, with a note of when. One it cannot tell for sure keeps its duty.
- Changed: a promotional voucher used on an order is no longer counted as money of the order (`MoneyPosition::$cashMinor`). It is told apart as `$discountMinor` and lowers what
  the order owes, so which payments of the accounting service are adopted stays the same.
- Fixed: a payment recorded in the shop whose export the accounting service refused no longer counts as sent there (`ExternalOrigins::crossed()`). The
  service's copy of it is linked to it by its reference, or waits for a person as *recorded already*; before, it was held as an excess, or counted as new money while the
  order owed more. A payment already waiting is checked again when its package reports it next.
- Changed: `ExternalOrigins::exporting()` and `exported()` throw for one order too when their table does not exist, instead of doing nothing: an export without its origin could be
  taken back as new money. **Upgrade:** run the aFina migrations before the workers start again; until then a package that does not check the table itself sends no
  payments to the accounting service.
- Changed: the country in the review *Address of an order* is chosen from a list instead of typed as a code. Packages can use the same field in their review
  actions: `ReviewActionInput` has the type `country`.
- Changed: how long a legal document is kept counts from the year it relates to, no longer from the year of issue: the later of supply and
  tax point, else the payment it records, else the issue date. A service period that ends in a later year moves the end later, and a credit note counts at
  least from its year of issue. An invoice issued in January 2027 for December 2026 is now kept until the end of 2036. aFina still deletes no document. **Upgrade:** run
  migration `2027_02_05_000001_extend_afina_document_retention`; it moves the last day of recorded documents later where it came too early, and none earlier.
  Each keeps the number of years it was recorded with, also when the setting was changed since. The new column
  `retention_year` tells the year that counts, so the migration can be repeated.
- Added: fewer e-mails to buyers that nobody needs. `BuyerMails::documentIssued(sentElsewhere: true)` closes a waiting e-mail about a document somebody e-mailed
  without aFina, and `paid: true` one about a proforma that is paid, which cannot be sent again either. A sender can answer `MailOutcome::notWanted()`, and a
  package that reports itself calls `BuyerMails::notWanted()`; the log shows such an e-mail as not sent, not as failed.
- Changed: an e-mail about an invoice or a proforma is not sent while its order is cancelled or deleted. It waits, says so, goes out if the order comes back and is given
  up after 3 days as before. Corrections and thanks for a payment are not affected.
- Added: when aFina is to e-mail a document and has neither its PDF nor a link, it asks the package for the PDF, if its sender implements `ProvidesDocumentFile`.
- Added: the agent tool `afina.package_mail.list` lists the e-mails of other packages as the E-mail tab does, with masked addresses only.
- Added: a package can send its own e-mails through aFina with `BuyerMail\PackageMails::send()`. It gets back whether the e-mail was sent, failed or
  may have been sent; nothing of it is in the EVO Event Log. aFina holds none back and repeats none. Each attempt is listed on the E-mail tab under *E-mails of
  other packages*, with a masked address and without the text. `afina:subject:find|export|erase` cover them as `package_mails`, and
  `PackageMails::forget()` removes one address. See [Sending your package's own e-mails](docs/integration/package-mail.md). **Upgrade:** run migration
  `2027_02_03_000001_create_afina_package_mails`; until it ran, such e-mails are sent but not recorded.
- Added: the setting *Time zone of the business* (Setting history tab), the time zone the books are kept in. Only a person changes it, and agents may
  preview it. Packages read it with `Support\BusinessZone` and keep the zone and the day with their record; not set, the website's
  zone counts and the setup check `business_zone` says so. A package names the zone it dates the books in with
  `PackageSetup(booksZone:)`, and the check shows a connection whose days can differ. aFina itself uses it for
  the day of money received by hand (proposed, latest, and kept with new entries) and for whether a review with a bare deadline day is overdue.
  Without the setting nothing changes; no stored row, event or accounting date is changed, and there is no migration. See [The time zone of the business](docs/business-time-zone.md).
- Added: the time zone a service works in, for services that tell a bare day such as a bank's. A package adds the field `time_zone`
  to its connections with `Connections\ProviderZone`, the setup check `time_zone` says while it is not set, and
  `ExternalMovement(dayZone:)` keeps it with new movements and their payments; those recorded before keep the zone they have. `ExternalMoneyLedger::find()` tells it as `MovementState::$dayZone`. `SiteDay::hasBegun()` takes a zone too.
  The title of a settlement review names the day in that zone when the reading named none. No accounting date, event or stored row
  changes, and there is no migration. Which packages need it: [The time zone a service works in](docs/provider-time-zones.md).
- Changed: a buyer who was erased and orders again gets the e-mails about the new order. Nothing is sent about an erased order, or one placed before
  the last erasure of its buyer. An import or replay still brings nothing back. **Upgrade:** stop workers during the update and run migration
  `2027_02_02_000001_add_order_time_to_afina_erasures_and_buyer_mails`; until it ran, no buyer e-mail is sent.
- Added: aFina decides which e-mails the buyer gets about invoices, proformas, corrections and payments, who sends each and that it is sent
  once. A package whose service can e-mail buyers asks `BuyerMail\BuyerMails` first ([E-mailing the buyer](docs/integration/buyer-mail.md)); one that does
  not works as before. The setting `buyer_mail`, one per environment, has everything off by default, and only a person applies it. `afina:subject:find|export|erase` cover the ledger as `buyer_mails`. **Upgrade:** run migration
  `2027_01_27_000001_create_afina_buyer_mails`; until it ran, packages that ask are told not to send.
- Added: with `afina` as the sender aFina e-mails invoices, proformas, corrections and thanks for a payment itself: HTML through the site's mail, with the PDF of the
  document or the buyer's link, and nothing of it in the EVO Event Log. The texts are the setting `buyer_mail_template`, one per purpose and
  language, up to 100 KB, with placeholders such as `{{ params.INVOICE_NUMBER }}`. Each has an English text until the shop writes its own. Dates and amounts are written as the language of the text does (`15. 1. 2027`, `123,00 €`) when PHP has `intl`. An e-mail
  whose answer was lost is never sent again by itself; it asks a person in Reviews. A package can replace the sending
  (`BuyerMail\BuyerMailTransport`), let aFina call its service (`BuyerMail\SendsBuyerMail`) and tell that an invoice is paid (`documentIssued(paid:)`).
  **Upgrade:** stop workers during the update and run migration `2027_01_28_000001_add_sending_to_afina_buyer_mails`. The command `afina:buyer-mails:send` runs every minute through the CMS scheduler.
- Added: the E-mail tab has a log of the e-mails to buyers: order, document, sender, masked address and how each ended or why it was not
  sent; the Documents tab shows those of a document. A person can have one sent again, also from Reviews when nobody knows whether it was
  sent; it is a row of its own that names the first (`BuyerMail::$resendOf`). Agents read the log with `afina.buyer_mail.list` and propose
  with `afina.buyer_mail.propose`; only a person sends. An agent can no longer plan a change of `buyer_mail` or `buyer_mail_template`.
  **Upgrade:** stop workers during the update and run migration `2027_01_30_000001_add_resend_to_afina_buyer_mails`; until it ran, no buyer e-mail is sent.
- Fixed: after a change of the website's time zone a refund was told at another time, and one the provider keeps pending looked older or
  younger than it was, so it could be handed to an operator too early. When a refund was recorded is also kept as UTC seconds
  (`created_ts`), with its zone (`day_zone`). `afina.payment.list` and the Payments tab tell it as `zone` and `zone_from`. A day of
  `finance.provider_pending_max_days` is 24 hours. No event changes. **Upgrade:** with the workers stopped, run migration
  `2027_01_26_000001_add_afina_finance_refund_times`; until it ran, refunds work as before.
- Fixed: the refunds offered to settle a credit note were told with the website's local time read as UTC, so an hour or more off.
- Fixed: after a change of the website's time zone a payment was told at another time, its late capture and capture error reviews were
  counted and ordered by it, and a payment still waiting for the customer looked older or younger than it was, so it could be looked up,
  or its checkout replaced, too early. When a payment was opened, captured late, stopped by a capture error, asked to be canceled and
  reviewed is also kept as UTC seconds (`created_ts`, `late_captured_ts`, `late_capture_reviewed_ts`, `capture_error_ts`,
  `cancel_requested_ts`), with its zone (`day_zone`). `afina.payment.list` and the Payments tab tell it as `zone` and `zone_from`, and
  `afina:scommerce:paid-status` prints its time in that zone. No event changes. **Upgrade:** with the workers stopped, run migration
  `2027_01_25_000001_add_afina_finance_payment_times`; until it ran, payments work as before.
- Added: `php artisan afina:secret:rotate` encrypts stored credentials and document links with the current key, a step
  before a key in `AFINA_SECRET_PREVIOUS` is removed; what else needs the old key is in [Secrets](docs/connections.md#secrets). The docs named such a run, but no command did it.
- Added: a legal document keeps the link its buyer may open without a login, such as the public page of an invoice.
  A package sets it with `DocumentRegistry::setBuyerLink()`, and a shop template lists the documents of an order with
  `SCommerce\BuyerDocuments` ([order page and e-mail](docs/scommerce-adapter.md#your-invoice-on-the-order-page-and-in-e-mails)). Whoever has the link can open
  the document, so it is stored encrypted and is in no event, log, export or agent answer, the Documents tab shows it only with
  `afina_documents_view`, and an erasure removes it. **Upgrade:** run migration `2027_01_24_000001_add_afina_document_buyer_url`; until it ran,
  no link is kept and the list is empty.
- Fixed: the report of pending polls compared the creation time of a never-read entity, kept in the website's local time, with a UTC
  cut-off, so it came early or late by the zone's offset. Where the offset is not zero, such a group of entities gets a new reference
  once, and what was stated about the old one does not carry over.
- Fixed: the title of a settlement review cut the start of its period as UTC, so January of a zone east of UTC read as 31 December.
  The zone of a period is kept (`day_zone`); give `SettlementImporter::import()` the start as a `DateTime` in a named zone to set it.
- Fixed: after a change of the website's time zone the reviews of postings, settlements and external money, and the decisions of agents,
  were shown and counted at another time, and the history of a posting was too. When a review was opened (`opened_ts`), an agent decided
  (`decided_ts`) and a step was logged (`created_ts` of `afina_posting_log`) is kept as UTC seconds too; the decisions and the log keep
  their zone (`day_zone`), and `PeriodQueries::history()` returns it as `zone` and `zone_from`. Accounting dates do not change.
  **Upgrade:** with the workers stopped, run migrations `2027_01_23_000001_add_afina_decision_and_review_times` and
  `2027_01_23_000002_add_afina_settlement_period_zone`; until they ran, all works as before.
- Fixed: after a change of the website's time zone a quarantined payment webhook receipt could be told at another time, and one waiting
  for its account binding could be timed out or released early or late. When a receipt arrived and was quarantined, replayed and
  dismissed is also kept as UTC seconds (`received_ts`, `quarantined_ts`, `replayed_ts`, `dismissed_ts`), with its zone (`day_zone`);
  the lists of receipts tell it as `zone` and `zone_from`. **Upgrade:** with the workers stopped, run migration
  `2027_01_22_000001_add_afina_finance_receipt_times`; until it ran, receipts work as before.
- Fixed: on MySQL and MariaDB `afina_facts.occurred_at` and `afina_connections.throttled_until` hold UTC in a `TIMESTAMP` column, which
  could move or refuse a time the database session's clocks skip. Migration `2027_01_22_000002_change_afina_utc_timestamps_to_datetime`
  makes them `DATETIME(3)` with the same values. Run it with the database session time zone the application always used.
- Fixed: reloading the page after a refused form (a connection that could not be saved, for example) said Method Not Allowed. It opens the form's tab again.
- Changed: a connection field with a default says which one applies when it is left empty, `(default: 2)`, instead of `(optional)`.
- Changed: the countries, currency and domain of an invoicing rule are chosen from lists instead of typed, several values one after
  another; the domains are the sites of sMultisite. The currency of money reported by hand is chosen from a list too. What is stored does not change.
- Changed: the time zone of the business, asked with the start day of a change, is chosen from a list in the manager instead of typed.
  A value refused for a field with more than 50 choices is answered with their number, not with all of them.
- Fixed: on MariaDB with `explicit_defaults_for_timestamp` off (the default up to 10.9) the server gave a table's first required `timestamp`
  `ON UPDATE CURRENT_TIMESTAMP`, so a later update of the row replaced that time by the present one: `occurred_at` of
  `afina_facts`, `received_at` of `afina_webhook_receipts`, `woken_at` of `afina_wake_signals` and `asked_at` of
  `afina_order_addresses`. **Upgrade:** run migration `2027_01_19_000001_remove_afina_timestamp_on_update`; it keeps types and
  values and cannot restore a time already replaced.

- Fixed: a change of the website's time zone while a refund was in flight could make it look lost, release its amount and allow a
  second refund. When an operation was recorded and last sent, and until when it is leased, is now also kept as seconds since 1970 UTC
  (`created_ts`, `last_dispatched_ts`, `lease_until_ts` of `afina_operations`); see
  [A change of the website's time zone](docs/operations.md#a-change-of-the-websites-time-zone). The older columns keep their type and
  meaning. **Upgrade:** stop the workers, update, run migration `2027_01_18_000002_add_afina_lease_and_dispatch_seconds`, start them; until it ran,
  operations, deliveries and jobs fail before anything is sent, and the manager cannot list deliveries. Earlier rows are read in the website's present zone; those in the hour the clocks repeat are named in the log.
- Fixed: a change of the website's time zone could give a delivery or background job that was still running to a second worker, or let an
  order go to another document service meanwhile. Their leases are kept as UTC seconds too (`lease_until_ts` of `afina_deliveries` and
  `afina_jobs`, same migration).
- Fixed: a parked delivery whose consumer named the deadline or wake time (`until`, `wakeAt`) in another zone than the website's, such as UTC,
  expired or ran early or late by the difference. The start and deadline of a park are kept as UTC seconds too (`parked_ts`, `parked_until_ts`),
  and a change of the website's time zone moves neither.
- Fixed: a change of the website's time zone could end the claim of a document service on an order early, so a person could give the order to
  another service while the first was still issuing; it could also give a payment webhook receipt to a second worker. Both are kept as
  UTC seconds too (`claimed_ts` of `afina_document_issuers`, `lease_until_ts` of `afina_finance_webhook_receipts`). The lease of a
  poller has the same column in `afina_checkpoints`, which a polling package has to write. **Upgrade:** with the workers stopped, also run
  migrations `2027_01_20_000001_add_afina_claim_and_poll_lease_seconds` and
  `2027_01_20_000002_add_afina_finance_receipt_lease_seconds`; until they ran, no service issues documents and payment webhook
  receipts wait. [What is not covered](docs/operations.md#a-change-of-the-websites-time-zone) is listed in the docs.
- Fixed: `RefundRequested`, `RefundRequestDecided` and the list of refund requests could tell a time an hour off in the hour the clocks
  repeat in autumn, or off by the difference after a change of the website's time zone. Both times are kept as UTC seconds too
  (`created_ts`, `decided_ts` of `afina_refund_requests`), with the zone of the request (`day_zone`). **Upgrade:** run migration
  `2027_01_21_000001_add_afina_finance_refund_request_seconds`; until it ran, requests work as before. Published events stay.
  A waiting request of the repeated hour that has no seconds is counted as old by the zone of the request, as its age is shown,
  and a change of the clocks no longer moves that count by an hour.
- Fixed: when aFina recorded or last changed a document, when its deadline was waived, when its personal data was erased and when a later reading was
  recorded were told off by the website's difference from UTC, one or two hours in Bratislava. No stored value is changed.
- Fixed: after a change of the website's time zone an unchanged order was published again as `OrderUpdated` with another creation time, which
  could also choose another version of the document service rules. An order keeps the creation time it was first recorded with, unless
  that time is edited in the shop, which is published as before. **Upgrade:** run migration
  `2027_01_21_000002_add_afina_source_state_local_created_at`; until it ran, such an edit alone is not seen.
- Fixed: `OrderQuery` with a period that begins or ends in the hour the clocks repeat could leave out orders of that hour. After a change of the
  website's time zone the period follows the creation time an order keeps.
- Added: `EventTime::told()`, `Timestamp::fromLocal()`, `OrderSnapshot::withCreatedAt()` and `OrderIngest::recorded()`.
- Added: `EventTime::columns()` and `EventTime::maybePassed()` write and query a moment kept in both columns, `EventTime::fixed()` reads
  a deadline by its seconds alone, and
  `Operations\OperationTimes` reads the times of an operation.
- Fixed: money recorded by hand in the shop is counted on [the day the person entered](docs/scommerce-adapter.md#a-paid-status), taken in
  the website's time zone and no longer in UTC: 31 December entered at 00:30 on 1 January was counted on 1 January. The receipt
  form keeps the zone with the day (`paid_on_zone` in the metadata of the ledger row). A receipt of an earlier form has none, so the zone kept with its money is marked `assumed`. Payments already
  counted do not change.
- Added: `php artisan afina:scommerce:manual-days [--json]` lists money recorded by hand that is counted on another day than the one entered. Read-only.
- Fixed: the time of an aFina payment in the sCommerce ledger (`captured_at`) is in the website's local time, as sCommerce writes and
  shows its own; it was UTC. Rows already written do not change.
- Fixed: times of payment facts and of a delivery's event in the manager and the agent tools were shown early or late by the website's
  UTC offset. `occurred_at` there is now RFC 3339 UTC (`2026-12-31T23:30:00.000Z`), as the other times.
- Added: payments, refunds and money recorded by hand in the shop keep the time zone they were recorded in: columns
  `day_zone` and `day_zone_from` of `afina_transactions` and `afina_shop_manual_money`. An adopted payment has the zone of its
  movement. No time, booked day, event or hash changes. Migration `2027_01_18_000001_add_afina_finance_money_day_zone` gives
  earlier rows the website's present zone, marked `assumed`, and adopted payments the zone recorded with their movement; until it runs, only the zone is not kept. Stop the workers
  during the update: a row an older one writes after the migration has no zone.
- Added: `Support\EventTime` stores and reads [a moment and its time zone](docs/integration.md#times-and-their-zone) the same way in
  aFina and its packages. `SiteDay::of()` takes the zone to use, and `InternalCapture` a `dayZone` for a source in another zone.
- Added: `SettlementEntry::$conversionNumber` (`ConversionNumber`) keeps [the number a provider gave for a conversion](docs/settlements.md#movements)
  as it wrote it, also when it does not name the currency. It is no rate and never calculated with. Settlement reviews show it
  apart from a rate. Movements without it keep their content hash, and no migration is needed.
- Changed: [the accounting date of outside money is fixed once](docs/external-money.md#days-and-time-zones).
  `ExternalMoneyLedger` turns a reported time into a day only in the time zone kept with the movement, UTC for one without
  it, and no longer also in the website's zone of today, which could hide a changed day. The very time told before is
  never a change. Money that waits for its order keeps its zone too when its day changes, and the time made
  of a reported day, which Finance gets, is on that day in the kept zone (`SiteDay::at($day, $zone)`). No recorded day is changed. A
  package that sends another made-up time for the same day, not the day itself (`occurredOn`), may cause one question.
- Added: whether a time of external money is the service's own or made by aFina from a day: columns `occurred_from` and
  `reported_from` (`ExternalMoneyLedger::FROM_TIME`, `FROM_DAY`; NULL is not known, as for all earlier rows). Migration
  `2027_01_17_000003_add_afina_finance_external_money_time_origin`; until it runs, only the origin is not kept.
- Changed: releasing money that is no aFina refund from a withdrawn correction is now a
  [hand-over to external settlement](docs/legal-documents.md#decisions-by-hand), never a confirmation that it was returned:
  in the stored decision, `CorrectionDecisions::history()`, `SettlementRecord::$handedOverMinor` and the Documents tab. It needs a
  reason: `CorrectionDecisions::release()` without a note is refused with `reason_required`. When the duty closes, and the
  release of an aFina refund, do not change.
- Added: `CorrectionDecisions::history()` tells the settlement decided about (`settlement`: id, kind and ref),
  `handed_over_minor` and whether the reason was recorded (`reason`). Migration
  `2027_01_17_000002_add_afina_correction_hand_overs` (column `handed_over_minor` of
  `afina_document_correction_decisions`) fills earlier releases only where what was stored proves the amount; one with a part of an aFina refund in it stays
  unknown (null, and said so on the page). Those handed over show "reason not recorded".
- Changed: only a person decides a [voucher treatment](docs/payment-events.md#a-treatment-decided-later), as it cannot be changed
  later. `afina.review.act` refuses the four actions, and `TreatmentDecisions::decide()` and `InternalPayments::decideTreatment()`
  refuse an actor `mcp:<id>` with `TreatmentNeedsPerson`.
- Added: agent tool `afina.review.propose` proposes a decision of a review that takes proposals (`Review\TakesProposals`, feature
  `proposals`), for now the voucher treatment. The review shows it to the person; it closes nothing and publishes nothing.
  Migration `2027_01_17_000001_add_afina_payment_treatment_proposals` adds the columns; until it has run, deciding works as before.
- Added: a connector can declare mapping domains that are
  [accounting decisions](docs/integration/accounting-erp.md#mappings-only-people-decide) (`Connectors\DeclaresDecisionDomains`).
  The mapping and settings tools refuse an agent such a mapping (`SettingException::PEOPLE_ONLY`), however its domain is spelled; the manager works as before.
- Added: `TreatmentDecisions::handOver()` takes over a treatment a person
  [decided earlier in a connector](docs/payment-events.md#handing-over-an-earlier-decision), with who decided and where.
- Changed: *Confirm and release now* on an adjustment that an agent decided needs the new permission `afina_release` besides
  `afina_manage`. No role gets it, Administrator included: grant it to the roles that may shorten the hold. Undo, and the
  confirmation of a decision that is not held, stay with `afina_manage`; agents stay refused. See
  [Decided by agents](docs/accounting-periods.md#decided-by-agents).
- Added: *Overview* shows how many adjustments of agents are held and when the first hold ends. With an address in the
  *Settings* tab (or `periods.agent_adjustment_notice_email`; empty by default), one e-mail per decision goes there as well,
  with nothing about the order or the reasons. A failed mail is tried five times at most and shown on *Overview*; it changes
  nothing about the hold. Only people change the address. New command `afina:periods:notices`, run by the scheduler. Migration
  `2027_01_17_000004_add_afina_agent_hold_release_and_notices` registers the permission and adds `notice_state`, `notice_tries`
  and `notice_at` to `afina_posting_decisions`; until it runs, no mail is sent. The early release needs the
  permission from the first request on this version, so run the migration and grant it right after the update.
- Changed: only a person decides to post on the original day (`post_original` of the `periods` review), and after a person
  undid an agent's decision only people decide about that posting from then on, also in reviews opened later.
  `afina.review.list` marks these actions `people_only`, and `PeriodRegistry` refuses an agent itself.
  See [who may decide](docs/accounting-periods.md#who-may-decide).
- Changed: the reason and evidence in the `agent_decisions` review need `afina_manage`; `afina_view` alone sees that they
  exist. A package marks such details of its own with `ReviewItem::$written` (feature `written_details`).
- Added: the money a withdrawn correction was settled by [can be moved or released](docs/legal-documents.md#decisions-by-hand)
  on the Documents tab (permission `afina_refund`): to a correction of the same document that stands, up to what it owes, or
  to none, which makes an aFina refund `correction_due` again. Both are kept as decisions with who took them.
- Added: `CorrectionLedger::withdrawAndReserve()` links the withdrawn correction to its replacement
  (`CorrectionRecord::$replacedBy`), and the replacement takes over the settlement when it is settled by the same money.
- Changed: the `withdrawn_settled` review counts only what a withdrawn correction still holds, and closes when its linked
  replacement is settled by the same money or standing corrections use the whole refund. It stayed open for good before.
- Added: `CorrectionLedger::identifySettlement($settlementId, $refundId, $actor)` tells that a refund made outside aFina is
  the aFina refund recorded later, so no second correction is due for it. A replacement settled by the same money keeps that,
  for the part that was identified and the refund still covers (`SettlementRecord::$identifiedMinor`).
  Migration `2027_01_16_000001_create_afina_document_correction_moves`; until it has run, corrections work as before.
- Added: `JobRequest::$bringForward` lets a hint with news [bring a waiting retry forward](docs/operations.md#background-jobs)
  past the job's backoff, never past a Retry-After or a deferral. Migration `2027_01_15_000001_add_afina_job_retry_floor`
  (columns `retry_floor_at` and `bring_forward_at` of `afina_jobs`): run the migrations before the job worker starts on
  this version.
- Fixed: masked texts keep Stripe's permission names `report_runs_and_report_types_read` and `_write`, which were taken for
  tokens in the note of a settlement page. Only these exact names are kept.
- Fixed: the ids of `MockPaymentProvider` can no longer read as card data, which made a test fail now and then.
- Added: one question per payment for a [voucher treatment nobody knows](docs/payment-events.md#a-treatment-decided-later).
  A capture recorded with the treatment `unknown` opens one review (source `voucher_treatment`) for all connectors together,
  closed only by choosing a treatment. A payment source that learns it first calls `InternalPayments::decideTreatment()`. The
  first decision stays. New table `afina_payment_treatments` (migration
  `2027_01_15_000019_create_afina_finance_payment_treatments`), which also opens the question for earlier such captures.
- Added: event `PaymentTreatmentDecided` (v1, entity `payment_treatment`), published once when such a treatment is decided.
  `PaymentCaptured` and its hash do not change.
- Added: `PaymentRecord`, as `PaymentQueries::forOrder()` returns it, has `$methodCode`, `$treatment` (the one in force, with its
  role) and `$treatmentDecidedAt`.
- Added: [Decided by agents](docs/accounting-periods.md#decided-by-agents). When an agent links an accountant's entry to a
  posting or decides to post it as an adjustment, the decision stays in the *Reviews* tab (source `agent_decisions`), with a
  count on *Overview*, until a person confirms or undoes it. Undo makes the posting wait for a new decision (review code
  `DECISION_UNDONE` when nothing else stands against it); it is refused while the entry is on its way or posted.
- Changed: an adjustment decided by an agent is held for `periods.agent_adjustment_hold_hours` (24 by default, 0 for none)
  before it is sent; a person can release it at once. The posting is `waiting` with the code `DECISION_HELD`, so connectors
  need no change; `PostingRecord::$heldUntil` tells them when to try again. Migration `2027_01_15_000002`; until it runs,
  agents' decisions are neither listed nor held.
- Changed: [days of external money follow the website's time zone](docs/external-money.md#days-and-time-zones), not UTC.
  `ExternalMoneyLedger` compares and shows the day of a movement at the website and keeps it with the time zone it was
  taken in. Neither the upgrade nor a later change of the website's time zone opens a review for a day nobody changed;
  movements recorded before keep their UTC day. Stored payment times and event payloads stay as they are. Migration
  `2027_01_15_000001`; until it runs, days are compared in UTC as before.
- Added: `ExternalMovement` takes a day (`occurredOn`) from a service that tells no time, and `Support\SiteDay` gives
  packages the website's time zone, its days, and a time for a day that is never ahead of now once the day has begun
  there. A payment a person reports by hand is such a day: it is no longer refused in the morning on a website east of
  UTC, and west of UTC Finance records it at the start of that day there instead of at midnight UTC.
- Added: [hold a delivery](docs/delivery.md#hold-a-delivery) while a person's decision about it is stored.
  `Parking::hold($consumerId, $eventId)` locks one delivery in the caller's transaction and returns its current
  `DeliveryRecord`; the worker can neither claim nor expire it meanwhile. `Parking::wakeHeld($delivery)` makes it run again,
  also past its park deadline, once per wake. Lock the package's own rows and publish events before the hold.
- Changed: a parked delivery woken while it ran, in a run that began before its park deadline, gets one more run instead of
  ending `PARKED_EXPIRED` when it parks after the deadline.
- Changed: the delivery worker skips deliveries locked by another transaction (PostgreSQL 9.5, MySQL 8.0.1, MariaDB
  10.6 and later) instead of waiting for them. A run, `claimNext()` and a paused consumer's probe go on to the next due
  delivery, and those that could not be claimed do not count for `--limit`; a probe that could claim none stays due.
  Migration `2027_01_13_000013_add_afina_delivery_wake_held` (column `wake_held_at` of `afina_deliveries`): run the migrations before the worker starts on this version.
- Added: agent tools for [questions to an accountant](docs/setup-checks.md#asking-an-accountant): `afina.advice.ask` drafts,
  previews and shares a request, `afina.advice.answers` lists requests and answers (names and texts only for one request),
  `afina.advice.review` accepts or turns down an answer and applies a proposed value only with the token of its preview.
  They need `afina_manage`. `Questionnaires::accept()` and `reject()` take a null reason, stored as none, when the owner told
  an agent to skip it; the manager page still requires one. `draft()` and `share()` take an optional reason.
- Added: [Questions to an accountant](docs/setup-checks.md#asking-an-accountant) on the *Setup* tab. A manager ticks open
  decisions of a connection, names the accountant, previews and shares the questions, opens a page to print, records advice
  given outside aFina and accepts or turns down each answer; a proposed value shows its settings preview and is applied only
  with its token. Viewers get no form: they see states, days, numbers, the questions with their help, choices and examples,
  each answer's source, date and whether it proposes a value, and the logged event names, but no names, explanations,
  current or proposed values, references, reasons or actors. `QuestionnaireAdmin::list()` and `show()`
  read for the page; `Questionnaires::list()` also counts the answers.
- Fixed: an answer to a question about a checkbox setting can propose its value; it was refused, or could not be applied. A draft
  with such a question saved by an earlier version can still be shared, and its preview shows the choices as they will be shared.
  A request already shared by one keeps its old choices: revoke it and ask again to apply a proposed value.
- Changed: a request shared without a last day ends 30 days ahead; the maximum stays 90 days.
- Changed: whoever gave an answer can no longer review it (`QuestionnaireException::OWN_ANSWER`), also when their account
  manages aFina. Advice entered from outside aFina counts as the answer of the request's accountant.
- Added: [decisions about corrections by hand](docs/legal-documents.md#decisions-by-hand). The Documents tab shows the
  corrections of a document, what settled them and the open duties. A manager with `afina_refund` records what settled a
  credit (an aFina refund, money returned elsewhere, or the document's own open amount), records a reserved correction as
  issued by hand, or releases a blocked reservation (`CorrectionDecisions`, new table
  `afina_document_correction_decisions`). Each needs a confirmation, keeps who decided, is refused when the
  correction changed since the page was shown, and moves no money. Agents have no tool for them.
- Changed: a reservation issued by the external route takes the evidence and actor of that route also when the package had
  put its own on the reservation.
- Added: [previews, tables and notices of reviews](docs/integration/operator.md#previews-tables-and-notices), all optional for a package. An action
  can have a preview (`PreviewsReviewAction`) and then runs only with its token, which is refused once an input or what the
  preview shows has changed. An action can be for people only: `afina.review.act` refuses to run it, and previews it if it has a preview. An
  input can be a `number`, checked as a decimal string with a scale and limits. A source can return a notice after an action
  (`ResolvesWithNotice`), a review can carry a plain table (`ReviewTable`) and more than 20 details (`pagedDetails`).
  `afina.review.list` reads one review with `source` and `case`. `ReviewSources::FEATURES` tells a package what this version
  can do. Sources built for earlier versions run unchanged.
- Added: [money of an unlinked invoice](docs/external-money.md#an-unlinked-invoice). The money ledger keeps the invoice
  each movement was adopted through, and `ExternalMoneyLedger::unbound($invoice, $order, $reason)` acts on the
  movements of an invoice that is no longer the order's: a payment opens the review `EXTERNAL_MONEY_UNBOUND` and
  Finance stays as it is, a credit or write-off is taken off the order. Movements adopted before have no known invoice,
  so each that may be of it is asked about, one review at a time. A person keeps the money on the order or takes it out
  (`afina_capture`, confirmed; the refund's reason is `external_money_unbound`). A repeat changes nothing; once the
  invoice is bound again, the next `observe()` closes the review or counts the credit again. A package calls it just
  before `ExternalReferenceRepository::detach()`, which does not call it by itself. `tracksBindings()` tells whether
  the migration `2027_01_14_000001` ran. An `external_money` review open during the upgrade gets a new revision on its
  next recheck, because its candidates now name their invoice.
- Added: [typed reference refusals](docs/integration/accounting-erp.md#external-references).
  `ExternalReferenceRepository` throws `ReferenceContentionException` (try again), `ReferenceErasedException` (stop for
  good) or `ReferenceConflictException` (ask a person). All extend `ReferenceException`, which is no longer final and
  stays the type for invalid input. Messages are unchanged.
- Added: [another day of an adopted payment opens a review](docs/external-money.md#another-day). When an accounting
  service shows an adopted payment with another day, `ExternalMoneyLedger::observe()` opens
  `EXTERNAL_MONEY_CASH_REDATED`, which names both days; Finance keeps its amount and day and sends no event. A person can
  only settle it, and the day back at the adopted one closes it. When the amount changed too,
  `EXTERNAL_MONEY_CASH_CHANGED` opens and names both days. A new day of a credit or write-off is recorded without a
  review, and money that still waits is adopted with the latest day, after a new look at its review. Packages can check
  for the constant `ExternalMoneyLedger::CASH_REDATED`. Migration `2027_01_13_000001`.
- Added: [the package learns of a person's decision on external money](docs/external-money.md#telling-the-package). After
  a decision of an `external_money` review is committed, aFina fires `afina.ExternalMoneyDecided.<source>` once, with the
  movement's identity, the decision, the new state, the order and the payment, never the person or the reason. Only
  listeners of that source are called; one that throws changes nothing. It is a hint: read the state with
  `ExternalMoneyLedger::find()` and keep the regular sync.
- Added: [refunds of shop payments](docs/scommerce-adapter.md#refunds-of-shop-payments). A refund a person records in
  the shop against a payment aFina counted from the shop (cash, transfer, *How was it paid?*), by "Record return" or
  sCommerce's external refund API, becomes one internal refund `ledger:<row id>` of its `scommerce` capture (a return:
  the oldest payment of its method that holds all of it), so the order's money position and the connectors see the lower
  cash at once, also for a part. The scan reads refund rows in the same pass and checkpoint as captures; rows before
  the baseline and refunds of rows aFina wrote are left alone. A refund above what the capture still holds is not
  recorded: it opens a `SHOP_REFUND_ABOVE_CAPTURE` review (*Dealt with outside aFina* records nothing) and the scan
  goes on. The ledger consumer skips `PaymentRefunded` of the source `scommerce`. `InternalPayments::refund()` throws
  `InternalRefundExceedsCapture`, a `FinanceException`, for more than the capture holds; `InternalPayments::refundKey()`
  names a refund's idempotency key. The review list
  `shop_manual_money` is now called *Money recorded by hand in the shop*. Counting a paid status as received records
  the refunds the shop recorded of it in the same transaction: a failure refuses the decision and keeps it open.
  The scan reads ledger rows of every status, so a review closes by itself when the shop took its row back even if
  sCommerce's event was missed.
  A return chooses its payment under the order's lock against balances read under it, so a concurrent refund does
  not open a review when another payment of the method holds all of it. It checks under that lock that the return
  itself was not recorded meanwhile by an event or a scan, so it never takes it from another payment or opens a review.
  The oldest payment is the oldest row of the shop's ledger, also when Finance counted a later one first.
  A return waits for another payment of its method only when the scan will count that one by itself; for one in
  another currency, held for a person's decision or decided not to be money it opens the review at once.
- Added: [money reported by a person](docs/external-money.md#reported-by-a-person). A manager with `afina_capture`
  reports a payment, credit or write-off seen in an accounting service no package reads, with evidence, for one order:
  Payments tab or the MCP tool `afina.external_money.report` (destructive, money, `confirm=true`, reason optional). It
  goes through `ExternalMoneyLedger::observe()` on the evidence basis from aFina's internal source `manual_evidence`
  (`ManualEvidence`, bound to the kernel contract `Payments\ExternalMoneyReports`), so the ledger's rules decide; it is adopted only when aFina's references bind the order on the
  named connection. `observe()` takes an optional actor and reason, kept with the events it writes (a new `reported`
  event for a person's report). `ExternalReferenceRepository::ofLocal()` lists the live bindings of a local entity on a
  connection.
- Changed: the external money ledger numbers a movement's events from the movement's row, which keeps the number and id
  of its last event (`last_event_seq`, `last_event_id`; migration `2027_01_11_000001` fills them from the existing
  events). Writing an event reads no events and takes no lock on the events table. Before, the first event of a
  movement held for review took a gap lock on InnoDB, so two people deciding two held movements at once could
  deadlock. An adoption that waited for the order lock still never reuses a sequence number. Until the migration has
  filled a movement's row (a null `last_event_seq`), the ledger numbers its events from the last event as before and
  fills the row itself, so events written while the migration runs keep their numbers. Deploy this version to every
  worker before running the migration: an older worker writes events without the counter.
- Added: [resuming settlement readings](docs/settlements.md#resuming-a-reading). Every stored page records the cursor
  to go on from; `SettlementImporter::import(resume: true)` carries on the newest reading of the period that stopped
  before its last page, with the pages, movements, balances and time of its complete pages, and asks no page again that
  was stored complete. A page is now stored only after its balances were checked against those told before. New migration
  `2027_01_12_000001_add_afina_settlement_import_resume` (columns of `afina_settlement_imports`, and `page` of
  `afina_settlement_sightings`).
- Changed: an incomplete settlement page records none of its movements, in any reading: they are recorded, and correct
  what is known, when the page is read again complete. Movements recorded from incomplete pages before stay as they are.
- Added: `SettlementPage` takes a `reason` for an incomplete page (`SettlementPage::REASONS`: `permission_missing`,
  `report_not_ready`, `unreadable_movement`, `other`) and a short `note`, masked. The reading keeps them,
  `SettlementStatement` has `reason` and `note`, and the `SETTLEMENT_PARTIAL` review names the reason in its title and
  remedy and shows the note. A source that gives no reason gets the review as before.
- Added: `SettlementEntry` takes a `rate` without `original` when one side of its pair is the balance's currency, and the
  kind `charge_failure` (negative) for a charge that failed after it was booked. Content hashes of entries that use
  neither stay the same.
- Added: [capabilities of a package without a connection](docs/accounting-capabilities.md#a-package-without-a-connection).
  `CapabilityRegistry::registerPackage($provider, $areas, $declaration)` registers a declaration for the areas a package
  answers on the site; a line of another area refuses it. `CapabilityRegistry::siteOverview()` shows, area by area, the
  lines of such packages in place of the kernel's and Finance's, which stay where a package's declaration is refused or
  has no line for the area. The kernel and Finance register theirs with `registerKernel()` (internal).
- Added: an optional [treatment of internal captures](docs/payment-events.md#treatment). `InternalCapture` takes a
  `CaptureTreatment` (role `payment`, `discount` or `review`; voucher treatment `single_purpose`, `multi_purpose`,
  `promotional`, `customer_credit` or `unknown`; the source's movement reference), checked against fixed lists, with
  `review` exactly for `unknown`. It is kept in the journal row's metadata and published as the new optional
  `PaymentCaptured` member `treatment` (contract v1, JSON Schema updated). A capture without one publishes the same
  payload and hash as before. A repeat capture with another treatment throws. The sCommerce ledger consumer copies it
  into the row's metadata (`treatment_role`, `voucher_treatment`, `treatment_movement`) and its default minimisation
  policy allows `/treatment`'s members. Legal basis: LB-VOUCHER-SPV and LB-VOUCHER-MPV (`unverified` for aFina).
- Added: [a refund settled in parts](docs/integration/accounting-erp.md#corrections-and-how-they-were-settled). A
  `Settlement::REFUND` ref may be `<refund uuid>#<tag>`, so more of the same aFina refund, such as a top-up after an
  approved difference, settles a correction later as its own settlement; `Settlement::refundId()` reads the refund from
  a ref. A tag was chosen over raising the stored amount, as for `APPLIED`: stored settlements never change and a retry
  of an earlier part still returns it. Untagged refs are stored and counted as before.
- Changed: a refund settles at most its own amount across the corrections that stand: settlements of a withdrawn
  correction no longer use it up, so its replacement can be settled by the same refund (it was `refund_exhausted`).
  They stay in the withdrawn correction's history and its `withdrawn_settled` duty. What the invoice still has open
  counts a refund named by both once, and so does the refund's unallocated amount (the larger of what the withdrawn and
  the standing corrections settled counts, not their sum; of several withdrawn corrections the largest one counts, not
  their sum), so the part they name is not taken as two parts refunded. When several corrections name a refund, aFina
  cannot tell one replaced part from separate parts: if they may hold all of it the duty is a `review`
  `refund_overlap_unknown` with no amount, and if some of it is open either way, a `correction_due` with no amount.
- Added: `CorrectionQueries::forDocument($documentId, $originalId = null)` finds the correction a correcting document
  stands for, or null; `document_ambiguous` for a credit note of several invoices when no invoice is named.

- Added: four [correction ledger](docs/integration/accounting-erp.md#corrections-and-how-they-were-settled) calls, all
  optional. `Correction` takes `documentExternalId`, the id the correcting document will have: while the correction has
  no document, a document of its source under that id is not counted apart from it (one of another relation or other
  amounts leaves what is left unknown, `review` duty `expected_document_differs`), so a reserve between
  `DocumentRegistry::record()` and `CorrectionLedger::record()` is no longer refused for room that is free, and
  `record()` finds the document by it (`CorrectionRecord::$documentExternalId`) and refuses a `documentId` of another
  document, a late expected id that contradicts the attached document, and an in-place cancellation (`conflict`). A `CANCELS` correction whose
  `documentId` is the original records the issuer's cancellation of the original itself (external route; `inPlace()`):
  only once the original is cancelled (`original_not_cancelled`, `original_not_issued`, `in_place_not_reserved`), once,
  never withdrawn (`cancelled_in_place`); a refund settles it. `CorrectionLedger::reissue()` abandons a reservation and
  records the issued correction under another key in one transaction (`CorrectionRecord::$reissuedAs`); a key already
  recorded for another correction is `conflict`. `CorrectionQueries::installed()` tells whether
  the ledger's tables exist, without throwing.
  Upgrade: run the migrations (new nullable columns `afina_document_corrections.document_external_id` and
  `reissued_as_id`). Corrections without the new arguments are stored and counted as before; until the columns exist,
  only a reserve that names `documentExternalId`, and `reissue()`, fail.

- Added: [refunds of internal payments](docs/finance.md#refunds-of-internal-payments). `InternalPayments::refund()`
  records money of an internal capture that went back to its source as a confirmed `afina_refunds` row, a journal
  refund row naming the capture and a `PaymentRefunded` with the gateway shape and no connection, in the caller's
  transaction (`InternalRefund`, `InternalRefundResult`). One refund per source and reference; more than the capture
  holds is refused. The sCommerce ledger writes it against the capture row.
- Added: [*Take it out of Finance*](docs/external-money.md#later-changes) on `EXTERNAL_MONEY_CASH_REVERSED` and
  `_DEALLOCATED` reviews (`ExternalMoneyLedger::TAKE_OUT`, needs `afina_capture` and a confirmation): it refunds what
  Finance still holds of the adopted capture, once, so `cashMinor` and `cashWithdrawnMinor` drop; the movement then
  counts for no order and is new money if it comes back on its invoice. `ExternalMoneyLedger::actionsFor()` tells the
  decisions a review offers; `actionsOf()` takes an optional third argument.
- Added: [ledger calls for packages](docs/external-money.md#payments-the-package-captured-before).
  `ExternalMoneyLedger::adoptExisting()` adopts a payment movement for a Finance payment the package captured before,
  without a new capture, and refuses one that does not fit with an `EXTERNAL_MONEY_EXISTING_*` code
  (`AdoptionResult::REFUSED`). `ExternalMoneyLedger::find()` reads a movement's state, review code, order and payment
  as a `MovementState` without a lock. `AdoptionResult` has the `ledgerKind` of the adopted or linked payment. A
  reference typed `<source>.order` binds that source's order. `ExternalOrigins::exporting()` takes a list of
  `OriginAllocation` for a payment applied to several invoices (new table
  `afina_finance_external_origin_allocations`), `exportedTo()` tells an export to a connection, and every
  `ExternalOrigins` call does nothing before its migration, except an export to several orders before the allocations
  table exists and an adoption before the origins table exists, which throw `FinanceException`.
  A movement row another worker inserted first keeps its currency: `adoptExisting()` throws `FinanceException` for a payment in another one.
- Added: [detached external references](docs/integration/accounting-erp.md#external-references).
  `ExternalReferenceRepository::detach(ReferenceQuery, $reasonCode)` ends a binding and keeps its row with the time and
  the reason; `find()`, `reverse()`, `reverseMany()` and the money ledger use live bindings only, `history()` returns
  every row of a binding, and subject export and erasure cover detached rows. Attaching the same remote id again
  revives the row; another remote id after a detach is a new row. `page()` lists the live references of one scope by
  id, at most 500 a page, so packages need not walk id ranges with `reverseMany()`. `ExternalReference` has
  `detachedAt`, `detachReason` and `isLive()`; `reverse()` takes an optional shared lock, which the
  [money ledger](docs/external-money.md#bindings) uses so a detach waits for an adoption in flight. A migration adds
  `detached_key`, `detached_at` and `detach_reason` to `afina_external_refs` (existing rows stay live) and widens the
  unique index of a binding by `detached_key`. The payments list in the manager shows live bindings only. A detach applies only to the live version it read
  (a detach and revive by another worker in between leaves the new binding alone), and a revival runs in a savepoint
  so a unique violation cannot abort an enclosing PostgreSQL transaction. An attach re-reads the binding when another
  worker detaches, revives or changes it in between (it never adds a second row for a revived remote id, also when that row only appears between the read and the insert), and gives up
  with a `ReferenceException` after five lost races.
- Added: [undoing an accepted answer](docs/setup-checks.md#asking-an-accountant). `Questionnaires::undoPreview()` and
  `undo()` take back the setting change an acceptance made: a value in force is reverted (`reverts`), a planned one is
  cancelled, and a later edit of the setting blocks the undo (`edited_later`) and is kept. The answer becomes `undone`,
  its advice record is withdrawn and the decision evidence records an activation `withdrawn`, in one transaction; a
  repeat changes nothing. `disagree()` flags an accepted answer with a reason and changes nothing (`owner_decision`
  `disagreed`; no reversal). The hold of an unfinished acceptance now says when accepting again is possible
  (`retry_at`) and whether that only finishes the existing acceptance. Revoked and expired requests no longer leave
  unanswered questions awaiting a response (`closeExpired()`, run by `afina:settings:activate`). Additive: no
  migration, no event or payload change.
- Added: a credit [applied to the corrected document itself](docs/legal-documents.md#corrections). `Settlement::APPLIED`
  (ref: the original's aFina id; credits only) settles a credit with no money moved, capped at what the original still
  had open: its total less aFina payments for it or its orders net of refunds, less refunds that settled its
  corrections, credits retained or offset elsewhere, and credits applied before (`exceeds_open`; `open_unknown` when that cannot be told, also when an external refund is told while the payments show refunds beyond those settled through aFina;
  `applied_not_original` for another ref). The rest of a credit is applied later under the ref `<original id>#<tag>` (tag of up to 64 of `A-Za-z0-9._:-`). It is never cash or a refund. A payment recorded later that leaves the
  original paid above its open amount opens a `review` duty `applied_then_paid`; nothing is reversed. Additive: existing
  kinds, stored settlements and events do not change.
- Added: [withdrawing a correction](docs/legal-documents.md#corrections) whose correcting document the issuer voided.
  `CorrectionLedger::withdraw()` takes back an issued correction once its correcting document is cancelled in aFina
  (`not_issued`, `document_not_cancelled`); it becomes `withdrawn`, keeps its lines, document link and settlements, and
  no longer counts against what is left. Settlements kept on it open a `review` duty `withdrawn_settled`; no money moves.
  `withdrawAndReserve()` reserves the replacement under the same lock, both or neither. `CorrectionRecord` gets
  `withdrawnReason` and `withdrawnBy`; reserving or recording the key of a withdrawn correction is refused
  (`not_pending`), as for an abandoned one. Optional: packages that never call it see no change. Upgrade note: run the
  migrations (two new nullable columns of `afina_document_corrections`).
- Added: [who decided what](docs/decision-evidence.md). Acknowledging the notice, an owner decision (decided, pending,
  referred to an accountant, tax adviser or tax lawyer, or an answer turned down), advice the owner entered, the
  accountant's own answer, a confirmation (an accepted answer, a profile approved in aFina or recorded by the owner, a
  withdrawal) and an activation are each a row of the new table `afina_decision_evidence`, with actor, sign-in role, time,
  connection and account, setting version, choice, reason and notice or guidance version, but no names or answer texts.
  Acknowledgments and decisions are previewed and confirmed by hash; stale and repeated submissions are refused;
  amendments, withdrawals and replacements link the record before. Flags (`superseded`, `basis_changed`,
  `setting_changed`, `notice_changed`, `profile_flagged`, `scope_changed`, `plan_not_applied`) are read when shown and
  never rewrite a record. `Advice\DecisionEvidence` and `Admin\EvidenceAdmin` (`Operations::evidenceAdmin()`) give the
  preview, history, trace and a paged, redacted export; recording needs `afina_manage` in the manager. New language keys
  `evidence_does_not_*`. The manager screens follow.
- Added: [approved settings profiles](docs/setting-profiles.md). A profile names settings of one connection that a professional
  reviewed. Each version keeps the reviewed places and their values (secrets masked), the approver (an accountant with their
  own manager account, or recorded by the owner with day and evidence), the period, the guidance versions, the connector
  versions and the exclusions. States are draft, approved, expired, superseded and withdrawn. Approval binds a version to the
  setting versions that hold its values. A change of a reviewed place, of the guidance, of the connector version or of the
  connection's account leaves a flag that only a newly approved version clears, so a restored value is never approved again
  by itself. Credentials and changes of unreviewed places leave approvals alone. Activation previews the differences and
  writes the approved values through the settings history with a token; a clone to another connection is a draft without
  credentials, mapping values or fields the package fills in after connecting. `coverage()` tells which approvals covered a setting version
  at a time. `afina:settings:activate` records the flags every minute. New tables `afina_setting_profiles`,
  `afina_setting_profile_versions`, `afina_setting_profile_bindings`, `afina_setting_profile_flags` and
  `afina_setting_profile_events`; `MappingSettingKind::query()` is public. Agents read them with the new tool `afina.profile.list`; the manager page and
  the agent tools that change profiles follow.
- Added: [asking an accountant](docs/setup-checks.md#asking-an-accountant). The owner drafts questions from the open
  decisions of one connection, previews exactly what the accountant sees (the question, its help, choices, examples and the
  current value with secrets masked) and shares it with a named manager account until a day. The new permission
  `afina_advice_answer` (no role gets it) reads and answers only requests shared with that account; anybody else is told
  they do not exist. An answer changes no setting: a manager accepts or turns it down with a reason and applies a proposed
  value only through the settings preview and its token. Revocation, expiry, owner edits and moved settings close or
  outdate requests and answers; advice received offline is entered by the owner and marked as such. New tables
  `afina_questionnaires`, `afina_questionnaire_answers` and `afina_questionnaire_events`; new language key
  `permission_advice_answer`. The manager screens for it follow.
- Added: [guidance can be outdated](docs/guidance.md#outdated-guidance). `GuidanceLibrary::freshness()` derives from packaged data and the
  day whether a version is withdrawn, superseded, unverified, overdue for review or not yet in force (a missed review day
  does not prove a change in law). The manager shows the warning, the issuing authority, the official link, the jurisdiction
  and the day the sources were read beside each text, hides its made-up example and offers the accountant's question;
  `GuidanceAnswer::suggestions()` is empty then. `afina:guidance:report` lists overdue, unverified, withdrawn and incomplete
  guidance and translations that lag the source revision for maintainers, offline; addresses are asked only with `--links`
  and never change the state of a text. Optional for packages: `StatutoryRequirement` takes a last `authority`, `GuidanceRecord`
  a last `withdrawnOn` and `withdrawnReason`; a version or an answer lists the new keys only where there is something to say, but the shipped versions now
  carry the `authority` of their sources in `toArray()`. The fingerprint of a released version does not change. New language keys in `lang/en/guidance.php`.
- Added: the Setup tab and the new agent tool `afina.setup.list` keep technical checks and professional review apart.
  A check now says what it rests on (`SetupResult::$basis`: this site's data, a test service as a simulation, or the live
  service), beside when it ran, when a service last confirmed it and whether it is out of date. Professional review is a
  second list of the decisions that name an accountant or tax adviser (a `SetupFinding` with a `subject`): review suggested, awaiting response, reported by the
  owner, confirmation recorded or review due. The state is read from what the owner recorded (`afina.advice.record`, a form
  on the tab): a named adviser, a day and a reference make a confirmation, anything less is an owner report, and a role
  alone names nobody. aFina checks no credentials. The two are counted apart, never into one score, and neither changes
  the other: a recorded confirmation lifts no block, and a passed check or an outage changes no recorded advice. What is not known stays unknown: before the first run, or while the decisions check is unknown, the tab says so instead
  of "none". Optional for connectors: `SetupResult::of()` takes a last `$basis` argument and `SetupFinding` a last `$subject`; without it a result with evidence of a service reads
  "not stated", and results stored by earlier versions still load. Upgrade note: run the migrations (one new table).
- Changed: [an order marked paid](docs/scommerce-adapter.md#a-paid-status) in sCommerce, by its payment status or "Paid"
  for several orders, is no money by itself any more. It waits in the Reviews tab (*Orders marked paid in the shop*)
  until a person says it was received, with the method, the day and an optional reference (`afina_capture`), or that
  no money came. `scommerce.paid_status: capture` keeps the old behaviour; `afina:scommerce:paid-status` lists the
  captures made from a paid status earlier, read-only. The receipt form on the order page asks for the
  day and a reference too, and keeps them with the manager who recorded it. Upgrade note: run the migrations (one new
  table).

- Added: a payment an accounting service shows that [was recorded in the shop first](docs/external-money.md#recorded-in-the-shop-first)
  counts once. With the same reference (`ExternalMovement::$reference`, recognised through
  `ExternalMoneyLedger::recognise()`) it is linked to the recorded payment, adds no money and is not exported back; with
  the same amount only, or when two payments of that amount were recorded, it waits as `EXTERNAL_MONEY_RECORDED` with
  the decision *Same as the recorded payment*.

- Fixed: `ExternalReferenceRepository::attach()` inside a caller's MySQL transaction (repeatable read) gave up with
  "keeps changing" after losing one race, because every re-read showed the transaction's old snapshot. The retry now
  reads with a lock, and only a row known to exist (the row it lost on, by id, or the live row a unique violation
  reported: its id alone with a shared lock, then the row by id), so it never takes a gap lock on a binding or remote id
  that does not exist yet, and two losers updating the metadata never both upgrade a shared lock on one row. Outside a
  transaction it takes no lock.
- Fixed: a refund recorded in sCommerce on an aFina payment without aFina ("record external refund") counts against
  what aFina lets refund until the provider reports it, so a manager or a tool cannot refund the same money again.
  Packages report such refunds with `PaymentRefunder::countOutside()`.

- Added: [money recorded in an accounting service](docs/external-money.md). A package that reads payments, credits and
  write-offs from its service reports each with `ExternalMoneyLedger::observe()`. aFina adopts one once when it fits
  exactly one order bound to the invoice it was applied to, in the same organization, environment and currency, for what
  the order still owes: a payment becomes one capture through `InternalPayments`, a credit or a write-off only counts
  against the order and never becomes a payment. Ambiguous, partial, excess, unmatched and unknown cases, and money that
  may be aFina's own export with an open outcome, wait in the Reviews tab (*Money recorded in an accounting service*);
  counting one for an order needs `afina_capture`. `ExternalOrigins` keeps where money came from, so a payment aFina
  exported is never adopted back and one adopted from a connection is not exported to it again (`mayExport()`). A
  reversal, a deallocation or another amount is a linked event; an adopted payment is never rewritten and waits for a
  person. `ExternalMoneyLedger::position()` keeps cash, pending, withdrawn cash, credit and write-off apart. Optional: no
  package calls it yet. Upgrade note: run the migrations (three new tables).

- Added: [corrections](docs/legal-documents.md#corrections) kept apart from refunds. `Documents\Corrections\CorrectionLedger`
  records what a credit note, a debit note, a tax-only correction, a cancellation or a replacement changes per tax treatment
  and line, never more than is left, reserved before issue so two workers cannot over-credit, and how each was settled (an
  aFina refund, a refund outside aFina, an offset, a credit kept, a payment). `CorrectionQueries::position()` gives what is
  left and the open duties. A correction is issued only with its correcting document issued (`document_not_issued`).
  Nothing here starts a refund. Optional: credit notes of packages that do not call it are
  counted from their VAT breakdown, and no payload or content hash changes. Upgrade note: run the migrations (three new tables).

- Added: [Obligations](docs/obligations.md), a tab and three agent tools (`afina.obligation.list`, `.fulfil`, `.reopen`) that show
  what still has to happen on the accounting side, apart from whether an event was delivered. A duty is due, overdue,
  blocked, skipped, unknown, done by hand or verified, with where it comes from and when its source last looked. The
  kernel reports document deadlines (by the clock, in the deadline's own time zone), linked entities not read back from
  the accounting service, work a connection cannot do as it is set up (an export switched off, a missing permission) and
  every open review; a package adds its own with `ObligationSource`. The lists are paged per source and scoped by legal
  entity, connection, order and period; amounts need `afina_documents_view`. A person can record that a duty was done by
  hand with a reason and evidence; that writes nothing to any service. The review digest also reminds about overdue,
  blocked, skipped and unknown obligations, each once per `reviews.overdue_days`. Upgrade note: run the migrations (one
  new table); new option `obligations.poll_stale_days`.
- Added: the manager has a *Setting history* tab and the agent tools `afina.setting.preview`, `.apply`, `.plan`,
  `.cancel`, `.revert` and `.history` (all `afina_manage`, the history included). The connection settings form and the
  mapping forms show a preview of what changes and who is affected before they save, and can plan the change for a
  business day in a named time zone; a change can be taken back from the history as a new version. A hidden value is
  never shown, kept or carried from step to step. The write tools take `confirm` and an optional `reason` (none is
  recorded when the owner skips it). The connection form's secrets now have a form of their own. See
  [Versions of accounting settings](docs/settings-history.md#the-manager-and-agent-tools).
- Added: the rules for who issues invoices are versioned (settings kind `document_issuers`). An order is decided by the
  rules in force when it was placed, one that waited for a decision by the rules of now, and keeps the version with its
  service (`IssuerAssignment::$rulesRevision`, `IssuerDecision::$rulesRevision`). The Invoicing tab previews a change with
  what it affects, plans it for a business date in a named time zone, lists and withdraws planned changes, lists every
  version and takes one back as a new version; *Check an order* names the version that decided it. Orders placed after a
  plan that could not be applied wait with `ISSUER_RULES_PLAN_OPEN`. Rules stored before keep their meaning; their first
  version is recorded when they are next read. Upgrade note: run the migrations (two new columns). See
  [Preview, plan and take back](docs/document-issuers.md#preview-plan-and-take-back).
- Added: provider settlements. A payment package can report with `Settlement\SettlementSource` what moved its account at the
  provider: charges, refunds, fees, chargebacks, reserves, conversions and payouts. aFina records each movement once, keeps
  every correction, and checks per balance and currency that the opening balance and the movements make the closing one, to
  the cent. Unknown fees are never zero. What does not fit, is missing or was read in part waits in the Reviews tab
  (*Settlements of payment providers*). Nothing becomes a payment or an event. No package reports settlements yet. See
  [Provider settlements](docs/settlements.md).
  Upgrade note: run the migrations (five new tables).
- Added: what happens to a document [after it was issued](docs/legal-documents.md#after-issue). A package that reads its
  documents again can record with `DocumentRegistry::observe()` that one was edited, voided, deleted, given another file or
  followed by another document in its service, with source, time and evidence. The issued record and its files stay as issued, no
  event is published and nothing issues a new document. The Documents tab shows the observations, filters by *Changed after
  issue*, and says when aFina holds no original file or a stored file is missing on the disk. `afina.document.list` gives them too, without persons and reasons.
  Optional: packages that do not call it work as before. Upgrade note: run the migrations (one new table).
- Added: decisions of packages on [differences to the accounting system](docs/reconciliation.md#decisions-of-a-package). A
  reconciliation source that implements `OffersDecisions` adds its own actions, links, a deadline and what follows to each
  review. An action is a note, an agreement, or a decision its own export may write for; taking one writes nothing. An
  action may need one more permission, such as `afina_refund`. A page compares both sides with the agreed pair, line by
  line, with the history; personal values are read on request for managers with `afina_documents_view`.
  A difference is accepted only after both sides were read again and are as shown. The id of such a review changes with
  its entity, so a page opened before, and a form sent twice, are refused. Sources without the interface need no change.
- Added: `PaymentQueries::onItsWay()` tells a package that is about to take other money for an order (a gift card) what is
  already coming: payments the customer submitted and captures the shop's ledger does not show yet, with their ids and
  sum. It locks the order's money until the caller's transaction ends, and everything that records a submitted or
  captured payment takes the same lock, so neither can miss the other. What aFina cannot tell is unknown, never zero. See
  [Money of an order on its way](docs/finance.md#money-of-an-order-on-its-way). Upgrade note: run the migrations (one new
  table). A shop adapter other than sCommerce registers `Commerce\CaptureRecordsInterface`, otherwise it stays unknown
  which captures its shop has recorded.
- Fixed: on MySQL, attaching a reference again with the same metadata raised its revision, because MySQL returns the keys
  of a JSON object in its own order. Only metadata that differs does now, on every database.
- Fixed: the conditions of an invoicing rule are read in one order on every database. On MySQL a rule saved again without
  a change could count as a changed one. When an order lacks several values a rule asks for, the one named first is now
  the first in the order of the form, not of the configuration file.
- Fixed: on MySQL a reconciliation run read an entity again when its last check was in the same millisecond.
- Added: [setup checks](docs/setup-checks.md). The new Setup tab shows per connection and environment what is missing for
  the accounting work: expired or missing permissions, invoices no service or more than one may issue, mappings without a value,
  refunds that are not recorded, runs that stopped and decisions nobody has taken. Each finding says what it affects,
  whether that goes on, who can settle it and the next step. Passed, needs attention, blocked, unknown and not
  applicable are kept apart; a check that fails or is out of date is unknown. The checks run after a change, on
  schedule (`afina:setup:check`) and on request, call no service and stop no sale, payment or delivery. Packages describe
  their setup with `Setup\SetupChecks::describe()`; until they do, those answers are unknown.
  Upgrade note: run the migrations (one new table), then test each connection once: earlier tests do not say which
  settings they used, so these connections are unknown until then.
- Added: [service periods](docs/service-periods.md). An order line, a document and the paid invoice of a subscription can say
  for which time a service is sold: ids of the subscription, billing period and interval, start and end as stated, time
  zone, the part of the amount and how it was prorated (`ServicePeriods\ServicePeriod`). Unknown dates stay unknown and
  are never taken from the invoice or the payment. Upgrades, cancellations and credits are entries against the original
  period, which is not rewritten. `ServicePeriods\ServicePeriodRegistry` keeps each of them once, with or without a shop,
  `ServicePeriods\ServicePeriodSupport` lets a connector name what it cannot pass on, and
  `afina:service-periods:export` writes them as CSV for the accountant. The *Documents* tab shows those of a document. aFina
  spreads no amount and makes no recognition entry. Optional: payloads, fingerprints and content hashes without them do
  not change. `SubscriptionInvoicePaid` has the new optional member `service_periods`.
  Upgrade note: run the migrations (one new table, one new column of `afina_documents`).
- Added: [guidance by country and registration](docs/guidance.md) beside settings. A package can put a provision,
  what the software does and a made-up example beside a setting, in versions with first and last day, sources, limits, a question for
  the accountant and the day to read the sources again. aFina ships the dates of invoices and corrections for VAT payers
  in Slovakia (with the changes of 1 January 2027 and 1 July 2030) and in the Czech Republic. No accountant or tax
  adviser has reviewed these texts, and the manager says so next to them. The owner states the registrations in
  `guidance.registrations`; nothing is concluded from a language, a currency or a country alone. A case that is not
  covered, overlaps, is out of its days or overdue is explained and goes to the accountant. Old versions stay available by
  `id@version`. Reading guidance changes no setting and calls no service. The declaration `afina` (revision 2) lists the
  provisions as requirements. For packages: `SettingHelp` takes `topics`, and `Guidance\GuidanceLibrary` their records.
- Added: `RecurringPayments::checkout()` takes the payer's address as an optional last argument and hands it to the provider
  (`SubscriptionCheckoutRequest::$billingAddress`), for example to prefill the page. While every order needs an address, an
  incomplete one is refused with `AddressRequiredException` before anything is sent. The address is not stored with the
  operation, its metadata or any event. Without the argument everything works as before.
- Added: `DocumentRegistry::noLongerApplies()` for a package that set a document deadline which does not apply any more,
  for example because the invoice was cancelled or handed over another way. The deadline leaves the watch with the
  package's reason code and evidence; it counts neither as met nor as waived, and the Documents tab shows it as *No longer
  applies*. Upgrade note: run the migrations (two new columns).
- Fixed: with the sCommerce after 1.4.2 `payButton()` is empty for another method than the one saved in the order. Its pay
  link refuses such a form (409), so the button could not work. With 1.4.2 every button shows as before. See
  [Paying with another method later](docs/scommerce-adapter.md).
- Added: `PaymentQueries::forOrder()` tells the stage of a pending payment. `PaymentRecord::$pendingStage` is `processing`
  when the customer has paid and the money is on its way, and `awaiting_customer` when only the payment page was opened.
- Documentation: how a background job of a package waits for an order without a chosen invoicing service, or runs again
  after a reassignment: [Background jobs](docs/integration/document-issuer.md#background-jobs).
- Fixed: a delivery that waits for who issues the documents of an order runs as soon as the first claim stores it, for
  example a refund that came before any service claimed the order. Until now only a later change woke it, so it waited
  for its safety recheck. The delivery that made the claim is not woken by it.
- Added: versions of accounting settings. Every change of a connection's public settings or of a mapping is kept with its
  actor, reason, time and difference, without secrets. Changes from configuration files and writes past aFina are recorded
  as such. Packages can preview a set of changes with what it affects, apply it all or not at all, plan it for a business
  date in a named time zone, take it back as a new version, and keep the version each transaction started with
  (`SettingChanges`, `SettingUses`). Packages add settings of their own with `SettingKinds`. A previewed change wakes and
  retries nothing; the connection and mapping forms work as before. New command `afina:settings:activate`, run every
  minute by the CMS scheduler; a plan that could not be applied appears under *Reviews*. While a fault keeps a due plan
  from being applied, `afina:deliver` hands out nothing, for 15 minutes at most. Run the migrations after updating. See [Versions of accounting settings](docs/settings-history.md).
- Added: [help beside settings](docs/settings-help.md). A connection field, a mapping domain or a question of a package may
  explain what it decides, what each choice does, what to ask an adviser and what a later change does, with worked
  examples for prices with and without tax, invoice dates, refunds and payment accounts. The manager shows it closed
  under the field, for mouse, touch and keyboard, without a script; opening it changes nothing. The amounts and rates
  are made up and say so; they are split and rounded as sCommerce does for prices with tax. Every setting now has a stable id such as
  `connection:dolibarr.invoice_on`. Packages without help work as before.
- Added: every order needs the payer's address: the country as an ISO 3166-1 code, the street, the city and, where the
  country has one, the postal code, also when nothing is shipped. The sCommerce checkout asks for it at each field, a quick order
  without it in the profile is sent to the regular checkout, and the check is repeated before a new payment and before the
  first document, for orders of every source. Money received is always recorded, and an order placed by the manager, an
  import or another package is never refused: it waits in the Reviews tab (*Address of an order*) for a person who writes
  the address. A country stored as a name or as the number of the Evolution user profile becomes a code when exactly one
  country matches; nothing is guessed. For digital goods `electronic_delivery.country` is the payer's. See
  [The address every order needs](docs/scommerce-adapter.md#the-address-every-order-needs) and
  [Legal basis](docs/legal-basis.md).
  Upgrade note: run the migrations (two new tables). On a new installation the rule is on at once. On a site that already
  runs, orders are taken as before and the Reviews tab shows what the newest ones lack: make sure your checkout asks for
  country, street, city and postal code, then switch the rule on there or with `afina:orders:address-rule --on`. It comes on by
  itself when you set live `document_issuers.rules` or connect a service that issues documents after the update, and it
  cannot be switched off. Whether the rule is on or not, an order without a known country gets no document, also with one
  invoicing package, and `country` and `delivery_country` in the rules must be ISO codes (`GB`, not `UK`).
  For packages: pass `PaymentInitiation::$billingAddress` for orders of a source without an order provider, and expect
  `AddressRequiredException` (`AFINA_ADDRESS_REQUIRED`) from `PaymentInitiator::initiate()`.
- Added: accounting periods. With `Periods\PeriodRegistry` a connector can report which periods of a ledger are open, locked
  or unknown and check each posting against them. Issue, supply, tax, payment, posting and correction dates are kept
  apart, each as a local calendar day with time zone and source; a missing one stays missing and none is ever replaced by
  today. A posting into a locked period, or one the accounting system refuses after the check, waits in the new review
  source *Accounting periods* with its deadlines. A person posts it on the original day once the period is open, chooses a
  later day where the connector permits it, or links the accountant's own entry, with evidence. aFina never opens a period, and a
  retry makes one entry. Setting: `periods.open_valid_minutes` (60). Optional: documents, events and hashes do not change,
  and connectors that do not call it work as before. Upgrade note: run the migrations (five new tables).
- Added: a versioned [notice about the limits of guidance](docs/professional-advice.md): a short summary and the full text,
  shown on the connections, mappings and reviews tabs without a dialog or a network call, and `Support\AdviceNotice` for
  connectors. Reading it changes no setting.
- Added: a package can tell the event that cancelled an order from a later edit of a cancelled order.
  `Commerce\OrderStatusHistoryInterface::change($event)` gives the order status before and after the event's change and
  its time in UTC, and `lastEntered()` the order's last change into a list of statuses. Unknown is `null`. Events do not
  change. Run the migrations after updating: one adds an index and the column `recorded_at` (the time in UTC) to
  `afina_source_journal`, which can take a moment on a large table. On PostgreSQL writes to the table wait while the
  index is built. Until it has run, order changes are not recorded; the scan catches up afterwards. See
  [What an event did to the order status](docs/integration/accounting-erp.md#what-an-event-did-to-the-order-status).
- Added: a [wording guide](docs/wording.md) for text that shop owners read, and `Support\WordingCheck`, which finds
  unsupported legal and tax claims in a package's published files or in a generated page, email or export. Packages can
  run it in their own suite, or with `php tests/wording.php <path>`.
- Changed: texts about retention, personal data and gift cards name the setting or the question for an adviser instead of
  stating a legal result.
- Added: tax components. An order line, order totals and document totals can list every tax by itself with category,
  jurisdiction, basis, rate, amount, direction (added or withheld), inclusion in the price, exemption and source code
  (`Tax\TaxComponent`). An unknown fact stays unknown and is never zero. Equal zero rates with different treatments are
  never merged, nor are taxes that the source did not fully identify. `Tax\TaxTotals` keeps net, taxes, gross, withheld
  and payable apart, `Tax\TaxMath` rounds and allocates by line or document in minor units, and `Tax\TaxSupport` lets a
  connector name each tax it cannot pass on with the manual route. The *Documents* tab shows the components. Optional: payloads, fingerprints and content hashes
  of orders and documents without them do not change, and connectors that do not read them work as before. No migration.
- Added: exchange-rate evidence. Packages can record with `Fx\FxRegistry` how an invoice, its VAT, a payment, a payout or
  a correction was valued in another currency: the rate as quoted (pair, direction, exact decimal, source, date), the
  original amount, fees, rounding and net. `Fx\FxQueries::difference()` tells the realized difference apart from fees,
  also for partial payments, and names an amount to post only when the connector posts it and not the accounting system.
  Missing rates, contradicting reports and unexplained differences open reviews of the new source *Exchange rates*;
  nothing recorded is overwritten. Settings: `fx.tolerance_minor` (1), `fx.max_drift_percent` (15). Documents and their
  exchange rates, events and hashes do not change, and connectors that do not call it work as before.
  Upgrade note: run the migrations (three new tables). `brick/math`, which the CMS core already installs, is now a direct
  requirement.
- Added: accounting capabilities. A package can declare with `Capabilities\CapabilityRegistry` what it does for
  invoices, refunds, payments, taxes and other records, per transaction type, jurisdiction, kind of legal entity and
  API edition: automated, assisted, external only, unsupported or unverified. A claim needs a source and a
  reproducible test. The answer for a connection takes its status, settings and permissions into account, and
  everything unknown is unverified. What a law asks for is kept apart. aFina's own lines are in [Accounting
  capabilities](docs/accounting-capabilities.md). Optional: packages without a declaration work as before and show as
  unverified. No migration, no new settings.
- Added: an order with nothing to ship gets the delivery method *Electronically* (code `electronic`) instead of an empty
  one, with the reason on each electronic line: `gift_card`, `subscription` or `digital`. Products of the type Virtual
  are electronic; a Service is not, unless `scommerce.electronic_services` is on. Packages declare their lines with
  `Commerce\ElectronicReasons`, templates print the text with `SCommerce\ElectronicDelivery`, and snapshots carry
  `electronic_delivery` and `OrderLine::$electronicReason`. Older orders are read by the same rule without a write, a new
  event or a changed fingerprint. Switch it off with `scommerce.electronic_delivery` = `off`. sCommerce needs no change.
  See [Electronic delivery](docs/scommerce-adapter.md#electronic-delivery).
- Added: one service issues the invoices of an order. Packages that issue documents register a `DocumentIssuer` in
  `IssuerRegistry` and ask `DocumentIssuers::claim()` before the first write to their service; aFina gives each order to
  one of them, by `document_issuers.rules` (the buyer's country, delivery country, business or consumer, currency, domain),
  and keeps the decision. The delivery country of an order where nothing is shipped is the payer's country; without one
  the order waits for a person. With one such package no rules are needed. With several and no rules, no
  invoice is issued for a new order until the rules or an operator say who does: one item per order in the Reviews tab.
  Orders that already have a document stay with the service that issued it; an order with documents of two services is
  shown as a conflict and nothing is cancelled. New commands: `afina:documents:issuers` (scheduled every minute) checks
  the rules, `afina:documents:issuer` shows or changes the service of one order. See
  [One invoicing service per order](docs/document-issuers.md) and, for packages,
  [Issuing documents for orders](docs/integration/document-issuer.md). Packages can read where an operation stands with
  the new `OperationQueries::states()`.
  Upgrade note: run the migrations (three new, empty tables). It takes effect for a package from the version that
  registers itself; update all invoicing packages of a shop together, and set the rules before that when there are several.
- Added: a legal duty to issue goes before `document_issuers.rules`. A package answers `IssuerAnswer::required()` when its
  service has to issue for the order by law and gets it whatever the rules say; after `IssuerAnswer::mayBeRequired()`, or
  when two services have to issue, the order waits for a person, also in a shop with one service and no rules. The
  reason is kept with the decision and shown in the review, the preview and `afina:documents:issuer`. aFina itself knows
  no duty of any country. `DocumentIssuer::accepts()` is now asked of every connected service while an order is undecided.
- Added: reconciliation for connectors. A package that exports to a service can register a read-only
  `Reconciliation\ReconciliationSource`; aFina then compares both sides of each linked entity with the pair they last
  agreed on and tells unchanged, converged, changed here, changed there, conflicting, missing and unknown apart, with
  status and balance kept apart from the content. What could not be read is unknown, and only evidence makes something
  deleted. Differences wait in the new review source *Differences to the accounting system*; accepting one holds for
  exactly that pair, and a later change asks again. Polling resumes after a crash, one entity can be read again on
  request, and a reading that an export overtook is dropped. aFina only reads and records here, it never writes to a
  service. Personal texts are stored as keyed fingerprints, and erasing a subject deletes its own records. Optional:
  connectors that do not use it work as before, and no event, payload or hash changes. See
  [Reconciliation](docs/reconciliation.md). Upgrade note: run the migrations (six new, empty tables).
- Added: the **Invoicing** tab in the manager. It shows the services that issue invoices and the rules of live and test
  orders, and lets a manager with `afina_manage` add, change, move and delete them. Rules saved there replace those of
  the config file for that environment; until then the config file counts, and one button copies its rules. A wrong rule
  is refused, and a change that leaves buyers without a rule, makes orders wait that lack a value, makes a rule useless, makes an address required with every order, or is too large to check for this, is
  saved only after a confirmation.
  Every change keeps who, when, why and the rules before, and the waiting orders are decided again at once. *Check an
  order* says who issues for an order and why, without changing anything. The tab and the overview warn while several
  services have no usable rules.
  Upgrade note: run the migrations (two new tables, two new columns).
- Changed: an order is taken from a service that has to issue for it by law only after a confirmation
  (`--against-duty` in `afina:documents:issuer`, `$againstDuty` in `DocumentIssuers::assign()`), in the manager below the
  stored reason. That reason is kept in the order's history.
- Added: the rule condition `billing_country`, the payer's country without the fallback to the delivery country that
  `country` has.
- Fixed: with the sCommerce after 1.4.2 the order page offered no *Refund* for payments through aFina. That sCommerce
  looks the payment method up by the ledger row, not by the order, and asks it what refunds still hold. aFina now
  records the method with each payment, answers that question, and leaves the request key and the reason in the refund
  row, so a form sent again answers *succeeded*. `afina:scommerce:scan` adds the method to payments recorded before,
  200 rows a run. sCommerce 1.4.2 works as before. See [sCommerce adapter](docs/scommerce-adapter.md).
- Fixed: *How was it paid?* offered to record money for a cancelled, returned or deleted order, which the sCommerce after
  1.4.2 no longer does. It now takes the amount that sCommerce would collect.
- Added: indexes for the lists, counters and last-task lookups of packages: `afina_operations_list` (`connection_id`,
  `scope`, `created_at`, `id`), `afina_jobs_last` (`job_type`, `deduplication_key`, `created_at`, `updated_at`) and
  `afina_deliveries_consumer_status` (`consumer_id`, `status`). The newest operations of a connection and the last task
  of a type no longer read and sort the whole history. No data changes, and the migration can be rolled back.
  Upgrade note: the migration builds three indexes, which can take a moment, up to minutes on tables with millions of
  rows. On PostgreSQL writes to a table wait while its index is built; run it at a quiet time on a busy site.
- Fixed: a long error code such as `ORDER_HAS_NO_CUSTOMER_EMAIL_ADDRESS` at the head of a delivery's error showed as
  asterisks. It stays readable when the package also named it as the code of `DeliveryOutcome::permanent()` or `park()`;
  everything else is masked as before, also text that only looks like a code. Such a code is now also stored as the delivery's
  error code, so deliveries can be filtered and retried by it. Errors stored before the update keep their asterisks until
  the delivery runs again.
- Fixed: the label, warning or help of a review action showed as asterisks when its translation key had a word of 32 or
  more characters, because the key was masked like a token before it was translated. Plain text is masked as before.
- Added: refunds made in the provider's dashboard whose notification was lost are found. `afina:finance:recover` asks a
  payment provider with the new optional `ReportsRefunds` (`refundsOf()`) about captured payments for 30 days after the
  capture and records each refund once, also when its notification arrives later. Settings: `finance.refund_scan_days`,
  `finance.refund_scan_first_hours`, `finance.refund_scan_max_days`. Run the migrations after updating.
- Added: a payment fee has a direction. A provider package reports a fee the provider gave back, e.g. on a refund, as
  `new PaymentFee($money, direction: PaymentFee::RETURNED)`; the event's `fees` item then has `direction: returned`. A
  charged fee has no `direction`, so existing events and hashes do not change and the payment contract stays version 1.
  An older aFina refuses the new member, so a package that reports returned fees must require this release.
- Changed: `PaymentFact::feesIn()` is the net cost, charged minus returned, and can be negative; the new
  `chargedFeesIn()` and `returnedFeesIn()` give the two sums. The result is the same for events without returned fees.
- Added: the manifest limit `poll_max_minutes` (whole minutes, 1 or more). A provider that drops an unprocessed payment itself
  caps the pause between status lookups of its pending payments: the pause is the smaller of `finance.recover_max_minutes`
  and this limit.
- Added: review actions can ask for input fields. `ReviewAction` takes `inputs` (`ReviewActionInput`: `text`, `enum`, `date`,
  `bool`), a source that implements the new `ResolvesWithActionInputs` receives the checked values in
  `resolveWithInputs()`, the Reviews tab draws the fields and `afina.review.act` takes an `inputs` object. A source without
  the interface does not show such actions.

- Changed: the agent tools have new names, without aliases: a singular resource, then the verb. Every list ends in `.list`,
  every single read in `.get`.

  | Before | Now |
  |---|---|
  | `afina.connections`, `afina.connection.choices` | `afina.connection.list`, `afina.connection.list_choices` |
  | `afina.consumers` | `afina.consumer.list` |
  | `afina.deliveries`, `afina.delivery.show` | `afina.delivery.list`, `afina.delivery.get` |
  | `afina.documents`, `afina.mappings`, `afina.operations` | `afina.document.list`, `afina.mapping.list`, `afina.operation.list` |
  | `afina.payments`, `afina.refund_requests`, `afina.reviews` | `afina.payment.list`, `afina.refund_request.list`, `afina.review.list` |
  | `afina.scommerce.payment_methods` | `afina.scommerce.payment_method.list` |
  | `afina.scommerce.backfill`, `afina.scommerce.backfill_status` | `afina.scommerce.backfill.run`, `afina.scommerce.backfill.get` |
  | `afina.subject.review`, `afina.subject.review.row` | `afina.subject.review.list`, `afina.subject.review.get` |
  | `afina.delivery.redeliver`, `afina.delivery.retry_now` | `afina.delivery.retry` |
  | `afina.deliveries.retry` | `afina.delivery.retry_by_code` |
  | `afina.deliveries.wake`, `afina.deliveries.wake_parked` | `afina.delivery.wake` |

- Changed: five overlapping agent tools that run deliveries again are three. `afina.delivery.retry` takes one delivery,
  waiting, dead or ignored; a repeat answers `changed: false` where `redeliver` answered a conflict, and the audit trail
  records `retry_now`. `afina.delivery.wake` takes a `subject`, or a `consumer` alone for its parked ones. The manager module
  and the console commands are unchanged.
- Added: *How was it paid?* on sCommerce's order page. A manager records money received by another method than the
  customer chose, such as cash or a cheque for an order to be paid by transfer, and the connectors get that method. The
  list has the shop's methods and `scommerce.manual_methods`; map new codes such as `cheque` in your connectors.
- Added: payments sCommerce takes without aFina (an order marked paid, "Record payment", a settlement on a status, its
  own gateways) now make a `PaymentCaptured` with the method key of sCommerce, so accounting and ERP connectors get
  orders paid in cash or by transfer too. Payments from before the update are not sent. After updating run
  `php artisan afina:scommerce:scan` once and map the methods you use in your connectors; `scommerce.shop_payments`
  switches it off.
- Added: a package may link the manager into its service's web app through the new optional
  `LinkingConnectionSource` (`connectionLinks()`, `documentLinks()`). The Connections tab shows the links of a connection and
  the Documents tab those of a document, in a new browser tab. Only `https://` addresses without credentials are shown; a
  source that fails shows none. The agent tools and the console do not return them.
- Added: a field bound after connect may take its values from the provider (`ConnectionField` `choicesAfterConnect`,
  `ChoicesProvidingConnectionSource::fieldChoices()`). The connection form shows them as a select once connected, or the
  reason when the provider fails; a changed value must be listed, a provider that cannot be asked refuses it, and config
  sync never asks. `afina:connection:choices` and the `afina.connection.choices` tool list the values read only.
- Added: an OAuth profile may let the provider's redirect back pick the token endpoint among listed hosts
  (`OAuthProfile::$tokenEndpoint`, `OAuthEndpointChoice`), as Zoho names the accounts server of the owner's data
  centre in `accounts-server`. Only `https://` and a listed host is accepted, else the callback ends as
  `token_endpoint_refused` before the code is sent. The chosen token URL is stored with the grant (`oauth_token_url`)
  and used for every refresh and the revocation. A package learns it before the grant is stored through the new
  optional `TokenEndpointVetoingConnectionSource::acceptGrantFrom()` and may refuse the grant there. The source declares
  its choices without a connection through the new `TokenEndpointDeclaringConnectionSource::tokenEndpointChoices()`,
  so the public callback page passes their parameter on; a profile whose parameter its source does not declare refuses
  to start the connect as `configuration` (logged). While a source fails to declare its choices, the page refuses
  (503, logged) a redirect back with any parameter besides the standard ones. Profiles without the choice work as before.
- Added: a package may check a new OAuth grant against the service before it is stored, through the new optional
  `GrantVerifyingConnectionSource::verifyGrant()`, run after the code exchange and outside the connection's lock. A
  refused grant (or one whose check throws) is revoked at its endpoint, nothing is stored, and the callback ends as
  `grant_refused` with the redacted reason: a reconnect whose login cannot reach what the connection is bound to keeps
  the working grant. When the connection's account key, environment or settings change during that check, the grant
  is revoked too and the callback ends as `connection_changed`.
- Added: the add form marks fields as required or optional, insists on required secrets, starts with the package's
  defaults and an empty required choice, and disables what is known only once the connection exists (`afterCreate`, such
  as a webhook's signing secret). It shows the redirect URI of a provider connected with OAuth. The console and the
  agent tools may still leave secrets for later.
- Added: connector and payment provider manifests may declare `pattern`, `after_create` and `default` per field;
  `ConnectorManifest` takes `accountPattern` and `accountHelp`, and a connector class may check its settings before they
  are stored (`validateSettings()`). Before, only connection sources could, so these forms accepted anything.
- Added: `accountField` (connection schemas and `ProviderManifest`) names the setting that is the account itself: it
  becomes the account key, is asked once and stays fixed.
- Changed: a payment provider's own `environment` setting is no longer asked for next to the connection's environment:
  it is filled in from it, and a different one is refused.
- Changed: a failed check of a connector shows what its steps mean, not only their codes.
- Fixed: a setting that is on by default, such as Dolibarr's TLS certificate check, was shown and saved as off.
- Changed: Overview no longer lists "Hosted transport: No". The optional transport is shown only while one is enabled,
  as "Events are also sent to an external service"; `afina.health` still reports `remote_transport`.
- Fixed: a connect no longer ends on the module page without the manager around it. The provider opens in a window of
  its own, which closes when done while the connection's card in the manager shows the outcome; if it cannot close, it
  shows the outcome and a link back into the manager.
- Fixed: Connect with OAuth opens the provider outside the manager's frame. The manager shows the module in a frame, where a
  provider such as Zoho refuses to be displayed, so the button led to an empty frame.
- Fixed: Connect with OAuth ended in "Request blocked" on a site with the manager's referer check
  (`validate_referer`, Evolution CMS 3.6): the provider sent the browser back to the module's `oauth/callback` with its
  own Referer (Zoho: `accounts.zoho.eu`), which the manager refuses, so the connection stayed not connected. The
  redirect URI is now the public `afina/oauth/callback` under the site URL: a page without a Referer (meta tag, since a
  server may override the header) that passes the standard OAuth parameters and those registered sources declare
  (nothing else, and a page with one of them sent as an array is refused) on to the module route, which checks the
  manager's session and the state as before. A connect started with the module route still finishes, a client from
  dynamic registration is registered again on the next connect, and `aCloudflare.CollectBypass` lists the path.
  `oauth.callback_url` still overrides the default; the page returns the browser to the manager host the connect
  was started from, even when that URL is on another host.
- Upgrade note: for a provider whose OAuth app you registered by hand (client id and secret entered on the
  connection), add the new redirect URI shown on the connection's card to that app before you connect again; the card
  says so when the app was last connected with another one.
- Added: a provider may declare the form of its account keys (`ConnectionSchema` `accountPattern`, described by
  `accountHelp`) and of a string setting or secret (`ConnectionField` `pattern`). Create, config sync and
  `bindAccountKey()` refuse a value out of that form as `invalid` (the provisional key of a deferred account
  excepted), and the Add connection form gives the pattern to the browser and shows the help, so a key such as
  `Zoho Books` for a provider that takes `zoho-books` is caught before it is saved.
- Changed: a form opened from a table row (Retry now, Retry, Close without delivery, the refund decisions) gives its
  Reason field the full width of the cell and puts its button on a line of its own.
- Fixed: the Payments tab failed with "Unknown column 'q.status' in 'order clause'" on a site with a table prefix
  (Evolution CMS: `evo_`), and so did the Deliveries error-text filter (`d.last_error`): raw SQL named the table alias
  without the prefix the query builder gives it. `afinaWithTablePrefix()` runs a test with a prefix.
- Changed: the module's menu icon is the Tabler `cash-banknote-code` where the installed blade-tabler-icons has it
  (3.54+), else `cash-banknote`, else Font Awesome `fa-money-bill`; it was `fa-exchange-alt`, which the 3.6 manager does
  not draw. The SVG is checked on disk because `svg()` throws on a name the installed set lacks.
- Fixed: Add connection lists a provider whose name is a plain word (Stripe) by that name, not by its id (`stripe`):
  only a name with `::`, `.` or `_` is read as a translation key.
- Fixed: `php artisan migrate` creates `core/custom/afina.secret` with a fresh key (mode 0600 where the system has
  file modes) when neither `AFINA_SECRET` nor the key file is set and no encrypted values are stored; it never
  overwrites or prints a key. `php artisan afina:secret:create` does the same where the migration could not. Without a
  key, or with a key file the cron user cannot read, `afina:finance-receipts` and `afina:finance:recover` skip their
  scheduled run with one line instead of failing every minute with "No encryption key is configured"; a malformed key
  still fails. `afina.health` and the Overview tab report the key's state (`secret`: `env`, `file`, `missing`,
  `unreadable` or `invalid`), never the key. Packages name columns they encrypt in `Security\EncryptedColumns`.
- Fixed: jobs of a type without a registered handler (a switched-off package) no longer spend attempts or go dead;
  they wait and run once the handler is back. Health and the Manager overview show them as `jobs_unhandled`.
- Fixed: with `webhooks.store_body`, a verified webhook whose body is not valid UTF-8 no longer fails the receipt insert
  on PostgreSQL and MySQL (and so the provider's endless retries). The receipt is recorded without a stored body
  (hash and size as usual) and the event is accepted; the inline processor still gets the raw bytes, while a queued
  job finds no body and ends `failed` (`body_unavailable`). The body is not base64-encoded: no new column, lower risk.
- Docs: the README shows the drawn architecture diagram (SVG); its Mermaid version moved to
  `docs/architecture.md`.
- Changed: a pending payment status lookup (`ReportsPaymentStatus`) now applies `APPROVED` from a provider with
  `CapturesApproval`, queueing one capture, so an approval whose notification was lost is still captured before the
  provider reverses it. A lookup repeating the approval leaves a queued capture and its backoff as they are. A lookup
  also applies `CAPTURE_REVERSED` naming its capture for a partially captured payment.
- Added: operator cancel of a pending payment. Optional `Finance\Contracts\CancelsPayment` (`cancelPayment()`,
  answers `PaymentCancelResult::canceled()`, `alreadyFinal()` or `unknown()`) lets a provider close a payment still
  open; `Finance\Payments\PaymentCancels` calls it once per payment through the `OperationRunner` (financial write,
  recovery through `ReportsPaymentStatus`), only on an operator's request (Payments tab or MCP `afina.payment.cancel`,
  `afina_manage`, reason and confirm required, audited; columns `afina_payments.cancel_requested_at`,
  `cancel_requested_by`, `cancel_reason`). Refused while an approval capture is queued or in flight; a queued
  capture in turn waits until a sent cancel is settled (`PaymentCancels::settleSent()`): a status lookup proving the
  payment open and `APPROVED` 15 minutes after the dispatch ends the cancel as not effective, and a provider without
  a lookup flags the payment `capture_error = cancel_unresolved` for an operator. Kernel contract
  `Payments\PaymentCancellations`. `MockPaymentProvider` implements it.
- Fixed: connection settings are compared without regard to the key order of nested objects, so a database that
  reorders stored JSON keys (MySQL) no longer makes a repeated config sync or an unchanged manager form save look like
  a change and raise the config revision.
- Fixed: a wake that finds a matching delivery running is no longer lost. `Parking::wake()`, `DeliveryOperations::wake()`
  and `wakeParked()` mark it (column `afina_deliveries.wake_pending_at`, cleared at each claim and by any outcome), and a
  park returned under that lease is due at once instead of at its safety recheck. Operator and kernel wakes record
  the marked deliveries as a `wake_deferred` action.
- Fixed: a `Parking::wake()` of a subject that a running delivery parks on only later in that run, such as a review
  item it opened and an operator closed, is no longer left to the safety recheck; nor is a `DeliveryOperations::wake()`
  by subject. Non-event wakes leave a signal
  (table `afina_wake_signals`, counter `wake_signals` in `afina_sequences`), and a park under a lease claimed before
  the signal is due at once. The worker deletes signals older than its lease plus a day. In a transaction that both
  publishes and wakes, publish first.
  the marked deliveries as a `wake_deferred` action. A first park on a subject the running delivery is not yet
  indexed on still relies on the recheck or `$wakeAt`.
- Added: review actions. Optional `Review\ResolvesWithAction` (`find`, `resolveWith`) and optional `ReviewItem`
  arguments `actions` (`Review\ReviewAction`: key, label, confirm warning) and `closableBy` (`any` or
  `actions_only`). The Reviews tab shows each action as a button (route `reviews/act`), MCP gets the destructive
  `afina.review.act` (`afina_manage`), and the digest counts reviews waiting for a decision. aFina refuses an action
  the review does not offer and Resolve or Dismiss of an `actions_only` review without calling the source. Sources
  without the interface work as before.
- Changed: `afina.review.act` takes `reason` as optional, so an agent can skip it when the owner says so instead of
  inventing text; the source then gets an empty reason. `confirm=true` stays required, and the manager screen still
  requires a reason.
- Added: setting `reviews.confirm_all_actions` (default `true`, today's behaviour). Set to `false`, the manager asks
  for a confirmation only on review actions the source flagged (a `confirm` warning, or `confirm: true`; new
  `ReviewAction::$needsConfirm`, also in `toArray()` as `needs_confirm`) and the server refuses a flagged action posted
  without it. The reason, Resolve, Dismiss and `afina.review.act` (explicit `confirm=true`) are unchanged.
- Fixed: a cancelled remote history delivery that a later history decision queues again starts with a fresh wait
  budget (`waits`, `first_wait_at` and the park columns are reset), like an operator redelivery.
- Fixed: `afina:deliver` claims a batch consumer's deliveries only when their batch is sent, so a slow single
  delivery of another consumer in the same round no longer lets a claimed batch run past its lease.
- Fixed: the synchronous connector webhook handoff claims a receipt (`received`/`failed` -> new state `processing`)
  before running the processor, so concurrent deliveries of one event are processed once; the other is answered 503 and
  comes back later. `WebhookReceipts::mark()` only moves a receipt from an expected prior state, so a late `failed` no
  longer overwrites `processed`. A claim older than `WebhookReceipts::CLAIM_LEASE_SECONDS` (600) counts as abandoned
  and a redelivery takes it over. The queued `WebhookJobHandler` claims the receipt the same way: one held by another
  run is retried after the lease, and an abandoned claim is reclaimed instead of being reported as done.
  Each claim carries a token (new column `afina_webhook_receipts.claim_token`) that settling the receipt requires, so an
  owner whose claim was taken over after the lease can no longer overwrite the new owner's outcome.
  A queued job that finds the receipt claimed waits for that claim's lease with the new `Jobs\JobOutcome::deferred()`,
  which spends no attempt, so its last attempt no longer goes `dead` while the claim is still live.
  Only a settled receipt ends such a job: one found back in `received`/`failed` after a lost claim or a takeover is run
  again, instead of the job reporting success over an unprocessed event.
  A redelivery also stores again the purged body of a receipt still `processing`, leaving its claim token and lease
  as they are, so the job that reclaims it later finds the body; an erased receipt's body is never restored.
- Changed: a connector webhook verifier crash (database outage, bug) is logged with the provider and exception class
  and answered 503 `verification_failed`, so the sender retries; only `Webhooks\MalformedWebhookException` answers 400
  `bad_request`.
- Fixed: `ConnectionManager::update()` saves the settings and the secrets in one transaction; a secrets revision
  conflict no longer leaves the new settings saved behind the reported failure.
- Added: `Connections\RevisionConflictException` (a `ConnectionException`), thrown by `ConnectionRepository` for a
  stale config or credentials revision; `ConnectionManager` no longer recognises conflicts by the message text.
- Fixed: the observe view now lists in `transport.redactions` every payload value it drops, also a malformed `status`, `amount_minor`, `currency`, `environment` or `backfill` and the unused keys of `money`.
- Changed: the minimiser masks an int or float on a masked path as a string (last 4 characters visible) instead of passing it through unmasked.
- Fixed: the minimiser's `mask` works on characters, not bytes, so a masked multibyte value (Cyrillic, emoji) is no longer cut mid-character and the delivery no longer fails on invalid UTF-8.
- Fixed: admin operations (agent tools and module) refuse a malformed `expected_revision` (anything but digits) on
  mapping save and delete instead of reading it as 0, and an unknown `lane` filter of the delivery list instead of
  showing the live lane. The count of dead deliveries on a saved mapping key no longer treats `%` and `_` in the key
  as wildcards (`sku_1` no longer matches `skuX1`).
- Changed: `MappingException`, `DeliveryException` and the new `InvalidOrderBackfillFilter` carry a typed `reason` /
  `field`; the admin operations classify failures by it, not by message text (messages unchanged). The Deliveries tab
  reads consumer ids with `Operations::consumerIds()` instead of the full per-consumer view. Removed
  `Operations::errorCode()` (unused) and `Manager\Tabs::PAGE_SIZE` (use `Operations::PAGE_LIMIT`).
- Added: Finance logs a warning with the exception class (never the payload) when a webhook receipt fails to process,
  a verified webhook cannot be stored (the 503 answer) or a refund recovery attempt fails, on `delivery.log_channel`.
- Fixed: recording a refund's status after the provider answered is retried on a database deadlock (3 attempts, as the
  journal write is) instead of failing the refund call with a raw database error.
- Fixed: a refund replayed with its idempotency key returns the same refund after the payment gained another capture,
  instead of being refused with `capture_required`; a capture named on the replay must still be the refund's own.
- Changed: erasure marks are keyed: HMAC-SHA256 of the identifier's SHA-256 digest under a new erasure pepper
  (`AFINA_ERASURE_PEPPER`, else `core/custom/afina-erasure.pepper`), so an erased email or id cannot be confirmed by
  guessing. A migration creates the pepper file when none is configured and converts existing marks in place (new
  column `afina_erasure_marks.keyed`); it fails, leaving them unchanged, when old marks exist and no pepper is
  available, or when a configured pepper is malformed; on a fresh install where no pepper can be created it only logs a
  warning, and erasing is refused until one is set. The pepper must be backed up with the database and never rotated; without it, erasing fails closed and
  so does checking marks, except that checks answer "not erased" while no pepper is configured at all and `afina_erasure_marks` is empty
  (a configured but unusable pepper always fails closed). `Erasures::hash()` and `Erasures::scopedHash()` are now instance methods; `Erasures` takes an
  optional `ErasurePepper`. Run the migration with web processes and workers on the new code, or in maintenance
  mode, not during a rolling deploy where old processes keep serving. See docs/privacy.md.
- Breaking: a `financial_write` connector operation (manifest or `OperationDescriptor`) must declare the money it
  moves, `'money' => 'refund'` or `'capture'`; `afina.operation.run` takes the agent permission from that kind instead
  of looking for "refund" or "capture" in the operation name or scope, and refuses money operations without one.
  An unknown kind, or a kind on a non-financial operation, is an invalid manifest.
- Breaking for MCP callers: `afina.operation.run` of a money operation needs `confirm: true`; without it the call is
  refused (`invalid`, `errors.confirm`) with a message that says which operation, scope and arguments would run.
  The message shows the arguments whole and verbatim as JSON; only values under secret-like key names (token, password,
  api_key, ...) are masked, so a free-text value that holds a secret is shown. Arguments over 1000 bytes of JSON are
  refused instead.
- Breaking for MCP callers: a money operation through `afina.operation.run` is a destructive call and needs eMCP's
  destructive permission (`security.enable_destructive_tools`, `mcp:destructive`); normal writes are unchanged.
- Fixed: the connection view sorts connector check details by key before keeping the first 20, so MySQL's reordered JSON keys show the same checks as SQLite and PostgreSQL.
- Fixed: `afina_events.correlation_id` and `afina_transactions.correlation_id` are `varchar(64)` (were `char(36)`), so a
  correlation id of up to 64 bytes fits and is not padded on PostgreSQL.
- Added: page through the rows to review (`needs_review`) of one location by primary key cursor:
  `afina:subject:review --location= --after= --limit=`, the admin operation `subjectReview` and the MCP tool
  `afina.subject.review`. The find, export and erase results gain a `next` cursor per location after their first
  page of 200.
- Added: an erasure stores every row it left for review in the new table `afina_erasure_review`, so they can be listed
  and decided later by erasure id (`--erasure=`), after the subject's refs are gone.
- Added: decisions on those rows: `keep` with a mandatory reason, or `erase`, which erases that row as the erasure
  erased its typed matches. Each decision is stored with actor, time and reason, and decided rows are no longer
  listed. Available as `afina:subject:review --keep=|--erase= --force`, the admin operation `subjectReviewDecide` and
  the MCP tools `afina.subject.review.keep` and `afina.subject.review.erase` (destructive gate and `confirm`).
  An erase needs the row's `version` (a hash of the whole row and the dependent rows its erase changes, from reading the row: `--show=`, the admin
  operation `subjectReviewRow` or `afina.subject.review.row`) and is refused when the row changed since it was read.
- Added: the migration copies the stored first-page review rows of erasures made before `afina_erasure_review` into it.
- Added: the opt-in MCP tool `afina.subject.review.row` returns one listed row's stored content so an assistant can
  decide it. It is personal data sent to the AI provider, follows the export rule (reason required) and is audited
  with location and row id. A row whose content it would cut (a string over 20,000 bytes) is marked `truncated`
  and has no version, and its MCP erase is refused: decide it in the console (`--show=` prints it whole).

- Added: subject find, export and erase list the rows that hold an id of the subject without a typed match as
  `needs_review` (location, primary key and a reason: `bare_local_id`, `short_external_id` or `not_json`; never the
  row content), at most 200 per location plus an overflow count. Those rows are never erased. The console commands
  print them, the admin and MCP subject tools return them, and an erasure keeps them in the new nullable JSON column
  `afina_erasures.needs_review` for an operator to check later.
- Fixed: a subject erasure or export no longer takes any stored JSON string equal to a short id of the subject
  (erasing customer 1 tombstoned other events holding "1"). Local ids now match in JSON only under their typed key
  (`"customer_id":"42"` at any depth and in any JSON layout, compared on the decoded value; an `evo_user` also as the
  `customer_id` of an order snapshot; an order also as the `order_local_id` of a payment allocation or document, as
  every `<x>_local_id` member of the event and document contracts; each key within the sibling `commerce_source` when
  the subject names its source) and through typed columns (event entity, source
  state, journal `aggregate_key` `type:id`); external ids match as whole JSON values from 6 characters (emails always).
  A payload that names the subject only by a bare local id under another key, as a JSON number, or in text that is not
  valid JSON, or by an external id shorter than that, is not erased but listed for review (`needs_review`). The opaque subscription `local_ref` has no type and
  matches only when passed as an external id of 6 or more characters.
- Fixed: a subject erasure or export no longer takes the source state of another entity type with the same local id;
  `afina_source_state` rows are matched by local type, id and, when known, source.
- Fixed: a subject erasure or export no longer takes the external refs of another entity type that shares a
  local or external id with the subject (erasing customer 42 kept the refs of order 42); refs are matched by type and id.
- Changed: the order backfill records the orders it could not send (up to 1000 ids with the last error class, plus an
  overflow count), retries them once at the end of the run and ends as `completed_with_errors` when some still fail.
  `afina:scommerce:backfill --retry-failed`, the `retry_failed` argument of `afina.scommerce.backfill` and a button on
  the sCommerce tab send only those orders again, behind the same gate and confirmation as a start.
- Removed: the unreachable `AFINA_NO_CONNECTION_FOR_ENVIRONMENT` refusal of the checkout payments.
- Changed: the order backfill logs the exception class and order id of an order it could not send and keeps the last
  error class in the run state (`last_error`).

- Added: review source `capture_error` (`Finance\Payments\CaptureErrors`). A payment whose capture answer could not
  be recorded (`afina_payments.capture_error`) stays on the Reviews tab, in `afina.reviews` and the digest with its
  code until an operator decides with a reason: resolve retries (clears the code and makes the status lookup and,
  after an approval, a started capture or `capture_unsupported`, the capture due at once), dismiss leaves the payment
  stopped. The code and the review stamps are written in one statement. New columns `capture_error_at`,
  `capture_error_seq`, `capture_error_reviewed_at`, `capture_error_reviewed_by`, `capture_error_review`,
  `capture_error_review_reason`; a new error or another code opens the review again under the id
  `<uuid>@<capture_error_seq>`.
- Fixed: an internal capture and the canonical fact registry look for their payment or fact row with a plain read and
  lock it only once found, so two first writes of one capture no longer deadlock on InnoDB gap locks. The registry's
  alias lookup still takes a locking read, as it guards aliases across accounts. After a lost race both read current
  rows, so the loser finds the winner's journal row and aliases instead of failing.
- Fixed: a capture fact whose provider fact id is journaled for another payment of the provider account
  (`capture_fact_conflict`) or for another amount or currency (`capture_mismatch`) is quarantined instead of read as
  a duplicate, on every path: notification, status lookup (the payment keeps the code in `capture_error`), capture
  after approval and late capture.
- Changed: README states PostgreSQL support next to MySQL and MariaDB.
- Fixed: on MySQL and MariaDB a job heartbeat or progress report within the same second as the previous renewal
  counted as a lost lease (the update changed no row), so a long job such as the order backfill gave up and retried.
- Fixed: subject export, erasure and the subject lookups failed on PostgreSQL (no LIKE on json columns); they search
  the columns' text there.
- Fixed: on PostgreSQL the delivery list's error filter matches case-insensitively (ILIKE), as it does on MySQL, MariaDB
  and SQLite. Subject lookups stay exact there for identifiers; only email identifiers match in any case, as erasure
  marks do.
- Fixed: on PostgreSQL, columns that may hold an empty connection id, hash or refund id are varchar, so an empty
  value no longer reads back as spaces (internal gift card payments were not recognised as such, events carried a
  blank connection). New migrations; MySQL, MariaDB and SQLite are unchanged.
- Fixed: on PostgreSQL the delivery worker's wake index sync waits for locks at most 3 seconds (`lock_timeout`), as on
  MySQL and MariaDB, and a wait that gives up makes the park due at once instead of failing the completion.
- Fixed: an enqueue that loses the race for a job's active key inside a caller's transaction no longer aborts that
  transaction on PostgreSQL.
- Added: the test suite can run on PostgreSQL or MySQL with `AFINA_TEST_DB=pgsql|mysql` (see docs/development.md);
  in-memory SQLite stays the default.
- Docs: `docs/configuration.md` collects every config option and environment variable, with where each is set and
  when a change applies; a test fails when a config key or an environment variable read in `src` is missing from it.
- Added: pending payment lifecycle. Optional `Finance\Contracts\ReportsPaymentStatus` lets a provider report what
  became of a pending payment; `afina:finance:recover` asks it with a backoff (config
  `finance.pending_poll_after_minutes`, default 10; columns `afina_payments.poll_attempts`, `poll_next_at`), and a
  checkout retry asks it about a payment still awaiting the customer, so an expired or canceled checkout is replaced
  by the next attempt. `PaymentQueries::pending()` lists a connection's pending payments with remote ids and age. A
  failure fact naming an `unknown` create by payment reference fails it when the provider has no `RecoversCreate`, and one naming a create still in flight fails it for any provider. A capture of a failed or replaced payment
  fires `afina.PaymentCapturedAfterFailure`.
- Added: review source `late_capture` (`Finance\Payments\LateCaptures`). A capture of a failed or replaced payment
  stamps `afina_payments.late_captured_at` and stays on the Reviews tab (`captured_after_replace` or
  `captured_after_failure`) until an operator resolves or dismisses it with a reason (columns
  `late_capture_reviewed_at`, `late_capture_reviewed_by`, `late_capture_review`, `late_capture_review_reason`; a later
  capture opens it again and refuses a decision on the review id `<uuid>@<captured_minor>` listed before it; earlier
  late captures are backfilled). `afina.payments` and the Payments tab show the
  `late_capture` mark and, for pending and partially captured payments, the status lookups (`poll`).
- Added: capture after the payer approved at the provider. A new `FactKind::APPROVED` queues the payment's capture
  (`afina_payments.capture_due_at`, `capture_attempts`, `capture_not_approved`, `capture_approvals`, `capture_error`). The optional
  `Finance\Contracts\CapturesApproval` is called once per payment through the `OperationRunner`, from the provider's
  return route (`Payments\ApprovalCaptures::captureReturned()`) or `afina:finance:recover`, with query recovery. The
  facts of its answer record the money at once, deduplicated with the later notification. A refused capture fails the
  payment. `ProviderFact::toArray()`/`fromArray()`.
- Added: `FactKind::CAPTURE_REVERSED` for money the provider took back from a recorded capture. It is recorded like a
  dashboard refund (effect `reversed`, `PaymentRefunded` with reason `capture_reversed`); more than captured is
  quarantined as `over_refund`.
- Changed: README shortened to a pitch, feature list and links; the scheduled tasks moved to docs/operations.md.
- Changed: connector webhook receipts no longer keep a stored body (`webhooks.store_body`) after they are processed or
  quarantined; hashes and sizes stay. New config `webhooks.body_retention_hours` (default 24) and the hourly scheduled
  command `afina:webhooks:purge-bodies` drop the bodies of receipts still `received` or `failed` after it. A redelivery
  of such a receipt stores its body again, so a stalled queued job can still run: a queued job that finds no body
  leaves the receipt `failed` (`body_unavailable`) for that redelivery instead of quarantining it.
- Added: `VerifiedWebhook::$storedBody`, an optional sanitised body (e.g. without a verification token) that the
  kernel stores and hands to the processor instead of the raw one. Dedup and the conflict check stay on the raw bytes;
  new column `afina_webhook_receipts.stored_body_hash` lets the queued job check the stored copy.
  New column `afina_webhook_receipts.body_stored_at` starts a body's retention, also when a redelivery restores it.

- Added: connection helpers for providers. `Finance\Webhooks\PaymentWebhookUrls::for($connection)` and
  `Webhooks\WebhookUrls::connector($connection)` give a connection's absolute webhook URL (null without a public id
  or an absolute site URL); the optional `Connections\HasPublicId` exposes `publicId()` (`Connection` implements it,
  `ConnectionInterface` is unchanged). Both `WebhookRequest` classes carry `clientIp` from `request()->ip()` (null when
  unknown, never stored); `WebhookReceiver::receive()` takes it as an optional fourth argument.
  `PaymentRecord::$remotePaymentId` exposes the stored remote payment id.
- Added: optional payer contact for payment providers. A provider implementing `Finance\Contracts\NeedsPayerContact`
  names the fields a method needs (`email`, `name`, `phone`) and gets `PaymentRequest::$payer`
  (`Finance\Data\PayerContact`) with only those, read by the sCommerce bridge from the order snapshot. Other
  providers get null. The contact is never stored, logged or published, and is not part of the operation body.
- Added: the connector's check details (`checks`, e.g. the webhook URL to enter at Ko-fi) are shown on the connection's
  Edit panel and returned by `afina.connections`, `afina.connection.save` and `afina.connection.test`.
- Removed: the probe for the `s_orders.meta` column; the sCommerce 1.4.2 migration `add_meta_to_orders` is required.
- Removed: support for sCommerce older than 1.4.2. `AFinaPaymentMethod` is one class with refunds (no plain variant);
  without the delegated payment operations the sCommerce bridge stays off and a warning is logged ("sCommerce ^1.4.2 is
  required"). composer `conflict` on `seiger/scommerce <1.4.2`. A site without sCommerce is unchanged.

- Operator review inbox: optional `Review\ReviewSource` (registered in `Review\ReviewSources`) lets a package hand over
  cases a person must look at. A Reviews tab in the module (filter by source and code, Resolve and Dismiss with a
  reason and confirmation under `afina_manage`), `reviews_open` in `afina.health`, the read-only MCP tool
  `afina.reviews`, and the daily command `afina:reviews:digest` mailing counts to the new `operator_email` (new
  table `afina_review_digests`; config `reviews.overdue_days`, `reviews.digest_at`).
- Finance webhooks verified before a connection's account key is bound wait as `awaiting_binding` (no alert) instead of
  `binding_mismatch`; `bindAccountKey()` releases them in its transaction and the receipts run processes each once,
  checking the reported account against the real key. Config `finance.awaiting_binding_days` (default 7): after it,
  `afina:finance-receipts` moves them to `binding_timeout` for an operator replay or dismissal.
- Finance refund requests: `RefundRequests::create()` records a customer's, the system's or a package's request
  (withdrawal, trial, goodwill, other) once per requester key; a manager with `afina_refund` approves (refunds through
  `PaymentRefunder`, never twice) or rejects it in the Payments tab or over MCP (`afina.refund_requests`,
  `afina.refund_request.approve`, `afina.refund_request.reject`). Events `RefundRequested` and `RefundRequestDecided`;
  new table `afina_refund_requests`; config `finance.refund_request_old_days` and `finance.refund_bank_days`. Direct
  and dashboard refunds work as before.
- Finance refunds: `RefundInstruction::$lines` (optional order lines) reach the provider (`RefundRequest::$lines`) and
  `PaymentRefunded.lines`; `PaymentRefunded.invoice_ref` names the subscription invoice of the refunded payment.
  `RefundRecord::$idempotencyKey` (the caller's key) and `$invoiceRef`; `RefundQueries::forInvoice()`.
- `SubscriptionInvoices::held($limit, $afterId, $commerceSource)` pages by id and filters by allocation source; rows
  carry `id`.
- Recurring payments: `SubscriptionCheckout::$expiresAt`; optional provider capabilities `ExpiresCheckout`
  (`RecurringPayments::expireCheckout()`) and `ChangesPriceWhenPaid` (`changePriceNow(whenPaid: true)`: the price
  moves only once the top-up is paid; `SubscriptionChanged.pending_update` names the unpaid invoice meanwhile).
  Existing providers keep working unchanged.
- Subscription status `trialing` with `SubscriptionState::$trialEndsAt`. Config `subscriptions.trialing_as_active`
  (default on) shows it as `active` to consumers as before; `SubscriptionChanged` always carries `trial` and, when
  known, `trial_ends_at`. New members are optional: events of earlier versions stay valid.
- Docs: the required package pattern for a provider cancel that fails after a refund.
- Delivery: `ContextAwareSubscriberInterface::handleInContext()` hands a subscriber its `DeliveryContext` (attempts,
  waits, first wait, park start); existing subscribers are called as before.
- Delivery: `DeliveryOutcome::park(..., wakeAt: ...)` runs a parked delivery again at a given time instead of the
  safety recheck.
- Delivery: `DeliveryOutcome::park(..., release: ParkRelease::when(...))` ends a park as done once the awaited
  subject reaches a final state, such as an order status; new column `afina_deliveries.park_release`.
- OAuth: `GrantVetoingConnectionSource::acceptGrant()` lets a package refuse a new grant before it is stored; the
  old grant stays and the connect ends with `grant_refused`.
- Connections: a schema with `deferredAccount: true` creates connections without an account key under a provisional
  one, which the provider's package binds once with `ConnectionManager::bindAccountKey()`; rows recorded under the
  provisional key move with it. New column `afina_connections.account_key_bound_at`; existing connections count as
  bound.
- Manager: `Manager\PackageTabs` lets other packages add tabs (key, permission, render callback) to the aFina module;
  the built-in tabs stay as they are.
- Order snapshot: optional line `gtin`, `totals.discount_net` and `shipping_method` `{code, name, tax_code}`; the
  discount semantics are part of the contract. Orders without the new fields stay unchanged for consumers; an order
  whose source fills any of them publishes one `OrderUpdated` after upgrading.

### Upgrade notes

- `OrderUpdated` wave: after upgrading, every existing order whose snapshot now carries one of the new fields (line
  `gtin`, `totals.discount_net`, `shipping_method`) publishes exactly one `OrderUpdated` the next time it is mapped
  (its next save or re-ingest). In practice that is nearly every sCommerce order, since `shipping_method` is filled
  from the delivery method. The upgrade itself publishes nothing. Subscribers must already treat `OrderUpdated`
  idempotently; make sure yours do before upgrading.
- `Commerce\OrderSources`: the order sources of the site; mapping save refuses an unknown `source`.
