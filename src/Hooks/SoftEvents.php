<?php

namespace Elcreator\aFina\Hooks;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Container\Container;

/**
 * String events with array payloads for packages aFina does not depend on (aCloudflare,
 * aAnalytics, other packages answering for a data subject). Nothing here may change what the
 * caller does: without an event dispatcher or listeners nothing happens, and a listener that
 * throws is skipped. Payloads never carry request bodies, secrets or card data; the only
 * client detail is the IP, and it comes from `request()->ip()` alone.
 */
final class SoftEvents
{
    /** Fired by aCloudflare while it builds its rules; aFina answers with its public webhook paths. */
    public const COLLECT_BYPASS = 'aCloudflare.CollectBypass';

    /** `{route, provider, connection_public_id, reason, ip, at}` */
    public const WEBHOOK_REJECTED = 'afina.WebhookRejected';

    /** `{reason, order_local_id, method_code, ip, at}` */
    public const PAYMENT_ATTEMPT_REFUSED = 'afina.PaymentAttemptRefused';

    /**
     * `{receipt_id, connection_id, provider, environment, event_type, code, at}`: a verified payment notification went
     * into quarantine and waits for an operator (`afina:finance-receipts --list`). Fired once per transition, after it
     * is stored; never with the notification, the payment or the customer.
     */
    public const FINANCE_RECEIPT_QUARANTINED = 'afina.FinanceReceiptQuarantined';

    /**
     * `{payment_id, connection_id, provider, environment, commerce_source, order_local_id, failure_outcome, replaced, at}`:
     * money was captured for a payment that had failed (expired, canceled, declined or replaced by a newer attempt,
     * `replaced`), so its order may be paid twice; review it or refund. Fired once the capture is stored.
     */
    public const PAYMENT_CAPTURED_AFTER_FAILURE = 'afina.PaymentCapturedAfterFailure';

    /**
     * A person decided a review of money recorded in an accounting service. Fired as `<this name>.<source>`, such as
     * `afina.ExternalMoneyDecided.zoho`, so only listeners of the movement's source are called: `{source, connection_id,
     * environment, organization, kind, remote_id, allocation_id, movement_id, decision, state, commerce_source,
     * order_local_type, order_local_id, payment_id, ledger_kind, at}`, never with the person or their reason. Fired once
     * per decision, after it is committed. A hint: ExternalMoneyLedger::find() has the state.
     */
    public const EXTERNAL_MONEY_DECIDED = 'afina.ExternalMoneyDecided';

    /** `{action, subject, dry_run}`; listeners answer for their own package. */
    public const SUBJECT_DATA = 'evo.SubjectData';

    public const WEBHOOK_REASONS = ['signature', 'unknown_connection', 'replay', 'too_large'];
    public const PAYMENT_REASONS = ['too_many_attempts', 'nothing_due', 'method_unavailable'];

    /** @param array<string, mixed> $payload */
    public static function fire(string $event, array $payload): void
    {
        self::collect($event, $payload);
    }

    /**
     * Calls each listener on its own, so one that throws neither stops the others nor reaches
     * the caller. Only the exception class is kept: its message may hold personal data.
     *
     * @param array<string, mixed> $payload
     * @return list<array{ok: true, answer: mixed}|array{ok: false, exception: class-string}>
     */
    public static function collect(string $event, array $payload): array
    {
        try {
            $app = Container::getInstance();

            if (!$app->bound('events')) {
                return [];
            }

            $events = $app->make('events');
            $listeners = method_exists($events, 'getListeners') ? $events->getListeners($event) : null;
        } catch (\Throwable) {
            return [];
        }

        if ($listeners === null) {
            // A dispatcher without per-listener access: one call, answers in order.
            try {
                return array_map(static fn ($answer) => ['ok' => true, 'answer' => $answer], array_values((array) $events->dispatch($event, [$payload])));
            } catch (\Throwable $e) {
                return [['ok' => false, 'exception' => $e::class]];
            }
        }

        $out = [];

        foreach ($listeners as $listener) {
            try {
                $out[] = ['ok' => true, 'answer' => $listener($event, [$payload])];
            } catch (\Throwable $e) {
                $out[] = ['ok' => false, 'exception' => $e::class];
            }
        }

        return $out;
    }

    /**
     * @param string $route the route's URI template, e.g. `afina/webhooks/{publicId}`
     * @param string $publicId the connection id from the URL, already held to the route's UUID pattern
     */
    public static function webhookRejected(string $route, ?string $provider, string $publicId, string $reason): void
    {
        self::fire(self::WEBHOOK_REJECTED, [
            'route' => $route,
            'provider' => $provider,
            'connection_public_id' => preg_match('/^[0-9a-f-]{36}$/D', $publicId) === 1 ? $publicId : null,
            'reason' => $reason,
            'ip' => self::ip(),
            'at' => self::now(),
        ]);
    }

    public static function paymentAttemptRefused(string $reason, ?string $orderLocalId, ?string $methodCode): void
    {
        self::fire(self::PAYMENT_ATTEMPT_REFUSED, [
            'reason' => $reason,
            'order_local_id' => $orderLocalId === '' ? null : $orderLocalId,
            'method_code' => $methodCode === '' ? null : $methodCode,
            'ip' => self::ip(),
            'at' => self::now(),
        ]);
    }

    public static function paymentCapturedAfterFailure(string $paymentId, string $connectionId, string $provider, string $environment,
        string $commerceSource, string $orderLocalId, string $failureOutcome, bool $replaced): void
    {
        self::fire(self::PAYMENT_CAPTURED_AFTER_FAILURE, [
            'payment_id' => $paymentId,
            'connection_id' => $connectionId,
            'provider' => $provider,
            'environment' => $environment,
            'commerce_source' => $commerceSource === '' ? null : $commerceSource,
            'order_local_id' => $orderLocalId === '' ? null : $orderLocalId,
            'failure_outcome' => $failureOutcome === '' ? null : $failureOutcome,
            'replaced' => $replaced,
            'at' => self::now(),
        ]);
    }

    /** @param string $code the quarantine code, such as `unknown_payment`, `binding_mismatch` or `binding_timeout` */
    public static function financeReceiptQuarantined(int $receiptId, string $connectionId, string $provider, string $environment, string $eventType,
        string $code): void
    {
        self::fire(self::FINANCE_RECEIPT_QUARANTINED, [
            'receipt_id' => $receiptId,
            'connection_id' => $connectionId,
            'provider' => $provider,
            'environment' => $environment,
            'event_type' => $eventType,
            'code' => $code,
            'at' => self::now(),
        ]);
    }

    /** @param array<string, string|null> $decided the payload of EXTERNAL_MONEY_DECIDED without `at` */
    public static function externalMoneyDecided(string $source, array $decided): void
    {
        self::fire(self::EXTERNAL_MONEY_DECIDED . '.' . $source, $decided + ['at' => self::now()]);
    }

    public static function hasListeners(string $event): bool
    {
        try {
            $app = Container::getInstance();

            return $app->bound('events') && $app->make('events')->hasListeners($event);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The client IP as the request reports it, null outside a request. Never forwarded headers directly. */
    public static function ip(): ?string
    {
        try {
            $app = Container::getInstance();

            if (!$app->bound('request')) {
                return null;
            }

            $ip = (function_exists('request') ? request() : $app->make('request'))->ip();

            return is_string($ip) && $ip !== '' ? $ip : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function now(): string
    {
        return Timestamp::format(Carbon::now());
    }
}
