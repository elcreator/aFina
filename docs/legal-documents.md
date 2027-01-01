# Legal documents

Packages that issue legal documents (an efaktura.sk invoice sent through Peppol, a KSeF invoice, a fiscal receipt,
an ERP invoice) record them in aFina with `Documents\DocumentRegistry`, so the shop, the manager and other
packages see one history per document. aFina builds, numbers and validates nothing itself: it keeps what the
issuing package reports and refuses to let issued evidence change. See
[Recording legal documents](integration/accounting-erp.md#recording-legal-documents) for the calls. Which package issues the
documents of an order when several are installed: [One invoicing service per order](document-issuers.md).

- **Issued evidence is frozen.** A document is found again by provider, connection, environment and the issuing
  system's id, so recording the same report twice changes nothing. Once issued, its content (issuer, jurisdiction,
  series and number, kind, format, legal dates, totals, recipient, service periods) is hashed and a report with other content is
  refused with `DocumentConflictException`; so is a second original file or another value of a provider identifier.
  A correction or cancellation is a new document linked to the original (`corrects`, `cancels`); only a draft may
  change.
  One exception: a repeated report that differs only by having [tax detail](taxes.md#data-recorded-before) or
  service periods the recorded one lacks, or lacking what it has, is accepted and changes nothing. The recorded detail stays as it was.
- **Numbering belongs to the issuer.** The legal number is stored with the issuer id, jurisdiction and series, unique
  per environment, issuer and series, apart from the order number, the issuing system's id and the ids other systems
  give it (`ksef_number`, `peppol_message_id`, `payment_reference`), which are set once per key.
- **Status has dimensions.** `lifecycle` (draft, issued, cancelled; never back to draft), `submission` to the
  provider, `delivery` to the recipient, `response` of the buyer and `reporting` to the tax authority, each with its
  own history (time, source, actor, reason, evidence). Outside the lifecycle any status may follow any other, so a
  failed delivery can be retried; delivered is not accepted. A report older than the current one of its dimension
  is kept in the history only.
- **Files** are stored on aFina's own private disk (`documents.disk`, `storage` by default; a disk with a URL or
  public visibility is refused), named by SHA-256, at most `documents.max_bytes`, and checked against the hash on
  every read. Roles: `original` (with its schema or profile), `visual`, `receipt`, `acknowledgement`,
  `delivery_evidence`, `other`. A URL at the package's service may be recorded beside a stored copy, without
  credentials or secret parameters.
- **Links, dates, money, recipient.** A document links any number of orders, payments (`payment`, `advance`,
  `refund`) and documents. Legal dates (issue, supply, tax point, payment) are calendar dates in the issuer's time
  zone, never cut from a UTC time; the day of posting and locked periods are apart ([Accounting
  periods](accounting-periods.md)). Totals keep the document currency, tax base, VAT total, the VAT breakdown per rate
  and, for a document in another currency, the VAT in the tax currency with the exchange rate (rate, source, date,
  method; other events and rates: [Foreign exchange](foreign-exchange.md)). What one rate per line cannot tell, such as
  stacked or withheld taxes and different treatments at 0 %, goes into the optional tax components, gross and
  withheld amount ([Taxes](taxes.md)). The time a service is supplied in, with the amount for it, is in the optional
  service periods ([Service periods](service-periods.md)). Lines stay in the issuing system. The recipient keeps company id, tax id (DIČ), VAT id and Peppol scheme
  and id apart, with the latest Peppol discovery (`found`, `not_registered`, `unknown`) and VAT id validation
  (`valid`, `invalid`, `unavailable`) the package made. A recipient not registered is a state to act on: aFina never
  falls back to a PDF or issues a second document on its own. Packages may record deadlines (`issue_by`,
  `report_by`, `advance_document_by`), which aFina watches (see **Deadlines** below).
- **Events.** `DocumentIssued` (once, when the lifecycle reaches issued) and `DocumentStatusChanged` (one dimension
  changed), contract v1 in [resources/schemas/document-events.v1.json](../resources/schemas/document-events.v1.json),
  checked by the outbox like payment events. Their subject is the document (`afina/legal_document/<id>`), so a
  document never holds back the events of its orders; each one wakes the deliveries parked on the linked orders.
  The payload is thin: ids, links, statuses, the total, legal issue date and file metadata, never the recipient,
  the legal number or reasons.
- **Retention and privacy.** On issue a document gets its retention basis and last day from
  `documents.retention`: 10 years after the end of the year the document relates to for SK and CZ (the setting
  names the provision of each), an open end elsewhere until configured. That year is the one of the supply or the tax
  point, whichever is later, else of the payment the document records, else of the issue date. A service period that ends
  in a later year moves it later, and a credit note counts at least from its year of issue. Without an issue date the end
  stays open. An invoice issued in January 2027 for December 2026 is kept until 31 December 2036. Ask your accountant which other periods apply.
  aFina deletes no document (`DocumentRetention::mayDelete()` is for whatever may
  later). A data subject erasure keeps the legal original, receipts and evidence (GDPR Art. 6(1)(c), 17(3)(b)),
  restricts the document (its files then need `afina_manage` too), blanks the recipient, the buyer's link, the checks and
  status actors and reasons, and removes visual renderings.
- **Who sees what.** `afina_view` lists documents without the recipient; `afina_documents_view` adds the recipient
  and reasons on the manager pages and the downloads. Agents (`afina.document.list`) never get recipient data or files.
- **The buyer's link.** Where the issuing service has a page for the document that opens without a login, its package may give aFina
  the address. The shop can show it [on the order page and in e-mails](scommerce-adapter.md#your-invoice-on-the-order-page-and-in-e-mails), and
  the Documents tab shows it to holders of `afina_documents_view`. Whoever has it can open the document, so it is stored
  encrypted with aFina's secret key and is in no event, log, export or agent answer.

## After issue

Somebody can still change, void or delete a document in the service that issued it. aFina keeps what was issued and
records beside it what a package sees later. Such an observation says what was seen, when it was read, when it happened
if the service tells, which package read it, who did it if known, and the evidence. Observations are only ever added; a repeated reading adds one only for
a first actor, time or proof. Even then its time is kept, so a reading delivered late, which
was taken before the latest one, stays in the history and never becomes the current state; this holds for a first
reading that matched what was issued as well. Content is ordered field by field: a reading orders only the fields it
read, so an older change of a field that later readings left out still becomes current, and of a reading of several
fields only those read before their latest reading go to the history. Content an earlier build stored before fields had
times of their own keeps that build's order for each field not read since: a reading older than its latest one goes to
the history.

| Observation | Means |
|---|---|
| `edited`, `restored` | fields differ from the issued ones, with both values; every field is as issued again |
| `voided`, `deleted`, `reopened` | void or cancelled, gone, in force again. A deletion needs evidence: a timeout or a missing list row is none |
| `file_replaced`, `file_restored` | the service serves a file with another hash than the one aFina keeps; it serves the kept one again |
| `followed` | another document there corrects, cancels or replaces this one |

- **Nothing follows from it by itself.** The document, its files, statuses, links and retention stay as they are. No event
  is published, no delivery wakes, no document is issued, and the order stays with the service it was given to. When a document
  becomes void, the package also reports the lifecycle `cancelled`, as before.
- **Unknown stays unknown.** A field that could not be read is not recorded as changed or as equal. The same goes for a field or file
  aFina never had.
- **On the Documents tab** they stand under *Seen later in the service*, a badge names what differs now, and the filter
  *Changed after issue* finds the documents. The tab also says when aFina holds no original file, when a stored file is
  missing on the disk, and which recorded documents follow this one.
- **Privacy.** Of the recipient, lines and other fields aFina does not compare itself only the name is kept. The actor and the
  reason need `afina_documents_view`, are never given to agents, and an erasure removes them.

Not covered:

- aFina asks no service by itself. It knows what a package reports; a package that does not report observations yet works as
  before, and its documents show none.
- An original the package never stored cannot be recovered, and a later download does not prove what was issued.
- A service that builds a PDF anew for each download gives another hash each time, so its package cannot report a replaced file.
- A stored file changed on the disk is found when it is read: the download is refused. The tab only checks that it is there.
- The number of a deleted document stays taken. When the service gives it to a new document, aFina cannot record that one and names it
  only as following the original.
- An observation opens no review. A package that needs a person raises its own.
- An order from before *One invoicing service per order* that nobody claimed yet, with only cancelled documents, is given out by
  today's rules, not to the service that issued them.

## Corrections

A refund, a credit note, a debit note and a correction of the tax alone can each happen without the others, and in
any order. aFina keeps what a correction changes apart from the money that settles it, in
`Documents\Corrections\CorrectionLedger` ([how a package records them](integration/accounting-erp.md#corrections-and-how-they-were-settled)).

- **What a correction changes.** Signed amounts per tax treatment (VAT rate and category, as in the VAT breakdown) and,
  optionally, per line of the original: below zero a credit, above zero a debit, both together with a net of zero a
  tax-only correction. A correction has its own status (`pending` while reserved and not issued yet, `issued`,
  `abandoned`, `withdrawn`), its legal issue date, its route (`api`, or `external` with evidence and who issued it), and is linked to
  the original and, once recorded, to the correcting document. It is issued only with that document issued: a draft or
  cancelled one is refused (`document_not_issued`), though a reservation may name a draft. A cancellation or
  replacement takes everything left: lines named for it that leave part of a known remaining amount open are refused
  (`remaining_not_covered`).
- **Never more than was issued.** Under the original's lock, a credit must leave every known remaining amount at zero or
  above: in total, per tax treatment, and per line whose original amounts the issuer told. A debit raises what is left. So
  two workers can never credit more between them, and a correction reserved before the issuer is asked holds its amount
  until it is issued or abandoned. The currency is the original's.
- **Unknown stays unknown.** An original with only a total is checked in total; a tax-only correction of it cannot be
  checked and is refused (`remaining_unknown`). A credit note recorded without a correction counts from its own VAT
  breakdown; a correcting document whose direction or amounts cannot be told makes what is left unknown, even beside a
  cancellation or replacement, and a credit is then refused until a person looks. So does a document the service shows [following the original](#after-issue) that
  aFina holds neither as a document nor as a correction of that key, until it is recorded (by the external route when no
  package can). Lines that differ from what the correcting credit note says are refused (`document_mismatch`).
- **A voided correcting document.** When the issuer voids or deletes a credit note after it was recorded, the correction
  still counts and a `review` duty (`correcting_document_cancelled`) asks whether it is in force. Once its correcting
  document is cancelled in aFina's documents, the issued correction can be taken back: it becomes `withdrawn`, keeps its
  lines, document link, settlements and history, and no longer counts against what is left. Anything else is refused
  (`not_issued`, `document_not_cancelled`, among them a correction issued by the external route without a correcting
  document). A replacement can be reserved in the same call, under the same lock, so the room is never free in between;
  the withdrawn correction then names it, and it takes over what the withdrawn one was settled by once it is settled by
  the same money (the same aFina refund, customer balance, other document or evidence).
  A withdrawn cancellation or replacement leaves the original open again. A withdrawn debit may leave a credit recorded
  on top of it too large: that shows as `over_corrected`.
- **A cancellation in place.** Some issuers cancel the invoice itself and make no correcting document (a non-payer's
  storno in Fakturoid). Once the original is cancelled in aFina's documents, a `cancels` correction can name the original
  as its own document, by the external route with evidence and who did it. It closes the original and a refund can
  settle it, so money taken back by such a storno no longer stays `correction_due`. It is refused while the original is
  still issued (`original_not_cancelled`), for a draft (`original_not_issued`), as a reservation (`in_place_not_reserved`;
  reserve a plain cancellation before asking the issuer instead), and a second time for the same original (`conflict`).
  A cancelled document never leaves that state, so it is never withdrawn (`cancelled_in_place`).
- **Settlements.** What settled a correction is recorded beside it: an aFina refund of a payment linked to the document
  or made for its order, a refund outside aFina with evidence, a credit applied to another document, a credit the customer
  keeps, a credit applied to the corrected document's own open amount, or the payment of a debit. A refund settles at
  most its own amount, across the corrections that stand (a withdrawn correction no longer holds it, so its replacement
  can be settled by the same refund); one that fails no longer settles anything. Two refunds of the same amount stay
  two. More of the same refund later, such as a top-up after an approved difference, is its own settlement under the
  ref `<refund id>#<tag>`, so each part keeps its own day, actor and evidence. A refund made outside aFina and recorded in
  aFina later is the same money twice: the package can tell so, and that refund then needs no correction of its own, up to
  the settlement's amount.
- **A credit applied to the corrected document** (`applied`, ref: that document's aFina id; for a credit only) moves no
  money and is never cash or a refund. It is capped, when recorded, at what the document still had open: its total less
  the aFina payments linked to it or made for its orders net of refunds, less refunds that settled its corrections, less
  credits kept for the customer or offset against another document, less credits applied to it before (`exceeds_open`). When that cannot be told, it is refused (`open_unknown`). The cap sees
  only payments aFina holds. The settlements of a withdrawn correction no longer count: its credit is gone, and its
  `withdrawn_settled` duty asks a person about them. A refund named by a withdrawn correction and a standing one counts once
  when aFina checks whether an external refund may be among the refunds of the payments.
- **A document never moves money.** No correction, credit note or settlement starts a refund or asks for one. A manager
  refunds as before (see [Refunds](finance.md#refunds)).
- **Duties**, each on its own with an amount never below zero (unknown: null), from `CorrectionQueries::position($documentId)`: `issue_due` (reserved, not issued; with
  the issuer's code when its API cannot issue it, so a manager issues it outside and records it with evidence),
  `settlement_due` (a credit not refunded, applied or kept yet), `payment_due` (a debit not paid), `correction_due` (money
  went back and no correction accounts for it), `record_due` (a correcting document without a correction, whose
  settlement cannot be tracked) and `review` (a correction whose effect is unknown, one the service shows that aFina does
  not hold, an issued document under the expected external id (or key) of a correction without a document that is not what it reserved
  (`expected_document_differs`), a correction whose correcting document was cancelled later and still counts, a withdrawn correction that
  still holds settlements (`withdrawn_settled`: where that money belongs now is for a person to tell; no money moves. It
  closes as far as the replacement reserved with the withdrawal is settled by the same money, a person moves or releases
  it, or the corrections that stand use up the whole refund), a
  payment recorded after a credit was applied to the document that leaves it paid above its open amount
  (`applied_then_paid`, by that much; nothing is reversed), or remaining amounts below zero).
- **No duty for a refund that only follows the accounting service.** When a person took a payment out of Finance because the
  service reversed, moved or lowered it, or its invoice was unlinked ([Later changes](external-money.md#later-changes)),
  the refund alone does not tell that anything was sold back: it is no `correction_due`. `CorrectionPosition::$mirrored` has a note of it instead
  (`MirroredRefund`: the refund, the part no correction accounts for, the service, when), shown on the Documents tab as *No correction needed*. `closedAt` is
  set for one made before aFina was updated: its duty was open until then. A duty a person settled is told by the
  settlement of its correction and has no such note. It goes by the event of the ledger that made the refund, never by its reason.

### Decisions by hand

The Documents tab shows the corrections of a document with their status, route, amount, correcting document, settlements
and open duties. Evidence, notes and who decided show with `afina_documents_view` only. A manager with `afina_refund`
closes what no package can (`Documents\Corrections\CorrectionDecisions`), each time with a confirmation of the amounts and
a note that may stay empty, except for a hand-over to external settlement:

- **What settled a credit** (`settlement_due`): a confirmed aFina refund of the document's payments that other corrections
  have not used up, money returned outside aFina with its day and evidence, or what the document itself still had open.
  Each takes at most what the credit still owes. The same evidence settles one correction once.
- **It was issued by hand** (`issue_due`): the person names the correcting document by its number, with evidence. aFina must
  hold that document, linked to the original; it is recorded by the external route with the person as actor. When a
  package could still issue the correction itself, the page says so.
- **No correction will be issued**: releases a reservation that is blocked, with a reason from a short list. One that is
  not blocked stays the package's, which may be asking the issuer at that moment (`not_blocked`).
- **Money of a withdrawn correction** (`withdrawn_settled`), each settlement on its own. *It settled another correction*
  moves it to an issued correction of the same document and direction, as much as that one still owes and, for an aFina
  refund or the part of other money identified as one, no more than the refund has left; that correction is settled by the same refund,
  evidence, balance or document, with the person as actor. *It belongs to no correction*
  releases what is left. An aFina refund then shows as `correction_due` again, unless it only follows the accounting service. Any other money (a refund outside aFina, a
  balance, an offset, a payment) is **handed over to external settlement**: the duty closes, but aFina follows that money no
  further and does not confirm that it was returned, and the page says so. The reason is required for it
  (`reason_required`). When only a part is an aFina refund, only the rest is handed over. A credit applied to the
  document itself was never money, so its release is no hand-over. The withdrawn correction keeps the
  settlement in its history, with how much of it was moved, released or handed over.

`CorrectionDecisions::history()` tells all of a hand-over: `handed_over_minor` and the currency, the reason (`note`), who
(`actor`) and when (`at`), the evidence, and the settlement's `id`, `kind` and `ref`. `reason` is `recorded`, `not_recorded`
for a release made before a reason was asked for, or `not_kept` once the personal data of the document was erased.
`SettlementRecord::$handedOverMinor` is the sum for a settlement; its `status` stays what it was before the
withdrawal and says nothing about the hand-over. Both are null when the amount is not known, never 0: a release made
before hand-overs were told, of money of which a part was an aFina refund, because that refund's status at the time was
not stored. The page then says that it is not known.

Each decision is kept with the manager (`manager:<id>`), the amount and the time. It is checked under the original's lock
against what the page showed: when the correction, a refund or the open amount changed meanwhile, it is refused (`changed`)
and nothing is stored, so of two people deciding at once only the first is recorded. No decision returns money, asks for a refund or
issues a document. Agents cannot take them: there is no MCP tool. A package can link a person to a correction with
the tab's `number` filter and the anchor `#correction-<id>`.

#### The event of a decision

Every decision of this tab publishes `CorrectionDecided` (v1), source `afina`, entity type `document_correction`, entity id
the correction's id, no connection. It is stored in the transaction of the decision: neither exists without the other. A
decision that is refused, or sent again from the same page, publishes nothing. What a package itself does through
`CorrectionLedger` publishes nothing either.

| Member | Meaning |
| --- | --- |
| `decision_id`, `decision` | The decision, and its kind: `settle`, `record` (issued by hand), `abandon` (none will be issued), `move` or `release` |
| `correction_id`, `correction_source` | The correction decided about, and the `source` of the package that made it |
| `document_id`, `correcting_document_id` | The corrected document, and the correcting one when aFina holds it |
| `environment` | Of the document; the event reaches consumers of that environment only |
| `amount_minor`, `currency` | What was decided about, without a sign: the amount settled, moved or released, or all of a correction recorded or abandoned |
| `settlement_id`, `settlement_kind` | `settle`: the new settlement (`refund`, `external_refund` or `applied`). `move`, `release`: the one the withdrawn correction held |
| `refund_id` | The aFina refund that settlement is, or was identified as in whole or in part |
| `target_correction_id`, `target_settlement_id` | `move` only: the correction that took the money over, and its new settlement |
| `handed_over_minor` | `release` only: how much of the amount went to external settlement; 0 for none |
| `reason_code` | `abandon` only: one of `CorrectionDecisions::ABANDON_REASONS` |
| `decided_by`, `decided_at` | `person` or `agent`, and when. Who, why and the evidence stay in aFina |

- **No money moved with it.** It is no `PaymentRefunded` and no reason to issue a credit note. `handed_over_minor` does not say
  that the money was returned: aFina follows it no further.
- **A move is one event, about the withdrawn correction.** A package whose correction took the money over finds itself in
  `target_correction_id`, not in the entity id; a release names no correction, because the money belongs to none.
- **It says that something changed, not how it stands.** Read the correction with `CorrectionQueries::find()`: a later decision
  may be stored already.

A package that made the correction subscribes to the type and leaves the others alone:

```php
public function eventTypes(): array
{
    return [CorrectionDecided::TYPE];
}

public function handle(IntegrationEvent $event): DeliveryOutcome
{
    foreach (array_filter([$event->payload['correction_id'], $event->payload['target_correction_id'] ?? null]) as $id) {
        $correction = app(CorrectionQueries::class)->find($id);

        if ($correction?->source === 'aexample') {
            $this->refresh($correction);
        }
    }

    return DeliveryOutcome::succeeded();
}
```

Not covered yet: agents do not see corrections; a correction is not checked against
locked [accounting periods](accounting-periods.md); amounts in another currency than the original's are refused, never
converted; treatments are VAT rate and category only, so other [tax components](taxes.md) are not corrected apart; a package that calls
the ledger itself names any actor. A
withdrawn correction names no replacement when that was reserved on its own or before this was recorded, so a person moves
or releases its money unless the whole refund is used up; a move or release cannot be undone; a withdrawn correction is
never put back in force;
withdrawing needs no permission check yet.

## Deadlines

A package that knows a document must be issued, reported or delivered by a certain day records that as a
`DocumentDeadline`: a kind (`issue_by`, `report_by`, `deliver_by`, `advance_document_by` or its own code), the last
day as a calendar date in a time zone, and the rule it follows as `basis` (such as `SK 222/2004 § 85o`). **aFina
computes no deadline and does not claim that one is legally right:** the rules of each country stay in the package
that knows them, and so does the responsibility for the date. aFina keeps it, warns and publishes events.

- **The watch.** `afina:documents:deadlines` runs from the CMS scheduler every `documents.deadlines.every_minutes`
  minutes (5 by default). A deadline is `open` until it comes within `documents.deadlines.warn_before` hours of the
  end of its last day (per kind, else `default`, 24 by default; 0 turns the warning off): it becomes `warned` and
  `DocumentDeadlineApproaching` is published. When the last day ends (midnight in the deadline's own time zone) it
  becomes `overdue` and `DocumentDeadlineMissed` is published; a deadline recorded after its end publishes only the
  miss. Each move is a conditional update with its event in the same transaction, so two runs at once never publish
  an event twice.
- **Met or set aside.** The package reports a deadline met with `DocumentRegistry::fulfil()` (time and evidence), or
  names the statuses that meet it when recording it (`fulfilledBy`, such as reporting `reported`): the first of them
  that becomes current fulfils it, as of the status time, also when the status came first. A report older than the
  current status of its dimension fulfils nothing. A manager with `afina_manage` can **waive** a deadline on the
  Documents tab, with a reason. A package that learns that a deadline it set no longer applies, because the invoice was
  cancelled or handed over another way, says so with `DocumentRegistry::noLongerApplies()`: the deadline becomes
  `not_applicable` with the package's reason code, the time and the evidence, and counts neither as met nor as waived.
  `fulfilled`, `waived` and `not_applicable` are final: neither the watcher nor a late report moves them again. Recording the same deadline again changes nothing; a new last day reopens a deadline still watched,
  and an end it had before comes back with what was announced for it, so no end is announced twice.
- **Events.** `DocumentDeadlineApproaching` and `DocumentDeadlineMissed` are contract v1 document events
  (`DocumentContract::DEADLINE_TYPES`, kept apart from `DocumentContract::TYPES`), with the document as their subject.
  The payload is the document's id, provider, kind, orders and statuses and the deadline (kind, last day, zone, end in
  UTC, basis), never a person, the legal number or the waiver's reason. aFina sends no e-mail: subscribers decide what
  an event means for them.
- **Where to look.** The Documents tab filters by approaching or overdue deadlines and shows each document's
  deadlines with their state; its tab carries the number of documents with an overdue one. `afina.document.list` takes
  `deadline=approaching|overdue`. Both lists go by the clock, so they are right even before the watcher ran.
- **Privacy.** An erasure removes the reason of a waiver, and a waiver of a restricted document keeps none; the
  manager who waived (`manager:<id>`) stays. The reason and the manager show on the manager pages only, never to
  agents.
