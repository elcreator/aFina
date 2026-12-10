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

Coming soon: Quarantine: release an event with its reason; Retry through MCP with the destructive gate; Subject tools via MCP when enabled.
