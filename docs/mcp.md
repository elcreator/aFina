# AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) (`evolution-cms/emcp` 0.4, EVO 3.5.2+) installed, an AI agent
can look after the shop's integrations through `afina.*` tools on eMCP's `content` server (`mcp.server` in
`config/aFina.php`), acting as the manager whose token it holds: the identity is that manager, never an argument.
Without eMCP nothing of `src/Mcp` is loaded; `mcp.enabled = false` switches the tools off. The `afina` skill in
`skills/afina/` teaches the agent the diagnosis order and what it must not do.

Every tool checks the manager's permission itself, on top of eMCP's gate. Answers never contain credentials, webhook
secrets, connection settings, raw payloads, receipts, payment context or customer data; events are shown in the
observe view of the minimisation policy only. Refusals are eMCP `ToolError` results (`forbidden`, `not_found`,
`invalid`, `refused`, `ambiguous`, `afina.conflict`, `afina.operation_failed`, `afina.requeue_failed`, `afina.listener_failed`). Every change
needs a `reason`, recorded with the manager (`mcp:<user id>`) in `afina_delivery_actions`, the mapping metadata or,
for a deleted mapping, `afina_mapping_actions`. Like eMCP's gate, the Administrator role (1) passes the `afina_view`,
`afina_manage` and `afina_documents_view` checks without an explicit grant; `afina_refund` and `afina_capture` stay
explicit even for it.

| Tool | Kind | Permission | Gate |
|---|---|---|---|
| `afina.health` | read | `afina_view` | |
| `afina.connection.list` | read | `afina_view` | credentials only as yes/no |
| `afina.delivery.list` | read | `afina_view` | filters: order, status, consumer, code, event, lane; 50 per page |
| `afina.delivery.get` | read | `afina_view` | observe view of the event only |
| `afina.consumer.list` | read | `afina_view` | |
| `afina.mapping.list` | read | `afina_view` | with the keys deliveries failed on |
| `afina.payment.list` | read | `afina_view` | Finance tables; 50 per page |
| `afina.refund_request.list` | read | `afina_view` | Finance tables; waiting first, `old` past `finance.refund_request_old_days`; 50 per page |
| `afina.document.list` | read | `afina_view` | no recipient data, reasons or files; what was seen later in the service; `deadline` and `changed` filters; 50 per page |
| `afina.buyer_mail.list` | read | `afina_view` | the log of [e-mails to buyers](integration/buyer-mail.md): order, document or payment, sender, masked address, status and why one was not sent; no text, link or whole address; 50 per page |
| `afina.package_mail.list` | read | `afina_view` | the [e-mails other packages sent](integration/package-mail.md) through aFina, one entry per attempt: package, kind, order, reference, masked address and how it ended; `package`, `order` (or a reference), `status`, `environment`; no text, link, code or whole address; 50 per page |
| `afina.review.list` | read | `afina_view` | open operator reviews by source and code; 50 per source and page; with each review's `actions` and `closable_by`, and `links`, `deadline`, `overdue`, `consequence` and `pending` where it has them; an action with `allowed: false` needs the `permission` it names; with `source` and `case` one review instead: both sides, its `table`, all its `details` (50 per `details_page`) and what happened, without what people wrote in its history; the reason and evidence of `agent_decisions` need `afina_manage`; personal values are never shown; resolve and dismiss are manager-only; `open_ledgers`: the ledgers a person counts as [open until further notice](accounting-periods.md#open-until-you-say-otherwise); `earlier_captures`, with `source` `shop_manual_money`: payments [counted from a paid status](scommerce-adapter.md#checking-earlier-captures) that nobody checked, 20 per page (`captures_after`) |
| `afina.setup.list` | read | `afina_view` | the technical setup checks and the state of professional review of decisions, side by side and never added up: each check has its answer, what it rests on (`basis`: local, simulation, service or not stated), `ran_at`, `evidence_at` and whether it is out of date; each decision has its state, scope, day and review-by day. The adviser's name and the owner's notes are on the manager pages only; reads stored answers, runs no check, calls no service. See [Setup checks](setup-checks.md#technical-checks-and-professional-review) |
| `afina.obligation.list` | read | `afina_view` | what still has to happen on the accounting side, by source, with `state`, `entity`, `connection`, `environment`, `order`, `period` and `code` filters; 50 per source and page; amounts need `afina_documents_view`; who fulfilled a duty by hand and what they wrote is shown on the manager pages only; no customer data. See [Obligations](obligations.md) |
| `afina.operation.list` | read | `afina_view` | |
| `afina.scommerce.payment_method.list` | read | `afina_view` | sCommerce payment bridge active |
| `afina.consumer.pause` | write | `afina_manage` | history lane only |
| `afina.consumer.resume` | write | `afina_manage` | |
| `afina.delivery.retry` | write | `afina_manage` | one delivery: waiting, dead or ignored; idempotent |
| `afina.delivery.retry_by_code` | write | `afina_manage` | by error or park code; consumer, environment, subject |
| `afina.delivery.wake` | write | `afina_manage` | by `subject` (and `consumer`), or the parked ones of one `consumer` (and `connection`), 500 per call |
| `afina.mapping.save` | write | `afina_manage` | replacing needs `expected_revision`; refused for a domain its connector declares an [accounting decision](integration/accounting-erp.md#mappings-only-people-decide) |
| `afina.setting.preview` | read | `afina_manage` | what a set of `settings` (or a `revert`) would change and who is affected; `effective_on` with `time_zone` for a later day; returns the `token` |
| `afina.setting.history` | read | `afina_manage` | latest changes, one `change` with its versions, or the versions of one setting; no secrets |
| `afina.profile.list` | read | `afina_manage` | [approved settings profiles](setting-profiles.md): the profiles, one version (`ref`) with its flags and events, or the approvals that covered a `setting` at `at` or for a `revision`; no secrets and no names of approvers |
| `afina.advice.answers` | read | `afina_manage` | the [requests put to an accountant](setup-checks.md#asking-an-accountant) and their answers with status, `can_review`, `hold` and the proposed value (secrets masked), without names and texts; `connection`, `environment`, `waiting`, `page`, `limit`; with `request` that one request with its questions, names, explanations and reasons |
| `afina.setting.apply` | write | `afina_manage` | the previewed `settings` and `token`; `confirm=true`; `reason` optional; not `buyer_mail`, `buyer_mail_template` and `business_zone`, which people change; wakes nothing, see [Versions of settings](settings-history.md#the-manager-and-agent-tools) |
| `afina.setting.plan` | write | `afina_manage` | as apply, for `effective_on` in `time_zone` (an IANA name, never guessed) |
| `afina.setting.cancel` | write | `afina_manage` | a planned change or one that needs a decision; `confirm=true`; `reason` optional |
| `afina.setting.revert` | write | `afina_manage` | takes a change back as a new version; `change`, `token` of its preview, `confirm=true`; `reason` optional |
| `afina.operation.run` | write | `afina_manage` | plus `afina_refund` / `afina_capture`, the destructive scope and `confirm=true` for money; see below |
| `afina.scommerce.payment_method.add` | write | `afina_manage` | sCommerce payment bridge active; live connection |
| `afina.connection.save` | write; delete and secrets destructive | `afina_manage` | secrets only with `mcp.connection_secrets`; `confirm=true` for delete and secrets |
| `afina.connection.test` | write (status) | `afina_manage` | |
| `afina.connection.list_choices` | read | `afina_manage` | values the provider offers for a field with `choices_after_connect`; connection not pending_auth or disabled |
| `afina.scommerce.backfill.get` | read | `afina_view` | sCommerce order adapter active |
| `afina.delivery.ignore` | destructive | `afina_manage` | `confirm=true` |
| `afina.mapping.delete` | destructive | `afina_manage` | `expected_revision`, `confirm=true`; refused for a domain its connector declares an [accounting decision](integration/accounting-erp.md#mappings-only-people-decide) |
| `afina.scommerce.backfill.run` | destructive | `afina_manage` | sCommerce order adapter active; `reason`, `confirm=true` (not for `dry_run`) |
| `afina.refund_request.approve` | destructive, money | `afina_refund` | `confirm=true`; `amount_minor` at most the requested amount; repeats the same refund |
| `afina.payment.cancel` | read | `afina_view` | always refused, changes nothing: only a person with `afina_capture` ends a payment, in the Payments tab; the name is kept so that clients do not break |
| `afina.external_money.report` | destructive, money | `afina_capture` | a payment, credit or write-off seen in an accounting service no package reads, for one order: `connection` or `service`, `kind`, `remote_id`, `amount` (decimal string), `currency`, `occurred_on`, `evidence`, `order`, `confirm=true`; `organization`, `reference` and `reason` optional (omit one when the owner skips it). Adopted only when the order is bound and owes exactly that, otherwise the `external_money` review; the same id again changes nothing ([details](external-money.md#reported-by-a-person)) |
| `afina.refund_request.reject` | destructive | `afina_refund` | `reason`, `confirm=true` |
| `afina.review.act` | destructive | `afina_manage` | one of the review's `actions`; `inputs` (values by key for the action's `inputs` fields); an action with `preview: true` first with `preview=true`, which changes nothing and needs no `confirm`, then with the `preview_token` it gave and the same `inputs`; one with `people_only: true` is never run, a person runs it in the manager (preview it only if it also has `preview: true`); may answer with a `notice`, which may have a `link` to a screen of the manager; what it decides about a posting stays under [Decided by agents](accounting-periods.md#decided-by-agents) until a person confirms or undoes it, and an adjustment is held first; posting on the original day, and any decision about a posting once a person undid an agent's there, are [for people only](accounting-periods.md#who-may-decide); `confirm=true`; `reason` optional (omit it when the owner skips it) |
| `afina.review.propose` | write | `afina_manage` | a review with `takes_proposals: true`: `source`, `id`, `action`, `reason` (required, at most 300 bytes); shown to the person who decides, replaces the proposal before, decides nothing |
| `afina.buyer_mail.propose` | write | `afina_manage` | asks a person to send an e-mail to a buyer again: `id`, `reason` (required, at most 300 bytes); shown in Reviews, replaces the proposal before, sends nothing |
| `afina.obligation.fulfil` | write | `afina_manage` | records that a person did an outstanding duty by hand: `source`, `ref`, `confirm=true`; `reason` and `evidence` optional (omit one when the owner skips it; stored as none); writes nothing to any service |
| `afina.obligation.reopen` | write | `afina_manage` | takes that statement back: `source`, `ref`, `confirm=true`, `reason` optional |
| `afina.advice.record` | write | `afina_manage` | records what the owner says about advice on a decision: `subject` and `connection` as `afina.setup.list` shows them, `answer` (`asked`, `advised` or `withdraw`), `confirm=true`; `on`, `adviser`, `evidence`, `note` and `review_by` only as the owner gave them (omit one when the owner skips it). The state follows from what is given; nothing is sent to a service and no setting or check changes |
| `afina.advice.ask` | write | `afina_manage` | `action=subjects` (optional `connection`) lists the connections with open decisions, with the ids and labels a draft takes, also for an account without `afina_view` (`known` false: the checks did not run or are out of date, so some may be missing); `action=draft` (`connection`, `subjects`, `recipient_user_id`, `recipient`, optional `effective_on` with `time_zone`) stores a request and answers with its preview and `hash`; `preview` (`request`) shows it again; `share` (`request`, `hash`, optional `expires_on`, 30 days by default and at most 90) lets the accountant read it; `confirm=true` for draft and share; `reason` optional. Sends no message and changes no setting |
| `afina.advice.review` | write | `afina_manage` | `answer`, `decision` (`accept` or `reject`), `confirm=true`, `reason` optional (omit it when the owner skips it; stored as none). Accepting an answer that proposes a setting value first answers `done: false` with the settings preview, then applies or plans it with the preview's `token`; `advice_only=true` records the advice and changes no setting. Refused for a stale token, an outdated answer and an answer of the token owner's own account; `retry_at` when another acceptance holds the answer |
| `afina.subject.find` | read, personal data | `afina_manage` | `mcp.subject_tools` |
| `afina.subject.export` | read, personal data | `afina_manage` | `mcp.subject_tools` |
| `afina.subject.erase` | destructive, personal data | `afina_manage` | `mcp.subject_tools`, `confirm=true` |
| `afina.subject.review.list` | read, personal data | `afina_manage` | `mcp.subject_tools`; one page of review rows (id and reason) |
| `afina.subject.review.get` | read, personal data | `afina_manage` | `mcp.subject_tools`, `reason`; only a listed row; its content goes to the AI provider; returns its `version`, none when the content is cut (`truncated`) or partly masked (`masked`) |
| `afina.subject.review.keep` | write, personal data | `afina_manage` | `mcp.subject_tools`, `erasure`, `reason` |
| `afina.subject.review.erase` | destructive, personal data | `afina_manage` | `mcp.subject_tools`, `erasure`, `version` (refused if the row changed since it was read, or is cut over MCP: decide it in the console), `reason`, `confirm=true` |

Write tools need eMCP's write tools enabled and the `mcp:write` scope; destructive ones also the destructive switch
and `mcp:destructive`. On an eMCP too old to gate writes they are refused.

**Spending.** `afina.refund_request.approve`, and `afina.operation.run` for an operation that writes money, except a capture, can pay money out. With an eMCP that has `SpendsMoney`, such a call also needs `security.enable_spend_tools` (**Allow tools that spend money**, off by default) and the `mcp:spend` scope, which no older token has: turn it on and issue a new token. An older eMCP asks for the other scopes only.

The refund request decisions are separate tools so that the list stays read-only: an agent with only `afina_view` reads
requests, and approving or rejecting one needs `afina_refund`, the destructive scope and the owner's confirmation.
Every decision is logged as `aFina refund request decision`.

`afina.connection.save` is a write tool whose `delete` (and any call carrying secrets) is destructive: such a call
also needs eMCP's per-call permission (`CallPermissions::destructiveAllowed()`: destructive tools enabled and
`mcp:destructive`) and `confirm=true`. **Agents enter no secrets by default:** a call with `credentials` is refused,
nothing is saved, and the answer says where the owner enters them (manager, `afina:connection:credentials --stdin`,
or `credentials_env` in config). Setting `cms.settings.aFina.mcp.connection_secrets` to `true` lets agents send
them; they then pass through the AI provider. Every change is logged as `aFina connection change` (actor, action,
connection, secret field names, reason, outcome), never a value.

`afina.operation.run` starts a registered connector operation only if its package registered a runner for it in
`Operations\OperationHandlers` (an `OperationHandlerInterface`); listed operations without one are refused. Read and
normal-write operations need `afina_manage`. A `FINANCIAL_WRITE` operation declares the money it moves (`money` is
`refund` or `capture`, see [the connector manifest](integration.md#the-connector-manifest)) and needs `afina_refund` or
`afina_capture` to match; the name or scope plays no part. Money operations without a declared kind, irreversible
operations and checkout-only scopes are refused. A money operation is a destructive call: eMCP must allow
destructive tools for the caller (`security.enable_destructive_tools` and `mcp:destructive`), otherwise it is
`refused`; normal writes keep the write gate. It also needs `confirm: true`: called without it, the
answer is `invalid` with `errors.confirm`, and its message says what would run (money kind, operation, scope and the
arguments in full, with secret-named fields masked), so the agent can ask the owner first. Arguments over 1000 bytes
of JSON cannot be shown whole and are refused (`refused`), even with `confirm: true`. The handler gets a
`LocalAuthorization` with the manager and the reason.

**Personal data tools are off by default.** Setting `cms.settings.aFina.mcp.subject_tools` to `true` (in the site's
`core/custom/config/cms/settings/aFina.php`; there is no settings screen; see the [Configuration reference](configuration.md)) registers `afina.subject.find|export|erase`, which wrap `afina:subject:find|export|erase`. Turning it on
sends customers' personal data to the AI provider behind the agent. aFina does not check whether you may share it: ask
your data-protection adviser on which basis, and under which contract with that provider. While it is off the
tools are not listed and a direct call is refused. Every
call is logged (`aFina MCP subject tool`: tool, actor, a hash of the subject reference, reason, outcome), never the
data itself. The hash is an HMAC keyed with the aFina secret (`AFINA_SECRET` or `core/custom/afina.secret`), so small
customer ids cannot be found by hashing guesses; it changes when the secret is rotated, and without a secret the
tools refuse.

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [The stack's tools for AI agents](videos.md#the-stacks-tools-for-ai-agents)
- [A manager token cannot write](videos.md#a-manager-token-cannot-write)
- [No secrets in agent answers](videos.md#no-secrets-in-agent-answers)
- [The destructive gate](videos.md#the-destructive-gate)
