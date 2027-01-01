# Building a payment provider

## Who this is for

Developers of a package that opens payments at checkout and turns the provider's notifications into captures and refunds.

## Steps

1. Declare the provider and register it: [A payment provider](#a-payment-provider).
2. Let the operator connect with the provider's consent flow: [OAuth connections](#oauth-connections).
3. Take money without a gateway where needed: [An internal payment source](#an-internal-payment-source).
4. Tell the rest of the site what happened: [Publishing payment events](#publishing-payment-events).
5. Bill subscriptions: see [Subscriptions and SaaS](subscriptions-saas.md).

## OAuth connections

A service that authorizes with OAuth 2 (authorization code) is connected by the kernel: the *Connect* button on the
connection's card, the callback, the state, PKCE, client registration and the token refresh are aFina's. Your
package declares how the provider speaks OAuth and asks for an access token when it calls the API. It never builds an
authorize URL, handles the callback or stores a token itself, and it needs no OAuth library: aFina's own client is on
`elcreator/hybridauth`.

**Declaring the profile.** Your `ConnectionSource` also implements `Connections\OAuth\OAuthConnectionSource`, whose
`oauthProfile(Connection $connection)` returns an `OAuthProfile` for the connection (or `null` when this connection
does not use OAuth, such as one with a static API key):

- `authorizeUrl`, `tokenUrl` and `revokeUrl` (RFC 7009, used on disconnect; optional), all `https://` or `http://`.
- `scopes` (sent space-separated; none when empty) and `resource` (RFC 8707, sent to the authorize and every token
  request).
- `pkce`: `OAuthProfile::PKCE_REQUIRED`, `PKCE_SUPPORTED` (S256 is sent; the default) or `PKCE_NONE` for a provider
  that refuses an unknown parameter.
- `clientAuth`: `OAuthProfile::CLIENT_BASIC` (HTTP Basic; the default) or `CLIENT_POST` (`client_id` and
  `client_secret` in the form body).
- `rotatesRefreshToken`: whether a refresh answers a new refresh token that replaces the old one. A refresh token
  not sent again is kept either way.
- `registration`: an `OAuthRegistration` for dynamic client registration (RFC 7591): the endpoint and the metadata
  to send, such as `client_name`. aFina adds `redirect_uris` (never yours), the grant and response types and the
  client authentication method, registers once per connection and again when the redirect URI changed (the new
  client replaces the old one, with the grant, only when that connect succeeds). Without it,
  the schema declares the secret fields `client_id` and `client_secret`, which the owner fills in from the
  provider's developer console, with the redirect URI the connection's card shows (the public
  `afina/oauth/callback` under the site URL, unless `oauth.callback_url` is set).
- `claims`: claims to read from the access token or the ID token when it is a JWT, such as `org_id`, and `fields`:
  extra keys of the token answer to keep. They are read without verifying the signature, so treat them as a hint
  (prefill a field bound after connect, show which account was connected), never as proof.
- `headers`: extra headers of the token, registration and revocation requests, such as the `User-Agent` a
  provider requires. `Authorization` is aFina's.
- `tokenEndpoint`: for a provider with several data centres whose redirect back names the one of the owner's account
  (Zoho: `accounts-server=https://accounts.zoho.eu`), an `OAuthEndpointChoice(param, hosts, tokenPath, revokePath)`,
  for example `new OAuthEndpointChoice('accounts-server', ['accounts.zoho.com', 'accounts.zoho.eu'], '/oauth/v2/token',
  '/oauth/v2/token/revoke')`. A value is accepted only as `https://` and a listed host (no userinfo, port, path, query
  or suffix match); anything else refuses the callback as `token_endpoint_refused` before the code is sent, and
  nothing changes. The token URL built from that host is used for the code exchange and kept with the grant
  (`oauth_token_url`) for every refresh and, with `revokePath`, the revocation. Without the parameter, and for grants
  without the key, `tokenUrl` and `revokeUrl` serve as before; a stored URL whose host is no longer listed is ignored.
  To judge a grant by where it came from (refuse another data centre than the connection's organization lives in),
  implement `TokenEndpointVetoingConnectionSource::acceptGrantFrom(Connection $connection, array $claims, ?string
  $tokenUrl)`, asked like `GrantVetoingConnectionSource::acceptGrant()` (and instead of it), with null for the
  profile's own token URL. The public callback page knows no connection, so the source must also declare its choices
  without one: implement `TokenEndpointDeclaringConnectionSource::tokenEndpointChoices()` returning every
  `OAuthEndpointChoice` its profiles may use. The page passes on the standard OAuth parameters (`state`, `code`,
  `error`, `error_description`, `error_uri`, `iss`) and the parameters registered sources declare there, nothing
  else; the module route reads only the one the connection's profile declares. A parameter that is not declared
  never arrives, so a profile whose `tokenEndpoint` parameter its source does not declare refuses to start the
  connect as `configuration` (logged). While a source's `tokenEndpointChoices()` throws, the page cannot tell which
  parameters matter: it answers 503 (logged) to a redirect back, of any provider, that has a parameter besides the
  standard ones, and still passes on one that has none.
- To check a new grant against the service before it replaces a working one (a reconnect whose login cannot reach
  the organization the connection is bound to), implement `GrantVerifyingConnectionSource::verifyGrant(Connection
  $connection, OAuthGrant $grant, ?string $tokenUrl): ?string`. It runs right after the code exchange, outside the
  connection's lock, and may call the service with the new grant. A reason (or an exception, logged redacted)
  refuses it: the new grant is revoked at the endpoint it came from (best effort), nothing is stored, the card shows
  `grant_refused` with the redacted reason in `OAuthOutcome::$detail`, and the stored grant and the status stay as
  they were. Null accepts it; the local vetoes above still run under the lock when it is stored. A grant whose
  connection's account key, environment or settings changed while it was checked is revoked and dropped too
  (`connection_changed`), so a selection kept in the settings is always the one the grant was checked against.

The schema must not declare a field named like the keys aFina keeps the grant under (`access_token`,
`refresh_token`, `expires_at`, `grant_client` and the `oauth_` ones of `OAuthCredentials::KEYS`). They live with the
connection's encrypted credentials, written by the kernel without raising `credentials_revision`, and are never
listed by `storedSecretKeys()`, shown or logged.

**Getting a token.** `OAuthTokens::for($connection)->accessToken()` returns a valid access token, refreshed when it
expires within `oauth.refresh_before_seconds` (300), under the connection's row lock: concurrent workers make one
refresh between them and all get its token. It throws `OAuthException` with a `reason`:

- `OAuthException::INACTIVE`: the connection is paused or disabled (nothing is sent), or not `active`/`degraded`.
  Inside `check()` use `OAuthTokens::forCheck($connection)`, which also serves `pending_auth`, `needs_reauth` and
  `error`, so a check after the connect can make the connection `active`.
- `NOT_CONNECTED`: no grant yet, or the grant of another client. `REFUSED`: the provider refused the grant
  (`oauthError` is `invalid_grant`, `invalid_client`, `connection_revoked`, ...); aFina has already moved the
  connection to `needs_reauth` with that reason, and the owner connects again.
- `UNREACHABLE`, `REJECTED`, `INVALID_RESPONSE`: the token endpoint failed; nothing changed, retry later.
- `IN_TRANSACTION`: a provider that rotates refresh tokens is not refreshed inside your open database transaction,
  whose rollback would lose the new refresh token. Get the token before opening one.

When the API answers 401 for a token aFina handed out, call `renew()` once and retry; `invalidate()` drops the
stored token only while it is still the one you got. When the API says the authorization was revoked, call
`reportRevoked()` (reason `connection_revoked` by default): the connection moves to `needs_reauth` and sends nothing
more. `claims()` returns the claims kept at the last token answer, `connected()` whether a grant is held and
`disconnect()` revokes the refresh token at the provider (best effort), drops the grant and moves the connection to
`pending_auth`. Messages of `OAuthException` are fixed texts without the provider's answer.

A provider without PKCE that takes a client id and secret from its developer console, wants HTTP Basic and a
`User-Agent`, and keeps refresh tokens:

```php
<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;

final class BooksConnectionSource implements OAuthConnectionSource
{
    public function schemas(): array
    {
        return [new ConnectionSchema(
            provider: 'example_books',
            type: 'invoicing',
            environments: ['live'],
            fields: [
                new ConnectionField(key: 'account', required: true, label: 'aExample::global.field_account'),
                new ConnectionField(key: 'client_id', required: true, secret: true, label: 'aExample::global.field_client_id'),
                new ConnectionField(key: 'client_secret', required: true, secret: true, label: 'aExample::global.field_client_secret'),
            ],
            name: 'aExample::global.connection_books',
        )];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return new OAuthProfile(
            authorizeUrl: 'https://app.books.example/oauth',
            tokenUrl: 'https://app.books.example/oauth/token',
            pkce: OAuthProfile::PKCE_NONE,
            clientAuth: OAuthProfile::CLIENT_BASIC,
            headers: ['User-Agent' => 'aExample (shop.example.com)'],
        );
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        try {
            $token = OAuthTokens::forCheck($connection)->accessToken();
        } catch (OAuthException $e) {
            return match ($e->reason) {
                OAuthException::NOT_CONNECTED => new ConnectionCheck('pending_auth', 'Connect the account.'),
                OAuthException::REFUSED => new ConnectionCheck('needs_reauth', 'Connect the account again.'),
                default => ConnectionCheck::failed('The token endpoint did not answer.'),
            };
        }

        return BooksClient::withToken($token)->ping() ? new ConnectionCheck('active') : ConnectionCheck::failed('The API refused the token.');
    }

    public function deleteBlockers(Connection $connection): array
    {
        return [];
    }
}
```

A provider that registers clients (DCR), requires PKCE, scopes and a resource indicator, rotates refresh tokens and
names the organization in a JWT claim:

```php
<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthRegistration;

public function oauthProfile(Connection $connection): ?OAuthProfile
{
    return new OAuthProfile(
        authorizeUrl: 'https://auth.invoices.example/oauth/authorize',
        tokenUrl: 'https://auth.invoices.example/oauth/token',
        revokeUrl: 'https://auth.invoices.example/oauth/revoke',
        scopes: ['openid', 'offline_access', 'invoice:write'],
        resource: 'https://api.invoices.example/v1',
        pkce: OAuthProfile::PKCE_REQUIRED,
        rotatesRefreshToken: true,
        registration: new OAuthRegistration(
            endpoint: 'https://auth.invoices.example/oauth/register',
            metadata: ['client_name' => 'aFina', 'software_id' => 'aexample'],
        ),
        claims: ['org_id'],
    );
}
```

Calling the API with it, renewing once on a 401 and passing a revoked authorization on:

```php
<?php

use Elcreator\aFina\Connections\OAuth\OAuthTokens;

$tokens = OAuthTokens::for($connection);
$response = $http->withToken($tokens->accessToken())->post($url, $body);

if ($response->status() === 401) {
    $response = $http->withToken($tokens->renew())->post($url, $body);
}

if ($response->json('error') === 'connection_revoked') {
    $tokens->reportRevoked();
}

$organization = $tokens->claims()['org_id'] ?? null;
```

Tests: run the connect against a fake provider behind `Http::fake()` (the kernel's client uses the bound
`Illuminate\Http\Client\Factory`). Store a grant for a test with the kernel's own flow, or fake `OAuthClient`.


Finance is an optional layer with its own service provider. Use it when your package takes or returns money.


## A payment provider

Register a `ProviderManifest` and your provider class on `Finance\ProviderRegistry`. Registration only validates and
stores: it makes no network call and enables no connection.

```php
<?php

use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\ProviderRegistry;

$this->whenResolved(ProviderRegistry::class, static function (ProviderRegistry $providers): void {
    if (!$providers->has('example')) {
        $providers->registerProvider(new ProviderManifest(
            id: 'example',
            name: 'Example Pay',
            sdkVersion: '1.0',
            package: 'acme/aexamplepay',
            version: '0.1.0',
            configSchema: [
                ['key' => 'secret_key', 'type' => 'secret', 'label' => 'aExamplePay::global.field_secret_key', 'required' => true],
                ['key' => 'webhook_secret', 'type' => 'secret', 'label' => 'aExamplePay::global.field_webhook_secret', 'required' => true],
            ],
            currencies: ['EUR'],
            paymentMethods: ['card'],
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_REFUND],
            limits: [ProviderManifest::LIMIT_PARTIAL_REFUND => true],
            webhookAuth: 'signature',
        ), ExamplePayProvider::class);
    }
});
```

The registry checks that the class implements the contract of every declared capability:

| Contract | Methods | Notes |
| --- | --- | --- |
| `PaymentProviderInterface` (always) | `manifest()`, `health(ConnectionInterface)`, `create(PaymentRequest): PaymentResult` | `create()` is called only through the `OperationRunner`. Read secrets with `$request->credentials->get('secret_key')` and pass `$request->idempotencyKey` on as the provider's idempotency key. Providers return data and never store or publish anything. |
| `WebhookPaymentProvider` (capability `webhooks`) | `verify(WebhookRequest): VerifiedNotification`, `normalize(VerifiedNotification): ProviderFacts` | `verify()` checks the signature of the raw body; `normalize()` accepts only verified input, possibly much later from the stored receipt, and returns `ProviderFact`s (`FactKind::CAPTURE`, `PENDING`, `FAILURE`, `REFUND`, `REFUND_PENDING`, ...). |
| `RecoversCreate` (optional) | `recovery(PaymentRequest): \Closure` | A read-only recovery callback, so a create that timed out is found on the next attempt instead of staying unknown. See [A person's lookup of a create](#a-persons-lookup-of-a-create). |
| `CapturesApproval` (optional) | `captureApproval(ApprovalCaptureRequest): ApprovalCaptureResult`, `findApprovalCapture(ApprovalCaptureRequest): ?ApprovalCaptureResult` | For a payer who approves at the provider while the merchant server captures afterwards (a PayPal order). See **Capture after the payer approved** below. |
| `ReportsPaymentStatus` (optional) | `paymentStatus(PaymentStatusRequest): ProviderFacts` | Reads what became of one pending payment (`$request->payment`, a `PendingPayment` with its remote id and age). See [Pending payment status](#pending-payment-status). |
| `ReportsRefunds` (optional) | `refundsOf(RefundScanRequest): ProviderFacts` | Lists the refunds one captured payment has at the provider, so one whose notification was lost is recorded. See [Refund lookup](#refund-lookup). |
| `CancelsPayment` (optional) | `cancelPayment(PaymentStatusRequest, string $idempotencyKey): PaymentCancelResult` | Closes a payment still open at the provider, on an operator's request only. See [Cancel on an operator's request](#cancel-on-an-operators-request). |
| `TellsPaymentDeadline` (optional) | `payableUntil(PendingPayment, ConnectionInterface): ?\DateTimeInterface` | For a provider without `CancelsPayment`: about until when an open payment can be paid, shown to staff as an assumption. Compute it from the stored payment and the connection; it runs for every open payment on a page, so never call the network. Null when unknown. |
| `NeedsPayerContact` (optional) | `payerContactFields(string $methodCode): list<string>` | For an API that requires the payer's contact to open a payment. Name the fields the method needs (`PayerContact::EMAIL`, `NAME`, `PHONE`); `create()` and `recovery()` then get `$request->payer` with only those fields: it is non-null exactly when the method names a field, though any field may be null (an order without a contact gives an empty one). When a required one is missing, answer REJECTED (e.g. `payer_contact_missing`) without calling the remote; never invent a value. The payer is personal data: send it only to the provider, never log, store or echo it in `PaymentResult`. Without this interface `$request->payer` is always null. See [Data minimisation](../privacy.md#payer-contact-for-payment-providers). |
| `Refundable` (capability `refund`) | `refund(RefundRequest): RefundResult`, `findRefund(RefundRequest): ?RefundResult` | `refund()` runs at most once per key. `findRefund()` returns null only when the provider certainly never received the request. `$request->recordedRefundRefs` lists the provider refund ids aFina already holds for the payment's other refunds. `findRefund()` answers `RefundResult::recordedElsewhere($id)` when the only refund it holds for the request is one of those. |
| `RecurringProvider` (capability `recurring`, needs `webhooks`) | `checkout()`, `changePriceNow()`, `schedulePriceChange()`, `cancel()`, `resume()`, `subscription()` | Mutations run through the `OperationRunner`, once per key; answer `SubscriptionResult::unknown()` when unsure. Report `SubscriptionCheckout::$expiresAt` when the provider names one, and a trial as `trialing`. See [Recurring payments and one order per period](subscriptions-saas.md#recurring-payments-and-one-order-per-period). |
| `ExpiresCheckout` (optional, extends `RecurringProvider`) | `expireCheckout(CheckoutExpiryRequest): SubscriptionCheckout` | Closes a hosted checkout early; REJECTED `checkout_completed` when the customer finished it. See [Optional provider capabilities](subscriptions-saas.md#optional-provider-capabilities). |
| `ChangesPriceWhenPaid` (optional, extends `RecurringProvider`) | `changePriceWhenPaid(SubscriptionRequest): SubscriptionResult` | The price moves only once the prorated top-up is paid; PENDING with `SubscriptionState::$pendingUpdate` until then. Without it, aFina refuses such a change instead of upgrading unpaid. |

### Pending payment status

Implement `ReportsPaymentStatus` when the provider notifies only on success, or not when an unpaid checkout expires.
`afina:finance:recover` calls `paymentStatus()` with a backoff, and a checkout retry calls it for a payment still
waiting for the customer (see [Pending payments](../finance.md#pending-payments)).

- Declare the manifest limit `poll_max_minutes` (whole minutes, 1 or more) when the provider itself drops an
  unprocessed payment after some time: the pause between lookups never exceeds it (the smaller of it and
  `finance.recover_max_minutes` applies; lookups already scheduled keep their time).
- Only read the remote; throw on a transport error. Return no facts while the payment is still open or the answer
  is unclear.
- Return the facts the remote state proves now: `CAPTURE` (money taken), `PENDING` (the customer finished, money on
  its way), `EXPIRED` or `CANCELED` (it can no longer be paid, e.g. a checkout past its time limit or an order the
  provider no longer finds), `FAILURE` (declined). With `CapturesApproval`, also `APPROVED` (the payer approved and
  the order waits for its capture); aFina queues the capture and never captures from the lookup itself; without it
  an `APPROVED` fact is ignored. `CAPTURE_REVERSED` with `captureRef` set to the capture's `providerFactId`,
  in any order with the capture in the same answer; one without `captureRef`, or naming no capture recorded or
  reported, is ignored. Each names
  the payment asked by its remote id or by `paymentRef` = `$request->payment->id`.
- Give each fact the same `providerFactId` a notification of that state would carry. That is what keeps a capture
  reported by both a lookup and a notification to one journal row and one event.
- `EXPIRED` or `CANCELED` fails the payment and lets the order open the next attempt. Report it only when the
  remote payment can no longer take money; money that arrives after all is still recorded and reported for review.

### Refund lookup

Implement `ReportsRefunds` when the provider's API can list the refunds of a payment. `afina:finance:recover` calls
`refundsOf()` with a backoff for 30 days after the capture (see
[Refund reconciliation](../finance.md#refund-reconciliation)).

- Only read the remote; throw on a transport error. `$request->captureRefs` lists the captures aFina recorded, for an
  API that finds refunds by capture.
- Return every refund on every call, recorded or not: `REFUND` (returned), `REFUND_PENDING` (on its way) or
  `REFUND_FAILED` (failed or canceled). Other kinds are ignored; a dispute or a capture reversal is not a refund.
- Give each fact the `providerFactId` its notification would carry, and the `refundRef` of a refund aFina sent. Without
  the first a refund is recorded twice; without the second aFina takes its own refund for one made outside.
- Name the payment by its remote id or by `paymentRef` = `$request->payment->id`, and set `captureRef` when the payment
  has several captures.

### A person's lookup of a create

`recovery()` also serves a person who asks what became of an old create (see [Pending payments](../finance.md#pending-payments)).
aFina builds that request from the stored payment: `metadata` is empty (no return URLs) and `payer` has no values.

- Send nothing that writes, also not the create again under its idempotency key. When only a repeat could tell, answer
  `inconclusive()`, as aFinaPayPal does without return URLs.
- What the request lacks proves nothing about the create: never answer `failed()` or `absent()` because of it.
- `absent()` ends the payment for good here (`create_never_arrived`; the create is not sent again). Answer it only when
  the provider proves that the create never arrived and no longer can.

### Cancel on an operator's request

Implement `CancelsPayment` when the provider can close an unpaid checkout or an unapproved order. aFina calls
`cancelPayment()` only when an operator asks (see [Pending payments](../finance.md#pending-payments)), once per payment
through the `OperationRunner`; pass `$idempotencyKey` on as the provider's idempotency key.

- `PaymentCancelResult::canceled(...$facts)`: the payment can no longer be paid. Give the `CANCELED` (or `EXPIRED`)
  fact with the `providerFactId` your notification of it carries; without one aFina records its own.
- `alreadyFinal(...$facts)`: the provider refused because the payment is final. Give the facts that state proves
  (`CAPTURE`, `FAILURE`, `EXPIRED` or `CANCELED`) with the ids of their notifications; at least one.
- `unknown()`: a timeout after sending, or a state the provider cannot cancel now. The payment stays pending. aFina
  never sends the cancel again; with `ReportsPaymentStatus` it looks the payment up instead, and a final state found
  there settles the cancel.

A failure notification that names an `unknown` create by `paymentRef` fails it when the provider has no
`RecoversCreate`, so a provider without idempotency or lookup at create (GoPay, Comgate) can close a create that timed
out once it reports `CANCELED` or `EXPIRED`. With `RecoversCreate` the next attempt's recovery settles it, as before. A failure
that names a payment whose `create()` has not answered yet fails it for any provider; the late answer never revives it.

`RefundRequest::$lines` lists the order lines a refund names (`line_key`, amount, quantity), empty when it names none;
pass them on when the provider itemizes refunds.

A provider never cancels a subscription as part of a refund, nor refunds as part of a cancel: a package that does both
follows [Required pattern: cancel at the provider after a refund](subscriptions-saas.md#required-pattern-cancel-at-the-provider-after-a-refund).

Report fees when the provider states them: `ProviderFact` and `RefundResult::confirmed()` take `fees`, a list of
`PaymentFee`, which reach the event's `fees`. Report a fee the provider gives back, e.g. on a refund, with
`direction: PaymentFee::RETURNED` and a positive amount.

**Refunds made in the provider's dashboard.** Someone with access to the provider may refund there, before or instead
of the site. Its notification is a `FactKind::REFUND` fact without `refundRef`; aFina records it as a refund of its
own (origin `provider`) and counts it against the capture, so a later site refund of the same money is refused. A
provider that holds such notifications for the operator, or misses them, can answer a site refund with a dashboard
refund it finds for the payment instead of refunding again, but only one whose id is not in
`RefundRequest::$recordedRefundRefs`: those are recorded already. `RefundQueries::forPayment()` gives the same
picture outside a refund call.

**One provider refund, one aFina refund.** aFina links a provider refund id to one refund of the payment and enforces
it in the database (`afina_refund_claims`), so of two writers only one wins:

- A `refund()` or `findRefund()` answer (confirmed, or pending with an id) that names a provider refund another refund
  of the payment holds records nothing: no money, no `PaymentRefunded`, no provider id on the row. The refund becomes
  `unknown` with the error code `refund_recorded_elsewhere` (`PaymentRefunder::RECORDED_ELSEWHERE`), keeps its amount
  and shows the code to the operator. This closes the window between your last `RefundQueries::forPayment()` read and
  your answer, when a notification records the dashboard refund first. Still ask again right before you adopt, so you
  rarely land there.
- A notification fact whose `refundRef` names one refund for a provider refund another refund holds is quarantined as
  `refund_mismatch` and never relinked. Without `refundRef`, a fact of a provider refund that aFina recorded under a
  site refund is a duplicate of that refund, never a second row.
- **Not this refund.** When the only refund you hold for a request is one listed in `recordedRefundRefs` (you put the
  request's metadata on it, but aFina recorded it under another refund), answer `findRefund()` with
  `RefundResult::recordedElsewhere($providerRefundId)`. aFina then releases the request's reservation (`failed`, code
  `refund_recorded_elsewhere`) once it holds `$providerRefundId` under another refund of the same payment that keeps
  its amount; otherwise the refund stays `unknown`. A refund left `unknown` with that code is looked up again by
  `afina:finance:recover`. From `refund()` the same answer is a plain rejection and releases at once. Never answer it
  for a refund you are not sure about: `RefundResult::unknown()` is always safe.
- A notification lists facts of one receipt, applied together: a fact quarantined for a mismatch holds back the other
  facts of that receipt as well, until an operator replays or dismisses it.

**Pending refunds.** A refund the provider holds as pending, without aFina metadata (a SEPA refund started in the
dashboard), is a `FactKind::REFUND_PENDING` fact: `providerFactId` the provider refund id, `money` the amount,
`captureRef` the capture when you know it. aFina reserves the amount on a `pending` refund of origin `provider`, so it
counts in the refundable remainder, in `RefundQueries` and in `recordedRefundRefs`, and publishes nothing. The later
`REFUND` fact of the same id confirms it with the one `PaymentRefunded`; `REFUND_FAILED` releases it. A repeat changes
nothing, a pending fact after the refund was recorded is a duplicate, and one that would hold back more than is left
is quarantined (`over_refund`). With `refundRef` it moves that site refund to `pending` with the id. `recover()` looks
up a refund aFina did not send only with `ReportsRefunds`, so keep sending its outcome; one still pending after
`finance.provider_pending_max_days` (30) becomes `unknown` with `provider_pending_expired` for the operator, keeps its
amount, and its outcome fact still settles it. Older providers that never send this kind work as before, and the
payment event contract does not change.

Notifications may arrive in any order. A `REFUND_FAILED` for a refund id aFina holds no refund for yet is kept (a
tombstone on the claim), so a `REFUND_PENDING` arriving after it reserves nothing, and one echoing a site refund of
the same payment fails that refund with the stored code; a fact of another payment with that id is quarantined as
`refund_mismatch`. A `REFUND` after a failure is still recorded: money you report returned wins. A
`REFUND_FAILED` that echoes a refund (`refundRef`) must name that refund's provider id; another id, or one another
refund holds, is quarantined as `refund_mismatch` and fails nothing. A pending or confirmed refund id journaled for
another payment, also through another connection of the same provider account, is quarantined as `refund_mismatch`.

**Capture after the payer approved.** Some providers move money only after the merchant's server captures a payment
the payer approved at the provider. PayPal is one: it reverses an approval left uncaptured for about three hours.
Such a provider implements `Finance\Contracts\CapturesApproval`. A provider without it works as before.

- **Report the approval.** Send a `FactKind::APPROVED` fact for the approval notification (`CHECKOUT.ORDER.APPROVED`).
  It is recorded like `PENDING` (stage `processing`, no money) and queues the payment's capture
  (`afina_payments.capture_due_at`) in the same transaction. Your return route may also call
  `app(Payments\ApprovalCaptures::class)->captureReturned($connection, $remotePaymentId)` once the payer comes back.
  The return proves nothing by itself: the capture call decides.
- **One capture per payment.** aFina calls `captureApproval()` through the `OperationRunner` as a financial write, with
  the key `afina.payment.capture:<connection id>:<payment uuid>`. Pass `$request->idempotencyKey` on as the provider's
  idempotency key (`PayPal-Request-Id`). Repeated or concurrent triggers reach you once. The return route and
  `afina:finance:recover` (every minute, for the payments an `APPROVED` fact queued) both run that one operation.
- **Answer.**
  - `ApprovalCaptureResult::captured(...$facts)`: the capture went through. List the facts the answer proves:
    `CAPTURE`, `PENDING` or `FAILURE` of this payment, with the payment reference or its remote id. Give each the
    `providerFactId` your later notification uses, such as the capture id. aFina journals them and takes the payment
    off the queue in one transaction under the payment lock, so a later or earlier notification of the same capture
    is a duplicate: one journal row and one `PaymentCaptured`. Answer "already captured" (`ORDER_ALREADY_CAPTURED`)
    with `captured()` as well, listing the facts of that capture. `captured()` without facts throws: answer
    `unknown()` while you cannot give them, and aFina looks the capture up later.
  - `notApproved()`: the payer has not approved, and nothing happened. The key stays unused. aFina tries again after
    1, 2, 4… up to 60 minutes and drops the entry after 24 such answers in a row (an unknown outcome or an
    `APPROVED` fact restarts the count); a later `APPROVED` fact queues it again.
  - `rejected($code)`: the capture was refused for good, such as a declined funding source. The payment fails with
    that code as `failure_code` (outcome `failure`, one `PaymentFailed`).
  - `unknown()`: you cannot tell, for example after a timeout. aFina then asks `findApprovalCapture()` on later runs,
    with the same backoff, and never sends again on its own.
- **Lookup.** `findApprovalCapture()` only reads. Answer `captured()` or `rejected()` as above. Answer `absent()` only
  when the provider proves nothing was captured and a capture sent at `operationLastDispatchedAt` (else
  `operationCreatedAt`) can no longer be in flight; aFina then captures again with the same key. Otherwise answer null
  or `unknown()`.
- **Errors.** A fact for another payment, or one the journal refuses (such as `over_capture`), records nothing. The
  payment keeps the code in `afina_payments.capture_error` and is no longer queued; no screen shows it yet. Your later
  notification still goes through the receipt path.

**Capture reversals.** When the provider takes back money of a recorded capture (`PAYMENT.CAPTURE.REVERSED`, a
chargeback), send a `FactKind::CAPTURE_REVERSED` fact. Set `providerFactId` to the reversal's id, `money` to the
amount and `captureRef` to the capture's `providerFactId`; it never has a `refundRef`. When the provider gives the
reversal no id of its own (the PayPal event carries the capture), derive a stable one such as `reversed:<capture id>`.
aFina records it like a dashboard refund:

- one `refund` journal row with effect `reversed`, `refunded_minor` and one `PaymentRefunded` with `reason`
  `capture_reversed` (or your own `reason`);
- a refund row of origin `provider`, counted against the capture.

A repeat is a duplicate. A reversal of more than is left, or of a capture aFina has not recorded, is quarantined
(`over_refund`, `refund_parent_unknown`) for an operator. A status lookup has no receipt to quarantine: when it reports
a final capture with a reversal that cannot be applied, neither is recorded (a warning is logged) until the answer
is consistent.

**Quarantine from `normalize()`.** A verified notification that `normalize()` cannot read safely (an unknown status,
an amount that contradicts the invoice) throws `Finance\Payments\QuarantineException` with a lowercase code, such as
`invalid_event` or a code of your own like `dashboard_refund_held`; never a message with personal data. The receipt is
quarantined with that code, `afina.FinanceReceiptQuarantined` tells the operator, and after the cause is fixed
`afina:finance-receipts --replay=<id>` runs `normalize()` again on the stored notification. `normalize()` therefore
has to give the same facts for the same notification whenever it runs; for a provider fact, take times from the
provider, never from the site's clock. Any other exception retries the receipt and quarantines it after ten
attempts (`processing_failed`).

The most important rule: **answer `unknown` when you do not know.** A timeout after sending is
`OutcomeStatus::UNKNOWN` (or `RefundResult::unknown()`), never a guess and never `REJECTED`. aFina then recovers through
your recovery callback or `findRefund()` instead of opening a second payment or refunding twice. Money is recorded only
from verified provider facts, never from the answer to `create()` alone.

### Connection helpers

- **Notification URL.** A provider that sends its callback URL with each payment (Przelewy24 `urlStatus`, GoPay
  `notification_url`) injects `Finance\Webhooks\PaymentWebhookUrls` and calls `for($request->connection)`. It answers
  the absolute `{site}/afina/finance/webhooks/{publicId}`, or null when the connection has no public id (it does not
  implement `Connections\HasPublicId`; the kernel's `Connection` does) or the site URL is not an absolute http(s) URL.
  On null, refuse the create (for example REJECTED `invalid_notification_url`) or create without a URL; never send a
  relative one. The site URL is `aFina.scommerce.site_url` when set, else the CMS `site_url`, read on each call: the
  same origin as the return URLs. Set `aFina.scommerce.site_url` when payments are also created from cron or CLI,
  where the CMS may not know the public origin. `WebhookUrls` is bound by the kernel service provider; a provider
  test suite that registers only `FinanceServiceProvider` binds `new WebhookUrls(fn () => 'https://shop.example')`
  itself. A connector (not a payment provider) uses `Webhooks\WebhookUrls::connector()`
  for `afina/webhooks/{publicId}`.
- **Address and events on the connection page.** A connection of a provider with the capability `webhooks` shows its
  notification URL with a *Copy* button under *Edit*; point your Quick start there instead of having the owner put the
  address together. To list the events to subscribe to next to it, the provider class (for a connector, its
  `ConnectorWebhookVerifierInterface`) also implements `Webhooks\NamesWebhookEvents`:

  ```php
  public function webhookEvents(ConnectionInterface $connection): array
  {
      return self::HANDLED_EVENTS; // the constant normalize() goes by, so the two never differ
  }
  ```

  It runs when the page is shown, so never call the network. Names that are empty, longer than 200 characters or not
  printable ASCII are left out, and at most 200 are shown. If it throws, only the list is missing. A package with a
  webhook route of its own implements `Connections\WebhookConnectionSource` on its connection source.
- **Client IP.** `WebhookRequest::$clientIp` is `request()->ip()` of the notification, so the site's trusted proxy
  setup decides it; forwarded headers from an untrusted peer are ignored. It is null when unknown (a direct
  `WebhookReceiver::receive()` call without it): a provider that whitelists source IPs throws
  `WebhookVerificationException` on null. aFina never stores it in the receipt. The connector `Webhooks\WebhookRequest`
  carries it too.
- **Remote payment id.** `PaymentRecord::$remotePaymentId` (from `PaymentQueries::forOrder()`) is the id the provider
  returned from `create()` or named in a verified fact; null until aFina knows it. `RefundRequest::$remotePaymentId`
  already carries it to refunds.

aFinaStripe is the reference for `create()`, webhooks and `RecoversCreate`. `Finance\Testing\MockPaymentProvider`
implements all five contracts plus `CancelsPayment` (answers scripted in `$cancelAnswers`; not `CapturesApproval`; its notifications `payment.approved` and `capture.reversed`
give the two facts above), including refunds and subscriptions, and is the shortest complete example. See
[Finance](../finance.md#finance) and [Refunds](../finance.md#refunds).

## An internal payment source

A gift card or store credit needs no manifest, connection or webhook. Register the source id once with
`ProviderRegistry::registerInternalSource('giftcard')` (through `whenResolved()`, as aVoucher does) and record each
capture with `InternalPayments::capture(new InternalCapture(...))` **inside** the database transaction that takes the
money; without an open transaction the call is refused. One capture per source and reference, so a repeat returns the
first one. The full example is in [Internal payment sources](../finance.md#internal-payment-sources). Ask
`PaymentQueries::onItsWay()` in that transaction first, so a submitted payment or a late ledger row does not lead to an
overpaid order: [Money of an order on its way](../finance.md#money-of-an-order-on-its-way).


## Publishing payment events

A package that learns about money itself, without Finance, such as a donation platform connector, publishes
`PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` in the shared contract (see
[Payment events](../payment-events.md#payment-events)). The outbox refuses anything else, so build them with
`Events\Payments\PaymentEvents`, which throws at once, before your transaction writes anything, and names every
offending member:

```php
<?php

use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Payments\PaymentReference;

$publisher = $app->make(EventPublisher::class);

$publisher->publish(PaymentEvents::captured(
    source: 'aexample',
    entityId: 'donation:77:captured',        // aggregate of this money movement
    occurredAt: '2026-12-06T10:00:00.000Z',
    money: new Money(500, 'USD'),
    ledgerKind: 'final',
    provider: 'aexample',
    providerRef: 'donation:77:captured',
    environment: 'live',
    allocations: [],                         // a donation pays no order
    fees: [new PaymentFee(new Money(25, 'USD'), PaymentFee::PLATFORM)],
    factId: $result->factId,                 // CanonicalFactResult, when you record a fact
    extras: ['family' => 'donation', 'supporter_id' => '9001'],
    connectionId: $connection->id(),
    eventId: $result->eventId,
));

$publisher->publish(PaymentEvents::refunded(
    source: 'aexample',
    entityId: 'donation:77:refunded',
    occurredAt: '2026-12-08T09:00:00.000Z',
    money: new Money(500, 'USD'),
    ledgerKind: 'final',                     // the kind of the capture, never "refund"
    provider: 'aexample',
    providerRef: 'donation:77:refunded',
    environment: 'live',
    refundOf: new PaymentReference(providerRef: 'donation:77:captured'),
    connectionId: $connection->id(),
));
```

- Required are `money`, `ledgerKind`, `provider`, `providerRef`, `environment`, `allocations` and `fees` (both
  may be empty). An order payment gives one `PaymentAllocation` per order it pays.
- Anything only your source knows goes into `extras`, a flat object: never new top-level members. Consumers read
  `extras` only when they know your source, and minimisation hands it out only to a policy that names `/extras`.
- Defaults: a new event id and correlation id, entity type `payment`, and the recording time now (never before
  `occurredAt`). Publish a test event with `environment: 'test'`; only consumers that declared the test environment
  get it.
- `PaymentEvents::event(PaymentFact $fact, ...)` publishes a `PaymentFact` you built yourself.

## Reference

- [Payment providers](../finance.md#payment-providers), [Webhook receipts](../finance.md#webhook-receipts) and [Quarantine of unmatched receipts](../finance.md#quarantine-of-unmatched-receipts)
- [Refund recovery](../finance.md#refund-recovery)
- [Payment events and facts](../payment-events.md#payment-events)
- [Connecting with OAuth](../connections.md#connecting-with-oauth)

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](../videos.md):

- [Payments of an order](../videos.md#payments-of-an-order)

Coming soon: Payment events stream; Recovery of a lost webhook; Connect via OAuth; Recurring payment, one order per period.
