<?php

namespace Elcreator\aFina\Finance\Testing;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Contracts\CancelsPayment;
use Elcreator\aFina\Finance\Contracts\ChangesPriceWhenPaid;
use Elcreator\aFina\Finance\Contracts\ExpiresCheckout;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Contracts\RecurringProvider;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentCancelResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\PendingChange;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Data\CheckoutExpiryRequest;
use Elcreator\aFina\Finance\Data\PendingUpdate;
use Elcreator\aFina\Finance\Data\SubscriptionCheckout;
use Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest;
use Elcreator\aFina\Finance\Data\SubscriptionInvoice;
use Elcreator\aFina\Finance\Data\SubscriptionRequest;
use Elcreator\aFina\Finance\Data\SubscriptionResult;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\Webhooks\PaymentWebhookUrls;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\Recovery;

/**
 * A simulated payment provider for tests and demos. It talks to nothing and is
 * labelled as a simulation, so it cannot be mistaken for a PSP sandbox. It is
 * never registered automatically.
 *
 * Notifications are JSON `{id, type, livemode, account, data: {payment_id,
 * payment_ref, capture_id, amount_minor, currency, method, occurred_at, failure_code?, refund_id?, refund_ref?, fees?}}`
 * of type payment.pending, payment.captured, payment.failed, payment.expired, payment.canceled,
 * refund.succeeded, refund.pending or refund.failed, signed with `X-Mock-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "t.body">`
 * under the connection secret `webhook_secret`.
 *
 * An UNKNOWN outcome simulates a timeout after the payment was opened: it is kept
 * in $remote, where recovery() finds it. Remove it to simulate a timeout before.
 * Refunds work the same way with $nextRefund and $remoteRefunds; $beforeRefundAnswer runs
 * after the simulated provider applied a refund and before refund() answers, e.g. to
 * deliver its webhook first. findRefund() answers a refund it does not hold as a real provider
 * must: unknown while a request sent at the operation's last dispatch (else its creation) may
 * still be in flight ($refundWindowSeconds), not received (null) only after that.
 *
 * Subscriptions live in $subscriptions, keyed by subscription id; seed one to change it. checkout() opens a
 * simulated page only, open for a day, which expireCheckout() closes unless it is in $completedCheckouts.
 * changePriceWhenPaid() leaves the price until payUpdateInvoice(). Notifications `subscription.updated` (data:
 * subscription_id, status, plan, price, period_start, period_end, cancel_at_period_end, canceled_at, pending_price,
 * pending_at, update_price, update_invoice, trial_end, customer, local_ref, occurred_at), `invoice.paid` (the payment members plus invoice_id, subscription_id, billing_reason, period_start,
 * period_end, plan, price, local_ref, service_periods) and `invoice.payment_failed` (payment_id, invoice_id, subscription_id,
 * attempt, next_attempt_at, failure_code, occurred_at) report subscription state and invoices.
 */
final class MockPaymentProvider implements PaymentProviderInterface, WebhookPaymentProvider, RecoversCreate, Refundable, ExpiresCheckout, ChangesPriceWhenPaid,
    CancelsPayment
{
    public const ID = 'mock';
    public const SIGNATURE_HEADER = 'x-mock-signature';
    public const TOLERANCE_SECONDS = 300;

    /** Status the next create() answers with. */
    public OutcomeStatus $nextOutcome = OutcomeStatus::PENDING;

    /** @var list<array<string, mixed>> serialized requests create() received */
    public array $created = [];

    public int $healthChecks = 0;

    /** @var list<string>|null source IPs verify() accepts, as a provider with an IP whitelist checks them; null: any */
    public ?array $allowedSourceIps = null;

    /** When set, create() sends the connection's notification URL, as a provider that passes it per payment does. */
    public ?PaymentWebhookUrls $notificationUrls = null;

    /** @var list<?string> the notification URL each create() sent */
    public array $notificationUrlsSent = [];

    /** @var array<string, array<string, mixed>> simulated remote payments by idempotency key */
    public array $remote = [];

    public int $recoveries = 0;

    /** @var list<?\DateTimeImmutable> OperationContext::$createdAt of each recovery */
    public array $recoveryCreatedAt = [];

    /** Status the next refund() answers with. */
    public OutcomeStatus $nextRefund = OutcomeStatus::CONFIRMED;

    /** @var list<array<string, mixed>> serialized requests refund() received */
    public array $refunds = [];

    /** @var array<string, array<string, mixed>> simulated remote refunds (RefundResult::toArray()) by idempotency key */
    public array $remoteRefunds = [];

    public int $refundLookups = 0;

    /** @var list<array<string, mixed>> serialized requests findRefund() received */
    public array $refundLookupRequests = [];

    /** How long after its dispatch a refund request may still reach the simulated provider. */
    public int $refundWindowSeconds = 360;

    /** @var (\Closure(RefundRequest, RefundResult): void)|null */
    public ?\Closure $beforeRefundAnswer = null;

    /** @var (\Closure(PaymentRequest): void)|null runs while create() is in flight, before it answers */
    public ?\Closure $beforeCreateAnswer = null;

    /** @var list<PaymentFee> fees the simulated provider reports with a confirmed refund */
    public array $refundFees = [];

    /** @var array<string, SubscriptionState> simulated remote subscriptions by subscription id */
    public array $subscriptions = [];

    /** Status the next subscription change answers with; REJECTED answers `card_declined` without effect. */
    public OutcomeStatus $nextSubscriptionOutcome = OutcomeStatus::CONFIRMED;

    /** @var list<string> checkout ids the simulated customer finished; expireCheckout() refuses them */
    public array $completedCheckouts = [];

    /** @var list<string> checkout ids expireCheckout() closed */
    public array $expiredCheckouts = [];

    /** @var list<array{method: string, request: array<string, mixed>}> subscription calls received */
    public array $subscriptionCalls = [];

    /** @var list<array{payment_id: string, remote_payment_id: ?string, idempotency_key: string}> cancelPayment() calls */
    public array $cancels = [];

    /**
     * What the next cancelPayment() calls answer, in order: a result, or a closure given the request (e.g. one that delivers a
     * capture first). Empty: canceled, with the fact a payment.canceled notification of it would carry.
     *
     * @var list<PaymentCancelResult|\Closure(PaymentStatusRequest): PaymentCancelResult>
     */
    public array $cancelAnswers = [];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(
            id: self::ID,
            name: 'Mock payments (simulation, not a PSP sandbox)',
            sdkVersion: '1.0',
            package: 'elcreator/afina',
            version: '0.0.0',
            configSchema: [['key' => 'webhook_secret', 'type' => 'secret', 'label' => 'webhook_secret', 'required' => true]],
            currencies: ['EUR', 'USD', 'CZK'],
            paymentMethods: ['card'],
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_REFUND,
                ProviderManifest::CAPABILITY_RECURRING],
            limits: ['idempotent_mutations' => true, ProviderManifest::LIMIT_PARTIAL_REFUND => true],
            sandbox: true,
            webhookAuth: 'signature',
        );
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        $this->healthChecks++;

        return new ProviderHealth(true, $connection->environment(), $connection->accountKey(), ['simulated' => true]);
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        $this->created[] = $request->toArray();

        if ($this->notificationUrls !== null) {
            $this->notificationUrlsSent[] = $this->notificationUrls->for($request->connection);
        }

        // Derived from the idempotency key, as a real PSP deduplicates on it.
        $remote = self::id('mock_pay_', $request->idempotencyKey);

        if ($this->nextOutcome === OutcomeStatus::REJECTED) {
            return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'declined');
        }

        $lost = $this->nextOutcome === OutcomeStatus::UNKNOWN;
        $opened = new PaymentResult($lost ? OutcomeStatus::PENDING : $this->nextOutcome, $remote, null, null, ['simulated' => true]);
        $this->remote[$request->idempotencyKey] = $opened->toArray();

        if ($this->beforeCreateAnswer !== null) {
            ($this->beforeCreateAnswer)($request);
        }

        return $lost ? new PaymentResult(OutcomeStatus::UNKNOWN) : $opened;
    }

    public function recovery(PaymentRequest $request): \Closure
    {
        return function (OperationContext $op): Recovery {
            $this->recoveries++;
            $this->recoveryCreatedAt[] = $op->createdAt;
            $found = $this->remote[$op->idempotencyKey] ?? null;

            return $found === null ? Recovery::absent() : Recovery::found($found);
        };
    }

    public function cancelPayment(PaymentStatusRequest $request, string $idempotencyKey): PaymentCancelResult
    {
        $this->cancels[] = ['payment_id' => $request->payment->id, 'remote_payment_id' => $request->payment->remotePaymentId, 'idempotency_key' => $idempotencyKey];
        $answer = array_shift($this->cancelAnswers);

        if ($answer instanceof \Closure) {
            return $answer($request);
        }

        $remote = (string) $request->payment->remotePaymentId;

        return $answer ?? PaymentCancelResult::canceled(new ProviderFact(FactKind::CANCELED, FactKind::CANCELED->value . ':' . $remote, $remote,
            $request->payment->id, null, Timestamp::format(Carbon::now()), $request->payment->methodCode));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->refunds[] = $request->toArray();

        if (isset($this->remoteRefunds[$request->idempotencyKey])) {
            return RefundResult::fromArray($this->remoteRefunds[$request->idempotencyKey]); // a PSP deduplicates on the key
        }

        if ($this->nextRefund === OutcomeStatus::REJECTED) {
            return RefundResult::rejected('refund_declined');
        }

        $id = self::id('re_mock_', $request->idempotencyKey);
        $applied = $this->nextRefund === OutcomeStatus::PENDING
            ? RefundResult::pending($id, ['simulated' => true])
            : RefundResult::confirmed($id, Timestamp::format(Carbon::now()), ['simulated' => true], $this->refundFees);
        $this->remoteRefunds[$request->idempotencyKey] = $applied->toArray();

        if ($this->beforeRefundAnswer !== null) {
            ($this->beforeRefundAnswer)($request, $applied);
        }

        return $this->nextRefund === OutcomeStatus::UNKNOWN ? RefundResult::unknown() : $applied;
    }

    public function findRefund(RefundRequest $request): ?RefundResult
    {
        $this->refundLookups++;
        $this->refundLookupRequests[] = $request->toArray();
        $found = $this->remoteRefunds[$request->idempotencyKey] ?? null;

        if ($found !== null) {
            return RefundResult::fromArray($found);
        }

        $sent = $request->operationLastDispatchedAt ?? $request->operationCreatedAt;

        return $sent !== null && Carbon::now()->getTimestamp() > $sent->getTimestamp() + $this->refundWindowSeconds ? null : RefundResult::unknown();
    }

    public function checkout(SubscriptionCheckoutRequest $request): SubscriptionCheckout
    {
        $this->subscriptionCalls[] = ['method' => 'checkout', 'request' => $request->toArray()];
        $ref = self::id('mock_cs_', $request->idempotencyKey);

        return new SubscriptionCheckout(OutcomeStatus::PENDING, $ref, 'https://mock.invalid/checkout/' . $ref, evidence: ['simulated' => true],
            expiresAt: Carbon::now()->addDay()->toDateTimeImmutable());
    }

    public function expireCheckout(CheckoutExpiryRequest $request): SubscriptionCheckout
    {
        $this->subscriptionCalls[] = ['method' => 'expireCheckout', 'request' => $request->toArray()];

        if (in_array($request->checkoutRef, $this->completedCheckouts, true)) {
            return new SubscriptionCheckout(OutcomeStatus::REJECTED, $request->checkoutRef, errorCode: 'checkout_completed');
        }

        $this->expiredCheckouts[] = $request->checkoutRef;

        return new SubscriptionCheckout(OutcomeStatus::CONFIRMED, $request->checkoutRef, evidence: ['simulated' => true]);
    }

    public function changePriceWhenPaid(SubscriptionRequest $request): SubscriptionResult
    {
        $invoice = 'mock_in_upd_' . substr(hash('sha256', $request->idempotencyKey), 0, 12);
        $result = $this->change('changePriceWhenPaid', $request, static fn (SubscriptionState $s) => self::with($s,
            update: new PendingUpdate((string) $request->priceRef, $invoice)));

        return $result->status === OutcomeStatus::CONFIRMED ? SubscriptionResult::pending($result->state) : $result;
    }

    /** The simulated customer pays the update invoice of a changePriceWhenPaid(): the price moves now. */
    public function payUpdateInvoice(string $subscriptionRef): SubscriptionState
    {
        $current = $this->subscriptions[$subscriptionRef] ?? throw new ProviderException('No such simulated subscription.');

        if ($current->pendingUpdate === null) {
            throw new ProviderException('The simulated subscription has no update invoice to pay.');
        }

        return $this->subscriptions[$subscriptionRef] = self::with($current, priceRef: $current->pendingUpdate->priceRef, update: false, pending: false);
    }

    public function changePriceNow(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->change('changePriceNow', $request, static fn (SubscriptionState $s) => self::with($s, priceRef: (string) $request->priceRef, pending: false,
            update: false));
    }

    public function schedulePriceChange(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->change('schedulePriceChange', $request, static fn (SubscriptionState $s) => self::with($s,
            pending: new PendingChange((string) $request->priceRef, $s->currentPeriodEnd ?? Timestamp::format(Carbon::now()))));
    }

    public function cancel(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->change('cancel', $request, static fn (SubscriptionState $s) => $request->atPeriodEnd
            ? self::with($s, cancelAtPeriodEnd: true)
            : self::with($s, status: 'canceled', canceledAt: Timestamp::format(Carbon::now()), pending: false));
    }

    public function resume(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->change('resume', $request, static fn (SubscriptionState $s) => self::with($s, cancelAtPeriodEnd: false));
    }

    public function subscription(SubscriptionRequest $request): SubscriptionState
    {
        $this->subscriptionCalls[] = ['method' => 'subscription', 'request' => $request->toArray()];

        return $this->subscriptions[$request->subscriptionRef] ?? throw new ProviderException('No such simulated subscription.');
    }

    /** @param \Closure(SubscriptionState): SubscriptionState $change */
    private function change(string $method, SubscriptionRequest $request, \Closure $change): SubscriptionResult
    {
        $this->subscriptionCalls[] = ['method' => $method, 'request' => $request->toArray()];
        $current = $this->subscriptions[$request->subscriptionRef] ?? null;

        if ($current === null) {
            return SubscriptionResult::rejected('resource_missing');
        }

        if ($this->nextSubscriptionOutcome === OutcomeStatus::REJECTED) {
            return SubscriptionResult::rejected('card_declined');
        }

        $this->subscriptions[$request->subscriptionRef] = $next = $change($current);

        return match ($this->nextSubscriptionOutcome) {
            OutcomeStatus::UNKNOWN => SubscriptionResult::unknown(),
            OutcomeStatus::PENDING => SubscriptionResult::pending(),
            default => SubscriptionResult::confirmed($next),
        };
    }

    /**
     * The state with the given members changed and observed now; `pending: false` drops a scheduled change, `update: false`
     * an unpaid update. A state
     * seeded with a version counts it up with every change, as a provider with object versions does; one seeded
     * without stays without, as Stripe does.
     */
    private static function with(SubscriptionState $s, ?string $status = null, ?string $priceRef = null, ?bool $cancelAtPeriodEnd = null,
        ?string $canceledAt = null, PendingChange|false|null $pending = null, PendingUpdate|false|null $update = null): SubscriptionState
    {
        return $s->with(status: $status ?? $s->status, observedAt: Timestamp::format(Carbon::now()), priceRef: $priceRef ?? $s->priceRef,
            cancelAtPeriodEnd: $cancelAtPeriodEnd ?? $s->cancelAtPeriodEnd, canceledAt: $canceledAt ?? $s->canceledAt,
            pendingChange: $pending === false ? null : ($pending ?? $s->pendingChange), sequence: $s->sequence === null ? null : $s->sequence + 1,
            pendingUpdate: $update === false ? null : ($update ?? $s->pendingUpdate), origin: SubscriptionState::ORIGIN_WEBHOOK);
    }

    public function verify(WebhookRequest $request): VerifiedNotification
    {
        $secret = $request->credentials->get('webhook_secret');
        $header = $request->header(self::SIGNATURE_HEADER) ?? '';

        if ($this->allowedSourceIps !== null && !in_array($request->clientIp, $this->allowedSourceIps, true)) {
            throw new WebhookVerificationException('Source IP not allowed.');
        }

        if ($secret === null || $secret === '' || !preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/D', $header, $m)) {
            throw new WebhookVerificationException('Missing signature or secret.');
        }

        if (abs($request->receivedAt->getTimestamp() - (int) $m[1]) > self::TOLERANCE_SECONDS) {
            throw new WebhookVerificationException('Signature timestamp outside tolerance.');
        }

        if (!hash_equals(hash_hmac('sha256', $m[1] . '.' . $request->rawBody, $secret), $m[2])) {
            throw new WebhookVerificationException('Signature mismatch.');
        }

        $body = json_decode($request->rawBody, true);

        if (!is_array($body) || !is_string($body['id'] ?? null) || !is_string($body['type'] ?? null) || !is_bool($body['livemode'] ?? null)) {
            throw new WebhookVerificationException('Malformed notification.');
        }

        return new VerifiedNotification(
            $body['id'],
            $body['type'],
            $body['livemode'] ? 'live' : 'test',
            is_string($body['account'] ?? null) ? $body['account'] : '',
            VerifiedNotification::hashBody($request->rawBody),
            is_array($body['data'] ?? null) ? $body['data'] : [],
        );
    }

    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        $data = $notification->data;
        $text = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;

        if (in_array($notification->eventType, ['subscription.created', 'subscription.updated', 'subscription.deleted'], true)) {
            return new ProviderFacts(new SubscriptionState(
                (string) $data['subscription_id'],
                (string) $data['status'],
                (string) $data['occurred_at'],
                (string) ($data['plan'] ?? ''),
                (string) ($data['price'] ?? ''),
                $text('period_start'),
                $text('period_end'),
                ($data['cancel_at_period_end'] ?? false) === true,
                $text('canceled_at'),
                isset($data['pending_price']) ? new PendingChange((string) $data['pending_price'], (string) $data['pending_at']) : null,
                $text('customer'),
                $text('local_ref'),
                isset($data['sequence']) ? (int) $data['sequence'] : null,
                trialEndsAt: $text('trial_end'),
                pendingUpdate: isset($data['update_price'], $data['update_invoice'])
                    ? new PendingUpdate((string) $data['update_price'], (string) $data['update_invoice']) : null,
            ));
        }

        $invoice = isset($data['invoice_id']) ? new SubscriptionInvoice(
            (string) $data['invoice_id'],
            (string) $data['subscription_id'],
            (string) ($data['billing_reason'] ?? 'cycle'),
            $text('period_start'),
            $text('period_end'),
            (string) ($data['plan'] ?? ''),
            (string) ($data['price'] ?? ''),
            $text('local_ref'),
            (int) ($data['attempt'] ?? 1),
            $text('next_attempt_at'),
            isset($data['service_periods']) ? array_map(\Elcreator\aFina\ServicePeriods\ServicePeriod::fromArray(...), $data['service_periods']) : null,
        ) : null;

        $kind = match ($notification->eventType) {
            'payment.pending' => FactKind::PENDING,
            'payment.approved' => FactKind::APPROVED,
            'capture.reversed' => FactKind::CAPTURE_REVERSED,
            'payment.captured', 'charge.succeeded', 'invoice.paid' => FactKind::CAPTURE,
            'payment.failed', 'invoice.payment_failed' => FactKind::FAILURE,
            'payment.expired' => FactKind::EXPIRED,
            'payment.canceled' => FactKind::CANCELED,
            'refund.succeeded' => FactKind::REFUND,
            'refund.pending' => FactKind::REFUND_PENDING,
            'refund.failed' => FactKind::REFUND_FAILED,
            default => null,
        };

        if ($kind === null) {
            return ProviderFacts::none();
        }

        $refund = in_array($kind, [FactKind::REFUND, FactKind::REFUND_PENDING, FactKind::REFUND_FAILED], true);

        return new ProviderFacts(new ProviderFact(
            $kind,
            match (true) {
                $kind === FactKind::CAPTURE => (string) $data['capture_id'],
                $refund => (string) $data['refund_id'],
                $kind === FactKind::CAPTURE_REVERSED => (string) $data['reversal_id'],
                $invoice !== null => $kind->value . ':' . $invoice->invoiceRef . ':' . $invoice->attempt,
                default => $kind->value . ':' . $data['payment_id'],
            },
            (string) $data['payment_id'],
            isset($data['payment_ref']) ? (string) $data['payment_ref'] : null,
            in_array($kind, [FactKind::CAPTURE, FactKind::REFUND, FactKind::REFUND_PENDING, FactKind::CAPTURE_REVERSED], true) || ($invoice !== null && isset($data['amount_minor']))
                ? new Money((int) $data['amount_minor'], (string) $data['currency']) : null,
            (string) $data['occurred_at'],
            (string) ($data['method'] ?? ''),
            ['event_id' => $notification->providerEventId, 'type' => $notification->eventType],
            is_string($data['failure_code'] ?? null) && preg_match(ProviderFact::REASON, $data['failure_code']) ? $data['failure_code'] : '',
            $refund && isset($data['refund_ref']) ? (string) $data['refund_ref'] : null,
            ($refund || $kind === FactKind::CAPTURE_REVERSED) && isset($data['capture_id']) ? (string) $data['capture_id'] : null,
            array_map(static fn ($fee) => PaymentFee::fromArray($fee), array_values(is_array($data['fees'] ?? null) ? $data['fees'] : [])),
            $invoice,
        ));
    }

    /** The signature header value for a body, as the simulated provider would send it. */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * A hash of digits only can read as card data (PanScanner), which refuses the event; a letter then breaks it.
     * Other ids keep the shape that package tests recompute.
     */
    private static function id(string $prefix, string $key): string
    {
        $hash = substr(hash('sha256', $key), 0, 16);

        return $prefix . (ctype_digit($hash) ? 'x' : '') . $hash;
    }
}
