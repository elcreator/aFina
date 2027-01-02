# Connections and secrets

## Creating connections

A connection is one account at one service (provider, environment, account key). Its fields come from the
provider's manifest: a connector's public and secret settings (`ConnectorManifest`), a payment provider's config
schema (`ProviderManifest`, `secret` fields). Every way of creating one goes through `Connections\ConnectionManager`,
so the rules are the same everywhere:

- Settings are checked against the schema: unknown fields, wrong types (`string`, `text`, `int`, `bool`, `enum` /
  `select`, and the structured `list` and `object`) and missing required settings are refused and nothing is stored.
  A structured setting is a JSON array or object (JSON text in forms and `--config`), typed item by item and key by key
  by its schema, at most 16 KiB; an empty one counts as left out. A provider's package may also refuse settings
  before they are stored (`ValidatingConnectionSource::validate()`); the answer names each field it objects to. Secret fields go to the encrypted
  credentials only; one passed as a setting is refused. A secret is never shown again, logged or answered.
- After each change the connection is checked where its provider can (a payment provider's `health()` through
  `ConnectionTester`, a connector's `health()`; its `status` or `ok` decides) and the outcome sets the status:
  `active`, `degraded`, `needs_reauth` or `error` with the reason. While a required setting or secret is not stored
  and the check fails, it is `pending_auth` with what is missing (the check still runs: a package may take a secret
  from elsewhere, such as an environment variable it names in its own settings). A check never changes a disabled
  or paused connection. When the credentials are replaced while a check runs, its outcome is dropped and the
  connection is checked once more with the new ones. A connector's `checks` (for example the webhook URL to enter at the service) are kept with
  the check and shown as *Check details* on the connection's Edit panel and in `check.checks` / `last_check.checks`
  of the MCP answers (at most 20 scalar values, secret-like text masked). A value under a secret-like key
  (`token`, `api_key`, `password`, `secret`, `auth`, ...) is masked whole unless it is a flag, empty or a status word
  such as `ok`, `missing`, `invalid` or a check status.
- *Edit* shows the **webhook address** of the connection with a *Copy* button as soon as the connection exists, for
  payment providers with webhooks and for connectors that registered a webhook verifier, whatever the status and also
  for connections managed in config. Below it are the events to subscribe to, where the package names them
  (`Webhooks\NamesWebhookEvents`). aFina registers no webhook at the service. The address starts with
  `scommerce.site_url`, else the CMS `site_url`; when neither is an absolute http(s) address, the page names the setting
  to fill in and shows no address. The agent tools do not answer with the address.
- A package whose service tells bare days may ask for the [time zone it works in](provider-time-zones.md) (`time_zone`).
- Settings a package stored itself outside its schema are kept as they are by every update, config sync included.
- A field bound after connect (`boundAfterConnect`, such as the organization chosen after OAuth) is filled in by the
  package later, so it is never required up front; config sync never overwrites a stored value of it.
- A source may implement `LinkingConnectionSource` to link a connection, and the documents recorded under it, to the
  service's own web app. The Connections and Documents tabs show them to anyone who may see the tab; the service asks for
  its own login. Addresses are computed from stored data, `https://` only.
- A string field bound after connect may also set `choicesAfterConnect`: the package's source implements
  `ChoicesProvidingConnectionSource::fieldChoices()` and aFina lists the provider's values in the edit form (a select;
  the stored value stays selectable, marked when unlisted) once the connection is not `pending_auth` or `disabled`.
  A failing provider shows the reason as text instead and breaks nothing. A changed value saved from the screen, the
  console or the agent tools must be one of them; a provider that cannot be asked refuses the change, and creating
  a connection takes no such value. An unchanged value is saved without asking, and config sync never asks.
  `afina:connection:choices <id> <field>` and the `afina.connection.list_choices` tool list the values read only.
- A schema may declare the form of its account keys (`accountPattern`, described by `accountHelp`) and a string field
  the form of its value (`pattern`, settings and secrets alike). Every create refuses a key or value out of that form
  (`invalid` with the field `account`, `config.<key>` or `credentials.<key>`; a secret is never echoed), and so does
  `bindAccountKey()`; an empty key of a deferred account stays provisional. The manager form gives the pattern to the
  browser and shows the help, so a typo is caught before posting. The key a config entry's connection has already is
  kept even when the form was declared later.
- The add form marks every field as required or optional and insists on required secrets as well. A value known only
  once the connection exists (`afterCreate`, such as the signing secret of a webhook whose address holds the
  connection's id) is disabled there and entered with *Edit*. The console and the agent tools may leave any secret for
  later; they answer with what is missing.
- A schema may name the setting that is the account itself (`accountField`, such as a Stripe account id): a new
  connection takes its account key from it, the form asks once, another account key is refused, and the setting is
  fixed afterwards. Likewise a payment provider's own `environment` setting is filled in from the connection's.
- Every change, create and enable makes the parked deliveries of the connection's consumers due at once, and those of
  consumers bound to no connection in its environment (`DeliveryOperations::wakeParked()`): a fixed connection may be
  what they wait for.
- Disabling and enabling only move the status, like `transitionStatus()`: the reason given is kept with the status
  and `config_revision` stays, so a form open meanwhile still saves; saving it keeps the status as it is then. An
  `expected_revision` given to disable or enable is compared under the same row lock as the status move.
- Deleting is refused while the connection's consumers have waiting deliveries, an operation on it is not settled (a payment provider's health check, which only reads, does not count),
  payments refer to it, external references link its records to the service's, or a poller holds its checkpoint
  lease; disable it instead. External references are never removed by a delete, so a connection that has synced
  records cannot be deleted at all: a new connection would not find them and could create the records again. A
  delete removes the connection's checkpoints with it. Its mappings stay (mappings are never deleted, only
  tombstoned) and so do its webhook receipts (hash and size; a stored body goes once settled or after
  `webhooks.body_retention_hours`; a queued one is quarantined as
  `no_connection`); nothing reaches either through the deleted id.
- Connections managed in config are read-only in the manager, the console and the agent tools.

Packages that are neither connectors nor payment providers declare their connection kinds with a
`Connections\ConnectionSource` (schemas, check, delete blockers); see
[Connection kinds of other packages](integration/accounting-erp.md#connection-kinds-of-other-packages) in the integration guide.

**Manager.** Modules > aFina > Connections > *Add connection*: pick a provider, fill in its form, *Create and check*.
*Edit* changes settings, replaces secrets (the field only says whether one is stored; empty keeps it), checks,
disables, enables or deletes. Needs `afina_manage`.

**Config.** `cms.settings.aFina.connections` lists connections kept in the site's config, applied by
`php artisan afina:connections:sync` (by hand or from the deploy script; it is not scheduled):

```php
'connections' => [
    ['key' => 'erp-main', 'provider' => 'dolibarr', 'type' => 'erp', 'environment' => 'live', 'account_key' => 'acme',
     'config' => ['base_url' => 'https://erp.example.com'], 'credentials_env' => ['api_key' => 'DOLIBARR_API_KEY']],
],
```

Secrets are named by environment variable only and read when the sync runs; an unset variable keeps the stored
secret and is reported by name. A new key creates the connection, a changed entry or secret updates it, an entry
that is gone disables its connection with the reason `removed_from_config` (never deletes it), and an entry that
returns takes it back by a status move, `config_revision` unchanged. Only connections of the providers that have
entries in the list are disabled, so removing the last entry of a provider needs
`php artisan afina:connections:sync --provider=<id>`; `--provider` (repeatable) also applies only the entries of
those providers and reports the others as `skipped`. A package that declares connections in its own config runs
`ConnectionConfigSync::sync($entries, 'config', [$provider])` on them, and the two never disable each other's.
An update keeps the settings the package stored outside its schema and a stored field bound after connect; a
config value that differs from such a field is reported as a warning and not written. Settings the package refuses
(`validate()`) fail the entry before anything is written. A status set meanwhile by a connector or a
worker is never overwritten by a settings change. A run without changes writes nothing. A key keeps its
binding: for another account or environment give the entry a new key.

**Console.** `afina:connection:create <provider> [--environment=] [--account=] [--config=key=value ...]`,
`afina:connection:update <id> [--config=key=value ...] [--unset=key ...]`, `afina:connection:credentials <id>`,
`afina:connection:disable|enable|test <id>` and `afina:connection:delete <id> --force`. Secrets are never arguments:
`--stdin` reads a JSON object or `key=value` lines from standard input, `--secret-env` / `--env=field=ENV_NAME`
reads an environment variable (`printf 'api_key=%s' "$KEY" | php artisan afina:connection:credentials <id> --stdin`).

**AI agents.** `afina.connection.list` lists the providers with their fields; `afina.connection.save` creates, updates,
disables, enables or deletes, `afina.connection.test` checks (see **AI agents (MCP)**).

### Connecting with OAuth

A connection kind whose package declares an OAuth profile (see
[OAuth connections](integration/payment-provider.md#oauth-connections) in the integration guide) is connected in the manager:

1. Create the connection. For a provider without client registration, first create an app in the provider's
   developer console with the **redirect URI** shown on the connection's card (*Copy* puts it on the clipboard), and
   enter its client id and client secret in the connection's form. A provider with dynamic client registration
   (RFC 7591) needs nothing: aFina registers itself on the first connect.
2. *Connect* opens the provider in a window of its own (providers refuse to be shown inside the manager's frame), where
   the owner approves access. The provider sends the browser back to the redirect URI; aFina exchanges the code for
   tokens and checks the connection. The window then closes and the card in the manager shows the outcome. When that
   page is gone meanwhile, the window stays with the outcome and a link that opens the card inside the manager. The
   connection moves from `pending_auth` to `active` (or what the check says).
3. *Connect again* repeats it at any time, such as after the owner revoked access at the provider and the connection
   went to `needs_reauth`. A denied or failed approval changes nothing: a working connection keeps its tokens.
4. A package can refuse a new grant before it is stored by implementing
   `GrantVetoingConnectionSource::acceptGrant(Connection $connection, array $claims): ?string`, for example when
   the owner approved another company than the connection is bound to. The card shows `grant_refused`, the stored
   grant keeps working, and `OAuthOutcome::$detail` carries the package's reason. A package that has to ask the
   service implements `GrantVerifyingConnectionSource::verifyGrant()` instead: it runs outside the lock, and a
   grant it refuses is also revoked. When the connection's account key, environment or settings change while it
   runs, the grant is revoked as well and the callback ends as `connection_changed`.

**Account key bound after connect.** Some providers (Stripe Connect, Fakturoid) tell the account id only after the
grant. Their schema sets `deferredAccount: true`; a connection created without an account key (in the manager, the
console, an agent or a config entry without `account_key`) then gets a provisional key (`afina-provisional:<uuid>`,
`Connection::accountKeyProvisional()` is true, the manager's view shows `account_provisional`). The provider's
package binds the real key once, typically in its check after the connect:
`ConnectionManager::bindAccountKey($connectionId, $accountKey, $this)`.

- Only the source that answers for the provider binds (`not_owner` otherwise), and only while the key is
  provisional: binding the same key again changes nothing, another key is refused (`account_bound`). The key never
  changes after that; another account is another connection. A schema without `deferredAccount` keeps the key given
  at create, the empty one included, and connections from before this change count as bound.
- A key another connection of the provider and environment holds is refused (`account_taken`): neither connection
  changes, nothing is merged, and a warning with both connection ids is logged for the operator.
- Operations (their request hash stays as sent), payment webhook receipts, facts and event aliases recorded under
  the provisional key move to the real key in the same transaction. Events published before the binding keep the
  provisional key in their payload, since events never change. No payment or recurring charge starts while the
  key is provisional (payments freeze it in their context), and a payment provider's check does not compare a
  provisional key with the account the provider reports. Payment webhooks verified meanwhile wait unprocessed in
  quarantine as `awaiting_binding`, without an alert, so no payment, transaction or subscription is recorded under
  the provisional key; the binding releases them in its transaction and the receipts run processes each once, then
  compares the account it reports with the real key (`binding_mismatch` if another). A provider retry after the
  binding is a duplicate. A notification for another environment is `binding_mismatch` at once. If the binding is
  refused or the connection deleted, they keep waiting; after `finance.awaiting_binding_days` (default 7) they move
  to `binding_timeout` with `afina.FinanceReceiptQuarantined`, never released automatically: an operator replays one
  once the account is bound, or dismisses it.
- A reconnect with a grant of another account is refused by the package's `acceptGrant()` against the bound key,
  as above. `afina:connections:sync` treats an entry without `account_key` as matching the bound key; an entry
  with another key fails as any changed binding.
- The refusals are `ConnectionRefused` with these reasons, translated as `aFina::global.connection_refused_<reason>`.

The redirect URI is the public `afina/oauth/callback` under the site URL (built from the site's constants, never from
the request), or `oauth.callback_url` when set. That page exchanges nothing and reads no session: it answers with a
page (`Cache-Control: no-store`, no Referrer) that sends the browser on to the module's `oauth/callback` with only
`state`, `code`, `error` and `error_description`, where the manager's session and the state are checked. It sends
the browser to the module route on the manager host the connect was started from (stored with the state), so a
`oauth.callback_url` on another host still lands where the manager's session is. The provider
cannot send the browser to the module route directly: the manager's referer check (`validate_referer`, Evolution CMS
3.6) refuses a request that comes with the provider's Referer, such as Zoho's. The page carries
`<meta name="referrer" content="no-referrer">` because a server may override the `Referrer-Policy` header. A query
string over 16 KiB (16384 bytes) is refused with 400. The module route keeps working: a connect started with it before an
upgrade still finishes, since the state remembers which redirect URI it was started with. With aCloudflare, the path is
announced through `aCloudflare.CollectBypass`. It must be reachable by the browser, and many providers refuse
`localhost` and plain `http`: for a local site use a host on nip.io, such as `shop.127.0.0.1.nip.io`, which resolves
to `127.0.0.1`, and set `oauth.callback_url` when the manager is behind a proxy. Changing the redirect URI needs the
provider's app changed too (the card says so when an app registered by hand was last connected with another redirect
URI); with client registration, aFina registers again on the next connect and keeps the old
client and grant until that connect succeeds.

Only a manager with `afina_manage` starts a connect, and the provider's answer is accepted only in the same
manager's session, within 10 minutes and once (`afina_oauth_states` keeps a hash of each state, never the state).
A new start supersedes an older one of the same connection. The agent tools never connect, since the authorize URL
carries the state. Tokens are kept with the connection's encrypted credentials and are never shown, logged or
listed as stored secrets; refreshing them does not raise `credentials_revision`, so a form open meanwhile still
saves. aFina refreshes an access token 5 minutes before it expires (`oauth.refresh_before_seconds`), once for every
process; a refused refresh moves the connection to `needs_reauth`, and paused or disabled connections send nothing.

## Automatic tests

`afina:connections:check` (CMS scheduler, every 5 minutes) tests every connection that is `active`, `degraded` or `error` once every `connection_checks.interval_days` (7)
days with the check its package offers, the same as *Check connection*. The first tests after an update are spread over that time.

What a check answers is kept and shown with every stored value masked, as stored before the check and after it (a check may be given a new OAuth token); when they cannot be read afterwards, the text is withheld and the result is kept; a text that holds a value shorter than 4 characters is withheld as a whole. A granted OAuth scope that short is no secret and withholds nothing. The operation record of a payment provider's check is masked the same way.

**A failed automatic test stops nothing.** It is kept beside the connection, never as its status, so the checkout, refunds and exports go on. Also a status
the package itself sets during such a test, such as `needs_reauth` after a refused token refresh, is not kept, and the stored access token stays, so it serves until it expires; the next real request that meets the same refusal sets the status.
A check that takes a connection out of `error` before it asks the service sees the new status in its own process only; the stored one stays `error` until the test worked.

- A failed test is repeated after 1 hour, then 6 hours, then daily, until one works.
- *Not reachable since* appears after at least 3 failed tries over at least 3 days. *Login refused since* appears after a second refusal at least an hour after the first. One success ends both; a test that could not be made leaves them as they are.
- A success moves a connection in `error` to the status a test by hand would give it. Other statuses stay.
- An outcome is thrown away when the settings or the secrets changed, the connection was paused, disabled, deleted or moved to another status, or someone tested it by hand meanwhile. The next try is then an hour later.
- While the provider limits the rate (`throttled_until`), the test waits for the end of the limit. A limit reported during a test is not stored, so exports and payments go on;
  the next automatic test waits for its end, or for the pause after a failed try if that is longer. A shorter interval or a test by hand does not bring it before that end.
- A test by hand works as before and moves the next automatic one. Pressed again within an hour of a failed try, it does not count as another try.
- After a stop of the scheduler each connection is tested once, not once for every test that was missed. A run that died is picked up again after 15 minutes.

The list and the *Edit* panel of the Connections tab, the Setup tab and `afina.connection.list` (`tests`) show the last test, by whom and with what result, when the connection
last worked and when it is tested next: the stored time a run goes by, *due* when it passed, or that automatic tests are off.

**For packages:** say what the test showed, apart from the status. `check()` takes it as the `outcome` of `ConnectionCheck`, a payment provider's `health()` as the `outcome` of `ProviderHealth`,
a connector's `health()` as the key `outcome` with the value of `Connections\CheckOutcome`. aFina reads no message to find out more.

| Outcome | Say it when | Kept as | Without an outcome it is read from |
| --- | --- | --- | --- |
| `accepted` | the service took the login, also with limited functionality (then with status `degraded`); with another status it is no success | it works | status `active` |
| `refused` | the service refused the login (401, 403) | the login was refused | status `needs_reauth` |
| `unreachable` | no usable answer: timeout, outage, rate limit | no usable answer | status `error`, or the check `reachable` is `false` |
| `not_asked` | the service was not asked | cannot be tested | `checked` is `false`; a `check()` that returns null |
| `misconfigured` | something has to be filled in first | no usable answer | status `pending_auth` |

An explicit outcome wins. Without one, `checked` `false` and then a `reachable` of `false` decide before the status; a missing `reachable` means nothing.

`degraded` without an outcome says nothing, as packages use it both for an outage and for limited access. It is shown as *the package did not say whether the service answered*: it is no success
(an automatic test does not take the connection out of `error`, *last worked* stays) and no failure (the failed tries and the warning stay). A test by hand sets the status `degraded` as before. A package whose service answered with limits says `accepted`.
A payment health result that fails the account or environment check of aFina is never `accepted`.

## Connection status and throttling

For connectors that notice, while working, that their connection needs attention. Both calls take the connection
row lock, leave config, credentials and `config_revision` as they are, and so never cause a revision conflict for an
owner who saves the connection form at the same time.

- **Status.** `ConnectionRepository::transitionStatus($id, $to, $reason = null, $expectFrom = null)` moves the
  connection to one of `Connection::STATUSES`, for example to `needs_reauth` when the provider answers `invalid_grant`
  or reports the token revoked, and back to `active` after a successful re-check. Pass `$expectFrom` with the statuses
  you are allowed to move from (`['active', 'degraded']`): from any other status, such as `disabled` set by the owner,
  it changes nothing and throws `StatusTransitionException` with `current`, `to` and `expected`. A connection already
  in `$to` is returned unchanged, so several workers that hit the same failure change it once and keep the first
  reason. An unknown status, also in `$expectFrom`, throws `InvalidArgumentException`.
- **Reason.** Give a short code or a plain sentence (`invalid_grant`, `Token revoked in Zoho`), never a provider
  response body. Every value stored in the connection's credentials is masked in it, however short, and other
  secret-looking text is scrubbed; if the credentials cannot be decrypted, no reason is kept. It is cut to 255
  bytes and shown to managers and AI agents as `status_reason` with `status_changed_at` (UTC). Keep codes under 32 characters: a longer run of letters, digits
  and underscores looks like a token and is masked. An `upsert()` that changes the status clears the reason.
- **Throttling.** `ConnectionRepository::throttle($id, $until)` records that the provider asked to wait until
  `$until`, for example after a daily rate limit or a 429 with a long Retry-After. The window only grows: an earlier
  `$until` than a stored one that has not passed yet changes nothing, so workers that got different Retry-After values
  keep the longest. `throttle($id, null)` lifts it. It is stored in UTC with milliseconds and read back as
  `Connection::throttledUntil()`; `Connection::isThrottled($now = null)` is true until that time. A call during an [automatic test](#automatic-tests) of that
  connection stores and lifts nothing: only the test sees the window, and its next run waits for it.
- **What the kernel does with them.** Nothing on its own: it neither sets these values nor schedules a status change
  back. The delivery worker does not look at the connection status or the throttle window; a subscriber that finds
  its connection in `needs_reauth` or throttled answers `DeliveryOutcome::wait()` (`inactive`, or `deferred` with the
  seconds left as Retry-After, capped by `delivery.backoff_max_seconds`; see **Service outages** and **Wait limit**)
  or throws `ServiceUnavailableException`. Finance refuses new payments and refunds on a connection that is not
  `active`, the sCommerce checkout hides its payment methods, and Finance provider webhooks to a `disabled`
  connection are not processed. Connector webhooks (`afina/webhooks/...`) are answered 404 unless the connection is
  `active` or `degraded`, so a connection in `needs_reauth` or `paused` takes none. The status, its reason and a
  throttle window still in the future are shown on the Connections tab and in `afina.connection.list`.

## Secrets

Connection credentials are encrypted with AES-256-GCM (`ext-openssl`). The key comes from the `AFINA_SECRET`
environment variable, or else from `core/custom/afina.secret`: 32 random bytes encoded as base64 or hex. Keep that
file out of version control and web-readable backups. `php artisan migrate` creates that file with a fresh key (mode
0600 where the system has file modes) when neither `AFINA_SECRET` nor the file is set; it never overwrites a key and
never prints one. It creates none while values encrypted with an earlier key are stored, since a new key cannot read
them: restore the original instead. Run `migrate` as the user the site and its cron run as, so both can read the file,
and if you use `AFINA_SECRET`, set it for the console too. The migration runs once: where it could not create the file
(`core/custom` not writable, encrypted values stored), fix the cause and run `php artisan afina:secret:create`, which
does the same and says what it did, or create the file yourself with 32 random bytes in base64, for example
`php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;' > core/custom/afina.secret`. A missing key fails closed:
storing credentials is refused, and the scheduled `afina:finance-receipts` and `afina:finance:recover` skip with one
line until a key is there, as they do while the key file cannot be read by the cron user. A malformed key still makes
them fail. Overview and `afina.health` (`secret`: `env`, `file`, `missing`, `unreadable` or `invalid`, as the web
server sees it) show the state, never the key. To rotate, set the new key in
`AFINA_SECRET` and the old one in `AFINA_SECRET_PREVIOUS` (comma-separated, at most three); then run
`php artisan afina:secret:rotate`, which encrypts the stored credentials and document links with the new key. It does
not rewrite everything: keep the old key while a payment webhook is waiting or quarantined (its stored body), and until
the reconciled records were read again, since [their hidden texts](reconciliation.md) are compared by fingerprints of
the key. A planned setting recorded under the old key cannot be compared after it is gone either. Changing keys needs a
restart of long-running workers. All options are listed in the [Configuration reference](configuration.md).

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [Connections without secrets](videos.md#connections-without-secrets)
