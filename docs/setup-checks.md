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
| `connection` | The status, and a successful test of the present settings and secrets, by hand or [automatic](connections.md#automatic-tests), in the last `setup.evidence_days` days; a test that says what it showed counts only when the service took the login. Automatic tests that failed often enough need attention; a single failed one does not |
| `permissions` | The permissions that the [declared capabilities](accounting-capabilities.md) of the package need |
| `issuers` | [Who issues the invoices](document-issuers.md): services without rules, wrong rules, buyers no rule matches |
| `routes` | Two accounts of one service in one environment that may both take an order; rules that are never used |
| `addresses` | Whether the [rule for addresses](scommerce-adapter.md#the-address-every-order-needs) is on |
| `mappings` | Mappings the package needs, and the keys that deliveries stopped on |
| `refunds` | Whether the connection records refunds as it is set up now |
| `features` | Other accounting work that a setting switches off |
| `synchronization` | Paused consumers, late deliveries and the regular runs of the package |
| `decisions` | Settings with an explained choice and no value, and the open questions of the package |
| `time_zone` | Whether the connection names the [time zone its service works in](provider-time-zones.md), where the package asks for it |
| `business_zone` | Whether the [time zone of the business](business-time-zone.md) is set, and which connections take days for the books in one with other days |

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

## Technical checks and professional review

The Setup tab and the agent tool `afina.setup.list` give two answers about a decision and never join them. A passed check
does not mean that anybody reviewed the decision, and a recorded confirmation does not lift a block or change a check.
Neither is counted into a score.

**Technical checks** say what they rest on, beside when they ran, when a service last confirmed them and whether they are
out of date:

| Rests on | Meaning |
| --- | --- |
| This site's data | No service was asked. |
| A test service | A simulation: the test service accepted the call. It does not show what the live service will do. |
| The live service | The live service answered. |
| Not stated | The package that wrote the check has evidence of a service and did not say which kind. Never shown as live. |

An answer that is out of date is shown as unknown with its basis; it is neither a success nor a failure.

**Professional review** lists every decision that a check lists as open for an accountant or a tax adviser (a finding with
a `subject`), and every decision for which the owner recorded something. Open decisions of the package (`OpenQuestion`) and
settings that explain a choice and have no value are listed; a missing mapping or the country of the seller, which other
checks raise for an accountant, are not. A decision belongs to one connection. When the checks have not run, or the
decisions check is unknown (a package that does not say, a failed check, an answer out of date), the tab says that it is not
known which decisions wait for an adviser; it never reads that as none. The same holds for a decisions result stored before
findings had a subject, until the checks run again. A recorded decision that is not listed shows "not known whether the checks
still list it as open" while the checks are not known, and "no longer listed" only when they are. A state is read from what was recorded:

| State | What supports it |
| --- | --- |
| Review suggested | A check names an accountant or tax adviser for an open decision and nothing is recorded. |
| Awaiting response | The owner recorded that the question was put to an adviser, with the day. |
| Reported by the owner | The owner recorded what they were told, without both a named adviser and a reference. |
| Confirmation recorded | A named adviser, a day and a reference (a document number, the date of a mail) were recorded. |
| Review due | The review-by day the owner set has passed, or a setting of a connection has another value than when it was recorded or cannot be read now. Other decisions fall due by the day only. The state before it stays visible. |

A role such as "my accountant" names nobody, and aFina checks no credentials: a recorded confirmation is what the owner
told aFina. Without a record the decision is not verified as reviewed, which is shown as such. There is no default review
interval; a day is set by the owner. Records are kept in `afina_advice_notes`, are never changed (a withdrawal is a new
row) and are not touched by a run of the checks or a refresh. Recording needs `afina_manage`, names a decision and a connection as the list shows them, and changes no setting, no
answer of a check and nothing sent to a service. Keep customers' personal data out of the notes. A viewer, and an agent, see the state, the days and whether an adviser was
named and a reference given; the name and the notes are on the manager pages for those who manage.

Whoever works on a decision can ask the adviser named beside it with the question shown there, and run **Check again** or
test the connection for the technical side.

### Asking an accountant

The owner can put open decisions of one connection to a named accountant, without sharing the shop's administration. The
owner's side is the section *Questions to an accountant* on the *Setup* tab (in code: `Advice\Questionnaires`, through
`Operations::questionnaireAdmin()`). Choose a connection in the filter to see its requests and to ask; a request covers
one connection. Every step needs `afina_manage`:

1. **Draft.** Choose decisions that the professional review lists for the connection, the accountant's manager account
   (not the owner's own) and their name, and optionally the date the decision is meant to apply from with the business time zone. Anything
   else (another setting, another connection or business, a question that is not open) is refused.
2. **Preview and share.** The preview is exactly what the accountant will see: the question, its help, the choices and
   worked examples of the setting, and its current value with secrets masked. It carries no credentials, related settings,
   customers, orders or ids of other connections. Sharing takes the hash of the preview and a last day (30 days ahead unless
   another is given, at most 90 days ahead, until the end of that day in UTC). Sharing is refused when the draft or what it
   shows changed since the preview. When somebody changed the draft, preview it again. When a value or the text of a
   question moved since the draft was saved, previewing again does not help: it shows the draft as saved, and sharing it
   stays refused. Use *Change the questions* on the page (its questions are ticked already; one that is no longer
   open is not offered and drops out), which reads them anew, or draft a new request.
   Sharing records each decision as asked of the accountant, so the list shows *Awaiting response*.
3. **Answer.** Only the named account, signed in with `afina_advice_answer`, reads and answers it. Anybody else, also an
   administrator or another accountant with the link, is told it does not exist. An answer gives an explanation and may
   propose one of the offered values. It changes no setting and no record of advice. The same answer sent twice in a row is
   stored once; a new answer to the same question replaces the earlier one, also when it repeats an answer given before
   the one it replaces.
4. **Review.** A manager accepts or turns down each answer with a reason. To use a proposed value of a connection setting,
   they open the [settings preview](settings-history.md) of that answer and apply it with its token: the change carries the
   reason and the request. When the request names a date that lies ahead, the value is planned for it and the setting
   does not change before. Accepting without the token records the advice only.
   Either way the decision shows *Confirmation recorded* with the accountant's name and the request as its reference;
   unanswered questions stay *Awaiting response*.
   Whoever gave the answer cannot review it, also when their account manages aFina (`questionnaire_error`:
   `own_answer`); advice entered from outside aFina counts as the answer of the request's accountant. Another person
   who manages aFina decides.
   On the page an answer that waits shows the settings preview with two separate forms: *Accept and apply the value*, which
   is refused without the token of that preview, and *Accept the advice only*.
   An answer is reviewed once: of two managers deciding at the same time, the second is refused. The review and the
   advice record are written together. While an acceptance applies a setting it holds the answer, and other reviews are
   refused; if applying fails the answer is let go at once. An acceptance that stops half way holds the answer for 10
   minutes (600 seconds) from its start. The refusal says when accepting again is possible (`retry_at`, UTC) and what
   it does then: when the setting changed already, accepting again only finishes the existing acceptance with that
   change and applies nothing new, and the answer can no longer be turned down; when it did not change, accepting
   again starts anew. Nothing retries by itself: somebody accepts again.
5. **Undo.** `undoPreview()` shows what undoing an accepted answer would do, with a token; `undo()` with that token
   and a reason does it:
   - a value in force is **reverted**: the values from before the acceptance come back as a new version in the
     [settings history](settings-history.md) (`reverts` names the acceptance's change), and the accepted version stays
     in the history;
   - a value **planned** for a later date is **cancelled** in the settings history: nothing is applied, then or on
     its date;
   - when the setting was changed again after the acceptance (by a later change, or outside aFina), the preview names
     that change and the undo is refused: the later value is kept and never overwritten. Change the setting itself in
     the settings history if needed. A revert restores the whole connection setting, so an edit of any of its fields
     counts.

   The answer then shows *undone*, its advice record is withdrawn (the decision is open again, unless a later
   statement about it stands) and the [decision evidence](decision-evidence.md) records an activation `withdrawn`
   that withdraws the one before. These are written in one transaction after the setting change. Undoing again
   changes nothing; an undo that stopped after the setting changed is finished by undoing again, without a second
   change. An undone answer cannot be accepted again: ask again instead.

   An acceptance whose own worker outlived its hold can land its change after somebody else reviewed the answer. The
   answer then lists that change as `late_change`, and undo takes it back the same way.
6. **Disagree.** A manager can flag an accepted answer as one they disagree with, with a reason (`disagree()`). The
   flag is **not a reversal**: no setting, review or advice record changes and the answer stays accepted; the reply
   says so. To take a value back, undo the answer.

**What the section shows.** Each request with its state, accountant, last day and the numbers of answers received and
waiting for review; for the open one the questions as the accountant sees them, each answer with where it stands, and a log
of what happened with the actor ids, never the text of an answer. Opening it writes nothing.

Those with `afina_view` only get no form. They see each request's state, connection, last day and numbers of questions,
answers received and answers waiting; for an opened one also its reference and revision, the date it applies from, the
questions (setting, whom to ask, the question, its help, choices and examples, without the current value), for each
answer its number, question, state, source (the accountant, or entered by a manager), date, revision and whether it
proposes a value, and from the log each event's name, time, answer number and revision. They see no names or accounts,
explanations, current or proposed values, references to evidence, reasons or actors.

**Offline review.** A shared request can be exported for the accountant to read away from the site: *Open a page to print*
shows the questions as the accountant sees them and nothing else, and records that it was exported. Advice received that
way is entered by the owner with who gave it, the day and a reference, and is marked as entered by the owner, never as the
accountant's own answer.

**What closes or outdates it.** Revoking (with a reason) or the last day passing closes the request to the accountant at
once; answers received before stay for review. Questions nobody answered stop showing *Awaiting response* for that
accountant: at once on revoking, and for an expired request at the next `afina:settings:activate` run (every minute
through the scheduler, `Questionnaires::closeExpired()`). A question another open request still asks keeps waiting. When the owner changes the questions of a shared request it goes back to a
draft with a new revision, hidden from the accountant until shared again; an answer to the revision read before is refused,
and answers to questions that changed are outdated. An answer is outdated, too, when the setting moved or the question
changed since it was asked, when the checks no longer list the question, or when the connection is no longer in the same
environment and business; an outdated answer cannot be accepted. Requests, answers and every step (drafted, edited, shared, opened, exported, answered, outdated, accepting,
accept_failed, accepted, applied, planned, rejected, undone, disagreed, revoked, expired) are kept: answers and steps are
never changed.

Each answer, acceptance, refusal and applied value is also recorded as [decision evidence](decision-evidence.md): the
accountant's own answer apart from advice the owner entered, and the acceptance apart from the value put in force.

**Through an agent.** The [agent tools](mcp.md) `afina.advice.ask`, `afina.advice.answers` and `afina.advice.review` do steps
1, 2 and 4 for a manager with `afina_manage`, under the same rules. Every write needs `confirm=true`. `afina.advice.ask` with `action=subjects` lists
what a request may be about, so that an account with `afina_manage` alone can ask: `afina.setup.list` needs `afina_view`. Its `known` is false when the checks did not run or are out of date, so decisions may be missing. The owner may tell the
agent to skip the reason: none is stored then, while the page always asks for one. Accepting an answer that proposes a value
first gives the settings preview and applies it only with its token; recording the advice alone has to be asked for
(`advice_only`). The list names nobody; one request, asked for by its id, shows the names and texts, which then go to the
AI provider. No tool answers for the accountant, enters offline advice, edits or revokes a request, or undoes an answer.

**Undo and disagree on the Setup tab (steps 5 and 6).** An answer whose acceptance changed a setting has *Undo this
answer*: it shows what undoing does to the setting, asks for a reason and carries the token of what is shown. When that
is stale by the time of the click, nothing happens and the page shows a fresh preview. After a later edit of the setting
there is no button, only what blocks the undo. An accepted answer has *I disagree with this answer*, which says that it
changes no setting, and shows that the disagreement is recorded. It is offered once, and not after an undo. Both are for
people with `afina_manage`; those who only view aFina see neither.

The page where the accountant answers is not there yet: the kernel calls are.

| Who | Needs |
| --- | --- |
| Drafts, previews, shares, exports, revokes, enters offline advice, reviews, applies, undoes, flags a disagreement | `afina_manage` |
| Reads and answers | `afina_advice_answer` and being the named account |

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
- `booksZone` names the time zone you take days for the books in, see [A connection with a zone of its own](business-time-zone.md#a-connection-with-a-zone-of-its-own).
- `oneRoute` is `true` only when your package sends an order to exactly one of several accounts.
- The closure reads local data. It runs often, so it must not call the service.
- Permissions, switches and refunds come from the [capability declaration](accounting-capabilities.md#declaring-the-capabilities-of-a-package)
  and its live state.

A check that asks a service says what the answer rests on: `SetupResult::of($findings, $note, $evidenceAt, basis: SetupBasis::SERVICE)`, or `SetupBasis::SIMULATION` for a test or sandbox service. Without it, evidence reads as "not stated". Decisions you list as `OpenQuestion` for an accountant or tax adviser appear in the professional review list by themselves; no other change is needed, and an older package keeps working. A check of your own lists a decision the same way: give its finding the setting id as `subject:` and `who` as `SetupRole::ACCOUNTANT` or `TAX_ADVISER`; the connection is the scope's.

For a question of your own, implement `Setup\SetupCheck` and add it with `SetupChecks::add()`. Start its key with the name of the
package. Return `SetupResult::of($findings)`, or `SetupResult::inapplicable('…')` with the reason. A check that throws is
shown as unknown with the class of the error; the message is not stored. Texts are masked like error messages, but keep
customers' data and secrets out of them.
