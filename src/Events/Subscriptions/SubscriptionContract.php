<?php

namespace Elcreator\aFina\Events\Subscriptions;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\ServicePeriods\ServicePeriod;

/**
 * Subscription event contract v1: the payload of `SubscriptionChanged`, `SubscriptionInvoicePaid` and
 * `SubscriptionInvoiceFailed` (resources/schemas/subscription-events.v1.json). The outbox refuses such an
 * event that breaks it. The subject is the provider subscription (entity type `subscription`, entity id
 * `<connection id>:<subscription_id>`), so state changes and invoices of one subscription share an aggregate.
 *
 * State, not money: the money of a paid invoice is the payment's own `PaymentCaptured`. Members are closed
 * and carry provider references only: the subscriber is the opaque `local_ref` the site passed at checkout.
 */
final class SubscriptionContract
{
    public const VERSION = 1;

    public const CHANGED = 'SubscriptionChanged';
    public const INVOICE_PAID = 'SubscriptionInvoicePaid';
    public const INVOICE_FAILED = 'SubscriptionInvoiceFailed';
    public const TYPES = [self::CHANGED, self::INVOICE_PAID, self::INVOICE_FAILED];

    public const ENTITY = 'subscription';

    public const INCOMPLETE = 'incomplete';
    /** In a free trial; consumers see it as active while `subscriptions.trialing_as_active` is on, with `trial` true. */
    public const TRIALING = 'trialing';
    public const ACTIVE = 'active';
    public const PAST_DUE = 'past_due';
    public const CANCELED = 'canceled';
    /** In lifecycle order: of two states observed at the same instant, the later one in this list wins. */
    public const STATUSES = [self::INCOMPLETE, self::TRIALING, self::ACTIVE, self::PAST_DUE, self::CANCELED];

    /** Why an invoice was raised: the first period, a renewal, a price change (proration top-up), anything else. */
    public const BILLING_REASONS = ['create', 'cycle', 'update', 'other'];

    public const ENVIRONMENTS = ['live', 'test'];

    public const PROVIDER = '/^[a-z][a-z0-9_.-]{1,63}$/D';
    public const REASON = '/^[a-z0-9][a-z0-9_.-]{0,63}$/D';

    /** Provider subscription and invoice ids; short enough for `<connection id>:<subscription_id>` to be an entity id. */
    public const MAX_REF = 128;

    /** Members per type, in payload order. */
    public const MEMBERS = [
        self::CHANGED => ['subscription_id', 'provider', 'provider_account', 'environment', 'status', 'previous_status', 'plan_ref', 'price_ref',
            'current_period_start', 'current_period_end', 'cancel_at_period_end', 'canceled_at', 'pending_change', 'pending_update', 'trial',
            'trial_ends_at', 'local_ref', 'revision', 'observed_at'],
        self::INVOICE_PAID => ['invoice_id', 'subscription_id', 'provider', 'provider_account', 'environment', 'payment_id', 'fact_id', 'amount_minor',
            'currency', 'paid_at', 'billing_reason', 'period_start', 'period_end', 'plan_ref', 'price_ref', 'local_ref', 'service_periods'],
        self::INVOICE_FAILED => ['invoice_id', 'subscription_id', 'provider', 'provider_account', 'environment', 'amount_minor', 'currency', 'failed_at',
            'attempt', 'next_attempt_at', 'reason', 'billing_reason', 'period_start', 'period_end', 'plan_ref', 'price_ref', 'local_ref'],
    ];

    public const REQUIRED = [
        self::CHANGED => ['subscription_id', 'provider', 'provider_account', 'environment', 'status', 'plan_ref', 'price_ref', 'cancel_at_period_end',
            'revision', 'observed_at'],
        self::INVOICE_PAID => ['invoice_id', 'subscription_id', 'provider', 'provider_account', 'environment', 'payment_id', 'fact_id', 'amount_minor',
            'currency', 'paid_at', 'billing_reason'],
        self::INVOICE_FAILED => ['invoice_id', 'subscription_id', 'provider', 'provider_account', 'environment', 'failed_at', 'attempt', 'reason',
            'billing_reason'],
    ];

    public const PENDING_CHANGE_MEMBERS = ['price_ref', 'effective_at'];
    /** A price change waiting for its unpaid update invoice: that invoice and the price it moves to (in JCS order). */
    public const PENDING_UPDATE_MEMBERS = ['invoice_id', 'price_ref'];

    /**
     * Minimisation policy for a consumer of these events, e.g. a subscriptions package: every member of the three
     * types, which carry no personal data. The default observe view keeps only id, status, time and environment.
     * Install it for the consumer id unless the site owner configured one (docs/integration/analytics-edge.md, Minimisation).
     */
    public const MINIMISATION = [
        'mode' => Minimiser::ALLOWLIST,
        'allow' => ['/subscription_id', '/invoice_id', '/provider', '/provider_account', '/environment', '/status', '/previous_status', '/plan_ref',
            '/price_ref', '/current_period_start', '/current_period_end', '/cancel_at_period_end', '/canceled_at', '/pending_change', '/pending_update',
            '/trial', '/trial_ends_at', '/local_ref',
            '/revision', '/observed_at', '/payment_id', '/fact_id', '/amount_minor', '/currency', '/paid_at', '/failed_at', '/attempt',
            '/next_attempt_at', '/reason', '/billing_reason', '/period_start', '/period_end', '/service_periods'],
        'mask' => [],
    ];

    public static function applies(string $eventType): bool
    {
        return in_array($eventType, self::TYPES, true);
    }

    /** Position of a status in the lifecycle; -1 for an unknown one. */
    public static function rank(string $status): int
    {
        $rank = array_search($status, self::STATUSES, true);

        return $rank === false ? -1 : $rank;
    }

    /** @throws InvalidEventException listing every offending member as `/payload/...` */
    public static function assertValid(IntegrationEvent $event): void
    {
        if (!self::applies($event->event_type)) {
            return;
        }

        $errors = $event->schema_version === self::VERSION ? [] : ['/schema_version' => 'must be ' . self::VERSION];

        if ($event->source_entity_type !== self::ENTITY) {
            $errors['/source_entity_type'] = 'must be ' . self::ENTITY;
        }

        foreach (self::errors($event->event_type, $event->payload) as $pointer => $reason) {
            $errors['/payload' . $pointer] = $reason;
        }

        if ($errors !== []) {
            throw self::exception($event->event_type, $errors);
        }
    }

    /** @param array<string, string> $errors pointer => reason */
    public static function exception(string $type, array $errors): InvalidEventException
    {
        $list = implode('; ', array_map(static fn ($p, $r) => "$p $r", array_keys($errors), $errors));

        return new InvalidEventException(array_keys($errors), "$type breaks the subscription event contract v" . self::VERSION . ": $list.");
    }

    /**
     * @param mixed $payload as published (arrays) or decoded from JSON (stdClass objects)
     * @return array<string, string> JSON Pointer within the payload => what it must be; empty when valid
     */
    public static function errors(string $type, mixed $payload): array
    {
        if (!self::applies($type)) {
            return ['' => 'is not a subscription event type'];
        }

        $payload = self::object($payload);

        if ($payload === null) {
            return ['' => 'must be an object'];
        }

        $errors = [];

        foreach (self::REQUIRED[$type] as $member) {
            if (!array_key_exists($member, $payload)) {
                $errors["/$member"] = 'is required';
            }
        }

        foreach ($payload as $member => $value) {
            $member = (string) $member;

            if (!in_array($member, self::MEMBERS[$type], true)) {
                $errors['/' . str_replace(['~', '/'], ['~0', '~1'], $member)] = "is not a member of $type";

                continue;
            }

            $reason = self::member($member, $value);

            if ($reason !== null) {
                $errors["/$member"] = $reason;
            }
        }

        if (array_key_exists('amount_minor', $payload) !== array_key_exists('currency', $payload)) {
            $errors['/currency'] ??= 'goes with amount_minor';
        }

        return $errors;
    }

    private static function member(string $member, mixed $v): ?string
    {
        return match ($member) {
            'subscription_id', 'invoice_id' => EventValidator::boundedString($v, 1, self::MAX_REF) ? null : 'must be a string of 1 to ' . self::MAX_REF . ' characters',
            'provider' => is_string($v) && preg_match(self::PROVIDER, $v) ? null : 'must be a lowercase provider id',
            'provider_account' => EventValidator::boundedString($v, 0, 191) ? null : 'must be a string of at most 191 characters',
            'environment' => in_array($v, self::ENVIRONMENTS, true) ? null : 'must be live or test',
            'status', 'previous_status' => in_array($v, self::STATUSES, true) ? null : 'must be one of ' . implode(', ', self::STATUSES),
            'plan_ref', 'price_ref' => EventValidator::boundedString($v, 0, 191) ? null : 'must be a string of at most 191 characters',
            'local_ref', 'payment_id', 'fact_id' => EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters',
            'current_period_start', 'current_period_end', 'canceled_at', 'observed_at', 'paid_at', 'failed_at', 'next_attempt_at',
            'period_start', 'period_end', 'trial_ends_at' => is_string($v) && Timestamp::parse($v) !== null ? null : 'must be an RFC 3339 UTC time with milliseconds',
            'cancel_at_period_end', 'trial' => is_bool($v) ? null : 'must be a boolean',
            'revision', 'attempt' => is_int($v) && $v >= 1 && $v <= Jcs::MAX_SAFE_INT ? null : 'must be a positive integer',
            'amount_minor' => is_int($v) && $v >= 0 && $v <= Jcs::MAX_SAFE_INT ? null : 'must be a non-negative integer of minor units',
            'currency' => is_string($v) && CurrencyTable::exponent($v) !== null ? null : 'must be an ISO 4217 code',
            'billing_reason' => in_array($v, self::BILLING_REASONS, true) ? null : 'must be one of ' . implode(', ', self::BILLING_REASONS),
            'reason' => is_string($v) && preg_match(self::REASON, $v) ? null : 'must be a lowercase code of at most 64 characters',
            'pending_change' => self::pendingChange($v),
            'pending_update' => self::pendingUpdate($v),
            'service_periods' => self::servicePeriods($v),
            default => null,
        };
    }

    private static function pendingChange(mixed $v): ?string
    {
        $object = self::object($v);

        if ($object === null || array_keys($object) !== self::PENDING_CHANGE_MEMBERS) {
            return 'must be an object of price_ref and effective_at';
        }

        return EventValidator::boundedString($object['price_ref'], 1, 191) && is_string($object['effective_at']) && Timestamp::parse($object['effective_at']) !== null
            ? null : 'must name a price_ref of 1 to 191 characters and an RFC 3339 UTC effective_at';
    }

    private static function pendingUpdate(mixed $v): ?string
    {
        $object = self::object($v);

        return $object !== null && array_keys($object) === self::PENDING_UPDATE_MEMBERS && EventValidator::boundedString($object['price_ref'], 1, 191)
            && EventValidator::boundedString($object['invoice_id'], 1, self::MAX_REF)
            ? null : 'must be an object of an invoice_id of 1 to ' . self::MAX_REF . ' and a price_ref of 1 to 191 characters';
    }

    private static function servicePeriods(mixed $v): ?string
    {
        if (!is_array($v) || !array_is_list($v)) {
            return 'must be a list of service periods';
        }

        try {
            ServicePeriod::assertList(array_map(static function (mixed $item): ServicePeriod {
                $data = json_decode((string) json_encode($item), true);

                // Every member is there, null for an unknown fact, and no other one.
                if (!is_array($data) || array_diff(ServicePeriod::MEMBERS, array_keys($data)) !== [] || array_diff(array_keys($data), ServicePeriod::MEMBERS) !== []) {
                    throw new \InvalidArgumentException('A service period has the members ' . implode(', ', ServicePeriod::MEMBERS) . '.');
                }

                return ServicePeriod::fromArray($data);
            }, $v));
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return 'must be valid service periods: ' . $e->getMessage();
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function object(mixed $v): ?array
    {
        if ($v instanceof \stdClass) {
            return get_object_vars($v);
        }

        return is_array($v) && ($v === [] || !array_is_list($v)) ? $v : null;
    }
}
