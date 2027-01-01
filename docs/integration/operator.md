# Operating aFina

## Who this is for

Site operators and developers who keep aFina running: the manager module, AI agents over MCP, quarantined receipts, retries and background jobs.

## Steps

1. Add tools of your own next to the `afina.*` ones: [Manager and AI agents (MCP)](#manager-and-ai-agents-mcp).
2. Run slow work in the queue: [Background jobs](#background-jobs).
3. Release a quarantined receipt and retry a delivery: [Quarantine of unmatched receipts](../finance.md#quarantine-of-unmatched-receipts) and [Delivery to consumers](../delivery.md).

## Background jobs

For work that is not a reaction to one event (polling, reconciliation, a slow import), use the task queue. Register a
handler type with `Jobs\JobHandlerRegistry` in `register()`, in every process that enqueues or drains it, and enqueue
work through `Jobs\TaskQueue`:

```php
<?php

use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\TaskQueue;

final class ReconcileHandler implements JobHandlerInterface
{
    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        foreach ($this->pages($request->payload['connection_id']) as $page) {
            if ($runtime->cancellationRequested()) {
                // Any outcome but success ends a cancelled job as `cancelled`.
                return JobOutcome::retry('Cancelled by request.');
            }

            $this->reconcile($page);
            $runtime->heartbeat();
        }

        return JobOutcome::succeeded();
    }
}

// In register(), through the whenResolved() helper:
$this->whenResolved(JobHandlerRegistry::class, static fn (JobHandlerRegistry $jobs) => $jobs->register('aexample.reconcile', ReconcileHandler::class));

// Anywhere later:
app(TaskQueue::class)->enqueue(new JobRequest(
    type: 'aexample.reconcile',
    schemaVersion: 1,
    payload: ['connection_id' => $connectionId],
    context: new ExecutionContext('aexample', $connectionId, $environment),
    deduplicationKey: "reconcile:{$connectionId}",
));
```

`php artisan afina:jobs:drain` runs the jobs and is already on the CMS scheduler. A job can run again after a lost
lease, so its effects must be idempotent. The handler honours `RetryableIntegrationException` and
`PermanentIntegrationException` like a subscriber does. See [Background jobs](../operations.md#background-jobs).


## Manager and AI agents (MCP)

aFina's manager module and its `afina.*` MCP tools already show your consumers, deliveries with your remedies and
mappings; the tools also list operations. Most packages need no screen of their own for that.

To give AI agents tools of your own next to `afina.*`, follow aDolibarr and aVoucher:

- **Soft dependency.** In `boot()`, register a tool provider only when eMCP is installed, after
  `Elcreator\aFina\Mcp\Compat::ensure()`, so your tool classes load on an older eMCP too:

  ```php
  <?php

  $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

  if (interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') && class_exists($registry)) {
      \Elcreator\aFina\Mcp\Compat::ensure();
      $this->app->make($registry)->register(new Mcp\ToolProvider());
  }
  ```

- **Same server.** Your `ToolProvider::server()` returns `cms.settings.aFina.mcp.server` (default `content`) unless
  your own config names another, so the agent finds your tools beside aFina's.
- **Same gates.** Each tool implements eMCP's `RequiresPermission` and `HasDefinitionRevision`, returns
  `Permissions::VIEW` or `Permissions::MANAGE`, and checks the permission again in its own code with
  `Access::current(Access::MCP)->require(...)`. Tools that change something implement `WritesSite` (and
  `DestructiveSite` when irreversible), call the write gate (`Mcp\CompatWriteGate`) before the change, require a
  `reason` and record the actor as `mcp:<user id>`.
- **Same answers.** Wrap the work in `AfinaTool::respond()`, so refusals become the same `ToolError` results as
  aFina's. Never return credentials, connection settings, raw service answers, delivery error texts or customer data.
  Show a failure by its code and its translated remedy (`Delivery\Remedy::text()`).
- **A skill.** Ship a `skills/<package>/SKILL.md` that tells the agent the diagnosis order, like aFina's
  `skills/afina/`.

aDolibarr's `Mcp\Operations` keeps the logic free of eMCP and Laravel MCP, so permissions and answer shapes are
tested in the ordinary suite. See [Manager module](../manager.md#manager-module) and
[AI agents (MCP)](../mcp.md#ai-agents-mcp).

## Operator reviews

A case that needs a person (a possible duplicate refund, a refund without an invoice) should not sit unseen in your
own table. Implement `Review\ReviewSource` and register it; aFina then lists the open items in the module's
**Reviews** tab, mails the operator a daily digest and reports them in `afina.health` (`reviews_open`) and
`afina.review.list`. The source is optional: a package without one works as before, and aFina never touches your tables.

```php
$this->app->make(\Elcreator\aFina\Review\ReviewSources::class)->add(new MyReviewSource());
```

- `key()` is 2 to 32 lower-case letters, digits and underscores; `label()` is a translation key of your package or
  plain text.
- `openCount($since)` counts open items, only those created at or after `$since` when given (the digest asks with
  the last digest time and with "now minus `reviews.overdue_days`").
- `open($page, ['code' => ...])` returns `ReviewItem`s, oldest first, at most `ReviewSource::PAGE_SIZE`: a stable
  `code`, a `subject` id such as `order:42`, `createdAt`, a one-line `title`, the finished `remedy` text in the
  operator's language and a few safe `details`. No customer data and no secrets; aFina cuts and scrubs the text
  anyway.
- `resolve($id, $actor, $reason)` and `dismiss(...)` close an item and record the actor (`manager:<id>`) and the
  reason in your table. Throw `ReviewException` when the item is unknown or closed already.

### Review actions

When a review is a choice between named decisions, or must not close without one, also implement the optional
`Review\ResolvesWithAction` (it extends `ReviewSource`, so the registration stays the same):

- `ReviewItem` takes two more optional arguments: `actions`, a list of `ReviewAction` (or
  `['key' => ..., 'label' => ..., 'confirm' => ...]`), at most 10; and `closableBy`, `ReviewItem::CLOSABLE_ANY`
  (default) or `ReviewItem::CLOSABLE_ACTIONS_ONLY`. A key is 1 to 64 ASCII letters, digits, dots, dashes and
  underscores; a label (and the optional `confirm` warning shown before the action runs) is a translation key of
  your package or plain text. `actions_only` needs at least one action. A non-empty `confirm` warning, or
  `'confirm' => true` (or `new ReviewAction(..., needsConfirm: true)`) without a text, flags the action as one that
  always needs a confirmation.
- `find($id)` returns the open item as `open()` lists it, or null. aFina calls it before every Resolve, Dismiss and
  action and decides from it, never from the posted form.
- `resolveWith($id, $action, $actor, $reason)` applies the decision, records actor, action and reason, and usually
  closes the item. Throw `ReviewException` when it cannot.

- An action may ask the operator for values first: `new ReviewAction(..., inputs: [...])` takes up to 8 `ReviewActionInput`
  (or arrays with `key`, which starts with a letter, `type`, `label`, `required`, `options`, `help`, `max_length`). Types are `text` (no control
  characters, 200 characters unless `max_length`), `enum` (one of `options`), `date` (a real `YYYY-MM-DD`), `country` (a list of
  countries by name; the value is the two-letter code), `bool` and `number`
  ([below](#previews-tables-and-notices)).
  Implement `Review\ResolvesWithActionInputs` too: aFina then calls `resolveWithInputs($id, $action, $actor, $reason, $inputs)`
  for actions that declare inputs (`resolveWith()` still serves the others). `$inputs` holds only the declared keys that
  were filled in, already checked for shape; an unknown key, a missing required one or a wrong value is refused before
  your source is called. Whether a value makes sense (a date not in the future, an allowed channel) is yours to decide:
  throw `ReviewException`, which becomes a conflict. aFina logs the keys, never the values. A source without
  `ResolvesWithActionInputs` does not show or accept such actions.

- `new ReviewAction(..., permission: 'afina_refund')` names a manager permission the action needs besides `afina_manage`.
  aFina checks it before your source is called and shows who lacks it the action without its form (`allowed: false` for agents).
- `ReviewItem` also takes `links` (up to 6 `ReviewLink`), `deadline` (the last day, `YYYY-MM-DD`), `consequence` (what
  happens until somebody decides) and `pending` (what was decided already and waits). All are only shown.
- Put the version of your row into the id, such as `17.4`, when a case can change while a page shows it: `find()` then
  knows no old id, and a stale page or a form sent twice decides nothing.
- Implement `Review\ShowsReviewCase` for a page of one review with the values of both sides and its history. aFina passes
  `$personal` as true only for a manager with `afina_documents_view` who asked for it; never store or log those values.

### Previews, tables and notices

Each of these is optional, and a source without it works as before. They came after aFina 0.1.85. A package that also runs
on an older version asks first; `people_only` above all, because an older aFina ignores it in an array and refuses it as a
named argument:

```php
$peopleOnly = defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true);
```

The features are `preview`, `table`, `paged_details`, `number_input`, `notice`, `people_only`, `proposals`, `written_details` and `notice_link`.

**Preview.** `new ReviewAction(..., preview: true)` is shown before it runs. Implement `Review\PreviewsReviewAction`:

```php
public function previewAction(string $id, string $action, string $actor, array $inputs): ReviewPreview
{
    $split = $this->splits->calculate($id, $inputs); // throws ReviewException when the inputs do not add up

    return new ReviewPreview(
        "A credit note of {$split->total} EUR is created.",
        new ReviewTable(['aExample::global.line', 'aExample::global.credit'], $split->rows()), // [['Shoes', '60.00'], ...]
        version: $split->revision, // what else it rests on; never shown
    );
}
```

- aFina checks the inputs as for the action, shows the text and the table, and gives a token bound to the source, the
  review, the action and the inputs. The action runs only with it. Right before that aFina asks for the preview again and
  refuses a token for other inputs, or one whose text, table, `version` or warning is not the same any more.
- A preview changes nothing, calls no service and reads the same for the same state: no current time, no random order.
  It needs no reason and no confirmation; the action still does.
- The state can move between that check and your action, so check it again under your own lock. With
  `ResolvesWithNotice` the decision carries the preview the person accepted.
- A source without the interface does not show or accept such an action.

**People only.** `new ReviewAction(..., peopleOnly: true)`, or `CaseAction::settle(..., peopleOnly: true)` for a
[difference](../reconciliation.md#decisions-of-a-package), is for what an agent must not do by itself, such as confirming
a credit note. `afina.review.list` shows it with `people_only: true` and `afina.review.act` refuses to run it, whatever is
confirmed. An agent can preview it only if it also has `preview: true`. The manager runs it like any other action.

**Proposals.** Implement `Review\TakesProposals` to let an agent propose one of the actions with a reason
(`afina.review.propose`; the review then has `takes_proposals: true`). `propose()` keeps it beside the open review, in place of the
one before, and your source shows it in the item's `details`. It must not close the review, publish an event or change anything
booked.

**Written details.** `new ReviewItem(..., written: ['reason', 'evidence'])` names the details that hold what people or agents
wrote. Their values need `afina_manage`; an account with `afina_view` alone, or its agent, sees only that they exist.

**Number.** `new ReviewActionInput('amount', 'number', 'aExample::global.amount', true, scale: 2, min: '0.01', max: '99.90')`.
The value reaches you as a decimal string with exactly `scale` decimals (`12.5` becomes `12.50`); without a scale it takes up
to 12 and keeps them as typed. More decimals are refused, never rounded, and so are a comma, an exponent and a float.

**Notice.** Implement `Review\ResolvesWithNotice` to tell the person something after the action. aFina then calls
`resolveWithNotice()` for every action, in place of `resolveWith()` and `resolveWithInputs()`:

```php
public function resolveWithNotice(ReviewDecision $decision): ?ReviewNotice
{
    $adopted = $this->adopt($decision->id, $decision->inputs, $decision->actor, $decision->reason);

    return $adopted->matched ? null : new ReviewNotice(ReviewNotice::WARNING, 'aExample::global.refund_not_matched');
}
```

The level is `success`, `info` or `warning`. The manager sees the notice once after the redirect, and an agent gets it as
`notice` in the answer. No customer data in it.

A notice may link to the screen where the work goes on (feature `notice_link`), such as the correction to settle next:

```php
return new ReviewNotice(ReviewNotice::INFO, 'aExample::global.credit_recorded',
    ReviewLink::screen('aExample::global.settle_it', 'documents', ['number' => $number], 'correction-' . $correctionId));
```

The target is a tab of aFina (`ModuleController::TABS`), filters of that tab (`ModuleController::FILTERS`) and an anchor. Any other
address, another package's tab too, is refused with an `InvalidArgumentException`, so build the notice before the decision is
stored. The link only opens a page. An agent gets it as `link` (`label`, `url` from the module's root) of the `notice`.

**Table.** `new ReviewCase($item, table: new ReviewTable($columns, $rows, $title))` shows plain rows, such as the lines of an
invoice, on the page of the review and in `afina.review.list` with `case`. A row has a cell for every column, a string or
null. Cells are masked and cut like details; 200 rows are shown and the rest is counted.

**More details.** `new ReviewItem(..., pagedDetails: true)` takes up to 1000 details. Lists show the first 20 and say how many
more there are; the page of the review and `afina.review.list` with `case` show all, 50 at a time. It needs
`ShowsReviewCase` or `ResolvesWithAction`. Without `pagedDetails` everything after the first 20 is dropped, as before.

For differences to an accounting system use [Reconciliation](../reconciliation.md#decisions-of-a-package), which does all of this.

aFina shows each action as a button in the Reviews tab and offers it to agents as `afina.review.act`; both need
`afina_manage` and a confirmation; the manager also needs a reason (and with the setting `reviews.confirm_all_actions`
set to `false` it asks for a confirmation only on flagged actions, refusing a flagged one posted without it; the default
`true` asks on every action; `afina.review.act` always needs `confirm=true`), while an agent may omit it when the owner skips it (your source then gets `''`). It refuses an action the item does not list, and Resolve or Dismiss of
an `actions_only` item (in the manager, through MCP and through `Admin\Operations`), without calling your source.
The digest adds how many open items of the source offer a decision. A source without the interface keeps working as
before: actions and `closableBy` on its items are ignored.

Examples: a possible duplicate refund offers `duplicate` and `both_real` instead of reading Resolve and Dismiss
through the remedy text; a Peppol invoice without a reachable recipient is `actions_only`, so it closes only through
the hold or consent decisions the package records.

Reading needs `afina_view`; Resolve, Dismiss and actions need `afina_manage`, a reason and a confirmation, and
an action may name one more permission. The digest goes to `operator_email` (empty: none) once a day at `reviews.digest_at`, when something is
new since the last digest or has been open longer than `reviews.overdue_days`; it has counts per source and a link,
nothing else. Needs the CMS scheduler (`schedule:run`) like the other aFina commands.

## Reference

- [Manager module](../manager.md#manager-module)
- [AI agents (MCP)](../mcp.md#ai-agents-mcp)
- [Permissions](../permissions.md)
- [Background jobs](../operations.md#background-jobs)

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](../videos.md):

- [Connections without secrets](../videos.md#connections-without-secrets)
- [The shop manager](../videos.md#the-shop-manager)
- [Role permissions](../videos.md#role-permissions)
- [The stack's tools for AI agents](../videos.md#the-stacks-tools-for-ai-agents)
- [Shop health](../videos.md#shop-health)
- [Retry with a reason](../videos.md#retry-with-a-reason)
- [Payments of an order (MCP)](../videos.md#payments-of-an-order-mcp)
- [A manager token cannot write](../videos.md#a-manager-token-cannot-write)
- [No secrets in agent answers](../videos.md#no-secrets-in-agent-answers)
- [The destructive gate](../videos.md#the-destructive-gate)
- [History pause by an agent](../videos.md#history-pause-by-an-agent)

Coming soon: Quarantine: release an event with its reason; Retry through MCP; Subject tools via MCP when enabled.
