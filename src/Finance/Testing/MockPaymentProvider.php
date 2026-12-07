<?php

namespace Elcreator\aFina\Finance\Testing;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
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
 * refund.succeeded or refund.failed, signed with `X-Mock-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "t.body">`
 * under the connection secret `webhook_secret`.
 *
 * An UNKNOWN outcome simulates a timeout after the payment was opened: it is kept
 * in $remote, where recovery() finds it. Remove it to simulate a timeout before.
 * Refunds work the same way with $nextRefund and $remoteRefunds; $beforeRefundAnswer runs
 * after the simulated provider applied a refund and before refund() answers, e.g. to
 * deliver its webhook first. findRefund() answers a refund it does not hold as a real provider
 * must: unknown while a request sent at the operation's last dispatch (else its creation) may
 * still be in flight ($refundWindowSeconds), not received (null) only after that.
 */
final class MockPaymentProvider implements PaymentProviderInterface, WebhookPaymentProvider, RecoversCreate, Refundable
{
    public const ID = 'mock';
    public const SIGNATURE_HEADER = 'x-mock-signature';
    public const TOLERANCE_SECONDS = 300;

    /** Status the next create() answers with. */
    public OutcomeStatus $nextOutcome = OutcomeStatus::PENDING;

    /** @var list<array<string, mixed>> serialized requests create() received */
    public array $created = [];

    public int $healthChecks = 0;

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

    /** @var list<PaymentFee> fees the simulated provider reports with a confirmed refund */
    public array $refundFees = [];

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
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_REFUND],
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

        // Derived from the idempotency key, as a real PSP deduplicates on it.
        $remote = 'mock_pay_' . substr(hash('sha256', $request->idempotencyKey), 0, 16);

        if ($this->nextOutcome === OutcomeStatus::REJECTED) {
            return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'declined');
        }

        $lost = $this->nextOutcome === OutcomeStatus::UNKNOWN;
        $opened = new PaymentResult($lost ? OutcomeStatus::PENDING : $this->nextOutcome, $remote, null, null, ['simulated' => true]);
        $this->remote[$request->idempotencyKey] = $opened->toArray();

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

    public function refund(RefundRequest $request): RefundResult
    {
        $this->refunds[] = $request->toArray();

        if (isset($this->remoteRefunds[$request->idempotencyKey])) {
            return RefundResult::fromArray($this->remoteRefunds[$request->idempotencyKey]); // a PSP deduplicates on the key
        }

        if ($this->nextRefund === OutcomeStatus::REJECTED) {
            return RefundResult::rejected('refund_declined');
        }

        $id = 're_mock_' . substr(hash('sha256', $request->idempotencyKey), 0, 16);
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

    public function verify(WebhookRequest $request): VerifiedNotification
    {
        $secret = $request->credentials->get('webhook_secret');
        $header = $request->header(self::SIGNATURE_HEADER) ?? '';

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
        $kind = match ($notification->eventType) {
            'payment.pending' => FactKind::PENDING,
            'payment.captured', 'charge.succeeded' => FactKind::CAPTURE,
            'payment.failed' => FactKind::FAILURE,
            'payment.expired' => FactKind::EXPIRED,
            'payment.canceled' => FactKind::CANCELED,
            'refund.succeeded' => FactKind::REFUND,
            'refund.failed' => FactKind::REFUND_FAILED,
            default => null,
        };

        if ($kind === null) {
            return ProviderFacts::none();
        }

        $refund = in_array($kind, [FactKind::REFUND, FactKind::REFUND_FAILED], true);

        return new ProviderFacts(new ProviderFact(
            $kind,
            match (true) {
                $kind === FactKind::CAPTURE => (string) $data['capture_id'],
                $refund => (string) $data['refund_id'],
                default => $kind->value . ':' . $data['payment_id'],
            },
            (string) $data['payment_id'],
            isset($data['payment_ref']) ? (string) $data['payment_ref'] : null,
            in_array($kind, [FactKind::CAPTURE, FactKind::REFUND], true) ? new Money((int) $data['amount_minor'], (string) $data['currency']) : null,
            (string) $data['occurred_at'],
            (string) ($data['method'] ?? ''),
            ['event_id' => $notification->providerEventId, 'type' => $notification->eventType],
            is_string($data['failure_code'] ?? null) && preg_match(ProviderFact::REASON, $data['failure_code']) ? $data['failure_code'] : '',
            $refund && isset($data['refund_ref']) ? (string) $data['refund_ref'] : null,
            $refund && isset($data['capture_id']) ? (string) $data['capture_id'] : null,
            array_map(static fn ($fee) => PaymentFee::fromArray($fee), array_values(is_array($data['fees'] ?? null) ? $data['fees'] : [])),
        ));
    }

    /** The signature header value for a body, as the simulated provider would send it. */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }
}
