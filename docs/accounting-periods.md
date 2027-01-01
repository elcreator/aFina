# Accounting periods

A sale of December is refunded in January, and the accountant has closed December meanwhile. One date cannot describe
that, and neither the shop nor a connector may decide which period the correction belongs to. `Periods\PeriodRegistry`
keeps the dates apart, knows which periods are locked and asks a person when a posting meets one. See [Posting into
open periods](integration/accounting-erp.md#posting-into-open-periods) for the calls.

The time a subscription is supplied in is another matter: [Service periods](service-periods.md).

It is optional. A connector that does not call it works as before, and documents, their dates, events and content
hashes do not change.

## Six dates

| Date | Meaning |
| --- | --- |
| `issue` | printed on the document as its date of issue |
| `supply` | when the goods or the service were supplied |
| `tax` | when the tax became chargeable |
| `payment` | when the money moved |
| `posting` | the day the entry gets in the ledger; its period decides whether it can be posted |
| `correction` | when the reason for a correction arose, such as a return |

- **A date is a calendar day in a named time zone**, with its source and its origin: `stated` by the source, `derived`
  from a recorded instant, which is kept with it, or `entered` by a person. 23:30 UTC on 31 December is already
  1 January in Bratislava, and the zone of the books decides. The package names it; the setting
  [time zone of the business](business-time-zone.md) changes no date that is recorded.
- **A missing date stays missing.** It is never taken from another date and never today. A posting that cannot do
  without it waits until the source gives it.
- **A recorded date never changes.** Missing ones can be added. A corrected source is a posting of its own.
- Legal dates printed on a document stay in the [document register](legal-documents.md) as they are. It has no posting
  or correction date, because a document does not print them.

## Open, locked, unknown

A connector reports the periods of a ledger as its accounting system tells them: per connection, environment, legal entity
and ledger, such as `general`, `sales` or `vat`. A report replaces the one before; replaced ones are kept.

- `unknown` is neither open nor locked: nothing was reported, the report does not cover the day, or the open answer is
  older than `periods.open_valid_minutes`. A day that was open is also unknown once the system has refused a posting on it.
- A locked period stays locked until a newer report says otherwise. Where periods overlap, the stricter one wins.
- aFina computes no fiscal year. A year from April to March is what the system reports.
- A day is not converted to another time zone. When the day begins or ends at another moment in the zone of the posting
  than in that of the ledger, also because only one of them changes its clocks that day, a day next to a lock is unknown.

### Open until you say otherwise

Some accounting systems do not tell which periods are closed, and would take an entry in a closed one. aFina then asks
for every posting (`PERIOD_UNKNOWN`). A person who knows that such a ledger is open can say so once, under *Ledgers and
their periods* in the **Reviews** tab.

- **For one ledger**: connection, environment, legal entity and part of the books. An answer for `test` never counts for `live`.
- **Without an end date.** It holds until a person withdraws it. The page shows who gave it, when and why; withdrawn
  answers stay in the list. The ledgers are listed 50 per page.
- **Only a person** with `afina_manage` gives or withdraws it. An agent can neither do nor propose it; `afina.review.list`
  shows it as `open_ledgers`.
- **It answers only that nobody knows**, and only while the system tells nothing:

| The period is unknown because | Does the answer count? |
| --- | --- |
| nothing was reported (`no_report`), or the report has no open and no locked period (`not_covered`) | yes |
| the system reports periods, but not this day (`not_covered`) | no: it does tell, so ask it or the accountant |
| the last open answer of the system is too old (`stale`) | no: the period may have been closed since |
| the day is next to a lock in another time zone (`other_zone`) | no |
| the system refused a posting of this ledger on this day, also before the answer was given (`refused_since`) | no |

- It never lifts a reported lock, a refusal, a missing date or the hold of an agent's adjustment, and it decides nothing
  about a posting on which a person undid an agent. It moves no posting to another day.
- **Giving it** checks the postings that waited for this alone and wakes their deliveries. If that was interrupted, use
  *Check the waiting postings again*.
- **Withdrawing it** makes every posting ask again that is not on its way yet, also one that was ready: it is read once
  more right before the write. What is on its way or posted stays.
- Each posting keeps the answer that let it through (`PostingRecord::$period->answer`), also in its history.

`PeriodQueries::state()` still says `unknown` for such a ledger. A package goes by `begin()`, which takes the answer into account.

## A posting on its way

| Status | Meaning |
| --- | --- |
| `ready` | nothing stands against it; the period is checked once more right before the write |
| `waiting` | a person has to decide, or the period has to open; nothing is sent |
| `sending` | handed over, the outcome may be unknown; day and idempotency key are frozen |
| `posted` | the accounting system has it |
| `external` | the accountant's own entry stands for it; no package posts it, unless a person [undoes an agent's link](#decided-by-agents) |

A period can be locked between the check and the write. The accounting system then refuses the entry, the connector
reports that, and the posting waits with all its dates unchanged. Only a known refusal gives a new idempotency key, so
a retry after a lost answer finds the first entry and makes no second one.

Each posting keeps what the period looked like when it was checked, also `unknown`, and a history of what happened to it.

## Reviews

Waiting postings appear in the **Reviews** tab, the daily digest and `afina.review.list` as the source *Accounting
periods* (`periods`). They close with a named decision only, never with Resolve or Dismiss.

| Code | Meaning | Decisions |
| --- | --- | --- |
| `POSTING_DATE_MISSING` | a date the posting needs is unknown | link the accountant's entry |
| `PERIOD_LOCKED` | the period is reported as locked | adjust on a later day, link the accountant's entry |
| `PERIOD_REFUSED` | the accounting system refused the posting after the check | post on the original day, adjust on a later day, link the accountant's entry |
| `PERIOD_UNKNOWN` | nobody knows, and the system would not refuse by itself | the same |
| `DECISION_UNDONE` | a person undid an agent's decision, and nothing else stands against the posting | the same, by a person only |

- **Post on the original day** is for a period the accountant has opened. It is refused while the newest report says locked.
  Only a person decides it, never an agent.
- **Adjust on a later day** is offered only when the connector can do it and the rules of the ledger permit it. The
  person chooses the day. aFina takes a later day than the original one only, and none in a locked period; the
  accountant enters and links anything else. The source's dates stay.
- **Link the accountant's entry** records its number and finishes the posting.

Each decision keeps who took it, the reason when one was given, and its evidence. Write no customer names in them.

### Who may decide

Every decision needs `afina_manage`; one needs a permission more.

| Decision | A person in the manager | An agent |
| --- | --- | --- |
| Post on the original day | yes | never |
| Adjust on a later day | yes | yes, on the owner's word; [held and listed](#decided-by-agents) |
| Link the accountant's entry | yes | yes, on the owner's word; [listed](#decided-by-agents) |
| Any of them, once a person undid an agent's decision on the posting | yes | never again, also in a review opened later |
| Confirm or undo what an agent decided | yes | never |
| Count a ledger as [open until further notice](#open-until-you-say-otherwise), or withdraw that | yes | never |
| Release a held adjustment before its time | yes, with `afina_release` as well | never |

An agent still reads these reviews: `afina.review.list` marks what it may not decide with `people_only: true`, and
`afina.review.act` refuses it.

### Decided by agents

An agent may adjust on a later day or link an entry, on the owner's word. A person sees it afterwards and can undo it.

- **The list.** Each such decision appears in the **Reviews** tab and the daily digest as the source *Decided by agents*
  (`agent_decisions`), with a count on **Overview**: what was decided, when, by which agent, the reason and the evidence.
  It stays until a person confirms or undoes it, also when the entry was sent meanwhile. The text of the reason and the
  evidence needs `afina_manage`; an account with `afina_view` alone, or its agent, sees only that they were given.
- **An adjustment is held** for `periods.agent_adjustment_hold_hours` (24 by default) before it is sent. The posting is
  `waiting` with the code `DECISION_HELD`. *Confirm and release now* lets it go at once. This needs the permission
  `afina_release` besides `afina_manage`, which no role has by default, Administrator included. Without it the page names
  the missing permission instead of the button and says when the hold ends. The end of a hold is not a confirmation: the
  decision stays in the list until a person confirms it.
- **People are told.** **Overview** shows how many adjustments are held and when the first hold ends. With an address in
  the **Settings** tab (or `periods.agent_adjustment_notice_email` in the configuration file, which then counts), one
  e-mail per decision goes there too. It says that an adjustment by an agent waits, until when and where to look, and
  nothing about the order, the amount, the reason or the evidence. Only a person changes the address, never an agent.
- **A mail that fails** is tried again up to four times, after 5, 15, 30 and 60 minutes, while the adjustment is held.
  **Overview** says so when it was not sent, or when the site stopped while sending and nobody knows; such a mail is not
  sent again. The hold ends at its time in any case: a mail neither releases nor prolongs it.
  `afina:periods:notices` sends the mails every minute through the CMS scheduler.
- **Undo** takes the link or the adjustment off. The posting waits, its review opens again and the history keeps both
  decisions. It is not sent until a person decides again, even if the period has opened meanwhile.
- **After an undo only people decide about that posting**, for good. A person's new decision does not hand it back to
  agents: when the accounting system refuses the entry or its period is locked later, a person decides again. Agents still
  read its reviews. Other postings, and decisions a person confirmed, are not affected.
- **What is on its way or posted cannot be undone here.** The entry exists or may exist, and only a counter-entry in the
  accounting system corrects it. The page says so. An attempt proven not to have made an entry can be undone again.
- **After a link is undone, the delivery does not start by itself** when it had ended with the link. Run it again in the
  **Deliveries** tab once you have decided to post.
- Undo, and to confirm what is not held, need `afina_manage` as the decision did. Agents cannot run any of them, whatever
  permissions their account has. Who undoes a held adjustment may then decide about the posting; that is a decision of
  their own, recorded with their name, and it is not held.

What a person decides is not listed and not held. Decisions from before migration `2027_01_15_000002` are in the history
of their postings only.

**aFina never opens a period** and never moves a posting to another day by itself. When the accountant opens the
period in the accounting system, the next report lets the postings that waited for it go. A refused one still needs a
decision, since the check was wrong about it once.

**Deadlines keep running.** The review shows the deadlines of the posting and those of its document first, with the
rule they follow, and says when one is overdue. Waiting moves none of them. Events are published for the [deadlines of a
document](legal-documents.md#deadlines) only.

## What aFina does not decide

Which period a correction belongs to, whether an adjustment is permitted and by when it is due follows from the law and
the accounting rules of each country. No such rule was read for this feature and none is built in: the connector
declares the routes and gives the deadlines with their basis, and the accountant decides.

Nothing is deleted automatically, and rolling the migration back leaves the records.
