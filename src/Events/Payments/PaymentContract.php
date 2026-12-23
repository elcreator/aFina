<?php

namespace Elcreator\aFina\Events\Payments;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;

/**
 * Payment event contract v1: the payload of `PaymentCaptured`, `PaymentRefunded` and `PaymentFailed`
 * from any source (resources/schemas/payment-events.v1.json). The outbox refuses such an event that
 * breaks it. Members are closed per type; data only one source knows goes into `extras`.
 */
final class PaymentContract
{
    public const VERSION = 1;

    public const CAPTURED = 'PaymentCaptured';
    public const REFUNDED = 'PaymentRefunded';
    public const FAILED = 'PaymentFailed';
    public const TYPES = [self::CAPTURED, self::REFUNDED, self::FAILED];

    public const LEDGER_KINDS = ['deposit', 'final', 'manual'];
    public const ENVIRONMENTS = ['live', 'test'];

    public const REQUIRED = ['amount_minor', 'currency', 'ledger_kind', 'provider', 'provider_ref', 'environment', 'allocations', 'fees'];

    /** Members per type, in payload order. */
    public const MEMBERS = [
        self::CAPTURED => ['fact_id', 'parent_fact_id', 'payment_id', 'transaction_id', 'provider', 'provider_ref', 'provider_account',
            'amount_minor', 'currency', 'captured_at', 'ledger_kind', 'method_code', 'environment', 'context', 'allocations', 'fees',
            'treatment', 'backfill', 'extras'],
        self::REFUNDED => ['fact_id', 'parent_fact_id', 'payment_id', 'transaction_id', 'refund_id', 'provider', 'provider_ref',
            'parent_provider_ref', 'refund_of', 'provider_account', 'amount_minor', 'currency', 'refunded_at', 'reason', 'ledger_kind',
            'method_code', 'environment', 'context', 'allocations', 'lines', 'invoice_ref', 'fees', 'backfill', 'extras'],
        self::FAILED => ['fact_id', 'payment_id', 'status', 'outcome', 'reason', 'provider', 'provider_ref', 'amount_minor', 'currency',
            'failed_at', 'ledger_kind', 'method_code', 'environment', 'allocations', 'fees', 'backfill', 'extras'],
    ];

    public const ALLOCATION_MEMBERS = ['allocation_id', 'commerce_source', 'order_local_id', 'amount_minor'];
    public const FEE_MEMBERS = ['amount_minor', 'currency', 'kind', 'direction'];
    public const FEE_DIRECTIONS = [PaymentFee::CHARGED, PaymentFee::RETURNED];
    public const LINE_MEMBERS = ['line_key', 'quantity', 'amount_minor'];
    public const REFERENCE_MEMBERS = ['fact_id', 'provider_ref'];
    public const TREATMENT_MEMBERS = ['role', 'voucher_treatment', 'movement_ref'];

    /** What a consumer does with the money of a capture that carries a treatment (docs/payment-events.md#treatment). */
    public const TREATMENT_ROLES = ['payment', 'discount', 'review'];
    public const VOUCHER_TREATMENTS = ['single_purpose', 'multi_purpose', 'promotional', 'customer_credit', 'unknown'];

    public const PROVIDER = '/^[a-z][a-z0-9_.-]{1,63}$/D';
    public const FEE_KIND = '/^[a-z][a-z0-9_]{0,31}$/D';
    public const OUTCOME = '/^[a-z][a-z_]{0,31}$/D';
    public const QUANTITY = '/^\d{1,12}(\.\d{1,6})?$/D';

    public static function applies(string $eventType): bool
    {
        return in_array($eventType, self::TYPES, true);
    }

    /** @throws InvalidEventException listing every offending member as `/payload/...` */
    public static function assertValid(IntegrationEvent $event): void
    {
        if (!self::applies($event->event_type)) {
            return;
        }

        $errors = $event->schema_version === self::VERSION ? [] : ['/schema_version' => 'must be ' . self::VERSION];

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

        return new InvalidEventException(array_keys($errors), "$type breaks the payment event contract v" . self::VERSION . ": $list.");
    }

    /**
     * @param mixed $payload the payload as published (arrays) or decoded from JSON (stdClass for empty objects)
     * @return array<string, string> JSON Pointer within the payload => what it must be; empty when valid
     */
    public static function errors(string $type, mixed $payload): array
    {
        if (!self::applies($type)) {
            return ['' => 'is not a payment event type'];
        }

        $payload = self::object($payload);

        if ($payload === null) {
            return ['' => 'must be an object'];
        }

        $errors = [];

        foreach (self::REQUIRED as $member) {
            if (!array_key_exists($member, $payload)) {
                $errors["/$member"] = 'is required';
            }
        }

        foreach ($payload as $member => $value) {
            $member = (string) $member;
            $pointer = self::pointer('', $member);

            if (!in_array($member, self::MEMBERS[$type], true)) {
                $errors[$pointer] = "is not a member of $type; source-specific data goes into extras";

                continue;
            }

            $errors += self::member($type, $member, $value, $pointer, $payload);
        }

        return $errors;
    }

    /** @return array<string, string> */
    public static function allocationErrors(mixed $item, string $pointer = ''): array
    {
        return self::item($item, $pointer, self::ALLOCATION_MEMBERS, ['commerce_source', 'order_local_id'], static fn (string $k, mixed $v) => match ($k) {
            'allocation_id' => EventValidator::boundedString($v, 1, 64) ? null : 'must be a string of 1 to 64 characters',
            'commerce_source' => EventValidator::boundedString($v, 1, 64) ? null : 'must be a string of 1 to 64 characters',
            'order_local_id' => EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters',
            'amount_minor' => self::minor($v, 0) ? null : 'must be a non-negative integer of minor units',
        });
    }

    /** @return array<string, string> */
    public static function feeErrors(mixed $item, string $pointer = ''): array
    {
        return self::item($item, $pointer, self::FEE_MEMBERS, ['amount_minor', 'currency', 'kind'], static fn (string $k, mixed $v) => match ($k) {
            'amount_minor' => self::minor($v, 0) ? null : 'must be a non-negative integer of minor units',
            'currency' => self::currency($v) ? null : 'must be an ISO 4217 code',
            'kind' => is_string($v) && preg_match(self::FEE_KIND, $v) ? null : 'must be a lowercase code such as processing or platform',
            'direction' => in_array($v, self::FEE_DIRECTIONS, true) ? null : 'must be charged or returned',
        });
    }

    /** @return array<string, string> */
    public static function lineErrors(mixed $item, string $pointer = ''): array
    {
        return self::item($item, $pointer, self::LINE_MEMBERS, ['line_key', 'amount_minor'], static fn (string $k, mixed $v) => match ($k) {
            'line_key' => EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters',
            'quantity' => is_string($v) && preg_match(self::QUANTITY, $v) ? null : 'must be a decimal string such as 2 or 1.5',
            'amount_minor' => self::minor($v, 0) ? null : 'must be a non-negative integer of minor units',
        });
    }

    /** @return array<string, string> */
    public static function referenceErrors(mixed $item, string $pointer = ''): array
    {
        $errors = self::item($item, $pointer, self::REFERENCE_MEMBERS, [], static fn (string $k, mixed $v) => EventValidator::boundedString($v, 1, 191)
            ? null : 'must be a string of 1 to 191 characters');
        $object = self::object($item);

        if ($errors === [] && !isset($object['fact_id']) && !isset($object['provider_ref'])) {
            $errors[$pointer] = 'must name the capture by fact_id or provider_ref';
        }

        return $errors;
    }

    /** @return array<string, string> */
    public static function treatmentErrors(mixed $item, string $pointer = ''): array
    {
        $errors = self::item($item, $pointer, self::TREATMENT_MEMBERS, self::TREATMENT_MEMBERS, static fn (string $k, mixed $v) => match ($k) {
            'role' => in_array($v, self::TREATMENT_ROLES, true) ? null : 'must be ' . self::either(self::TREATMENT_ROLES),
            'voucher_treatment' => in_array($v, self::VOUCHER_TREATMENTS, true) ? null : 'must be ' . self::either(self::VOUCHER_TREATMENTS),
            'movement_ref' => EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters',
        });
        $object = self::object($item);

        // An unknown treatment is never booked by default: it waits for the accountant.
        if ($errors === [] && ($object['voucher_treatment'] === 'unknown') !== ($object['role'] === 'review')) {
            $errors[$pointer . '/role'] = 'must be review exactly when voucher_treatment is unknown';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function member(string $type, string $member, mixed $v, string $pointer, array $payload): array
    {
        $reason = match ($member) {
            'amount_minor' => self::minor($v, 1) ? null : 'must be a positive integer of minor units',
            'currency' => self::currency($v) ? null : 'must be an ISO 4217 code',
            'ledger_kind' => in_array($v, self::LEDGER_KINDS, true) ? null : 'must be ' . self::either(self::LEDGER_KINDS) . ' (a refund keeps the kind of its capture)',
            'provider' => is_string($v) && preg_match(self::PROVIDER, $v) ? null : 'must be a lowercase provider id',
            'provider_ref' => EventValidator::boundedString($v, 1, 191) || ($type === self::FAILED && $v === null)
                ? null : 'must be a string of 1 to 191 characters' . ($type === self::FAILED ? ' or null' : ''),
            'environment' => in_array($v, self::ENVIRONMENTS, true) ? null : 'must be ' . self::either(self::ENVIRONMENTS),
            'parent_fact_id' => $type === self::CAPTURED
                ? ($v === null ? null : 'must be null on a capture')
                : (EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters'),
            'fact_id', 'payment_id', 'transaction_id', 'refund_id', 'parent_provider_ref' => EventValidator::boundedString($v, 1, 191)
                ? null : 'must be a string of 1 to 191 characters',
            'invoice_ref' => EventValidator::boundedString($v, 1, 128) ? null : 'must be a string of 1 to 128 characters',
            'provider_account' => EventValidator::boundedString($v, 0, 191) ? null : 'must be a string of at most 191 characters',
            'method_code' => EventValidator::boundedString($v, 0, 64) ? null : 'must be a string of at most 64 characters',
            'captured_at', 'refunded_at', 'failed_at' => is_string($v) && Timestamp::parse($v) !== null ? null : 'must be an RFC 3339 UTC time with milliseconds',
            'reason' => EventValidator::boundedString($v, 0, 255) ? null : 'must be a string of at most 255 characters',
            'status' => $v === 'failed' ? null : 'must be failed',
            'outcome' => is_string($v) && preg_match(self::OUTCOME, $v) ? null : 'must be a lowercase code',
            'context' => self::object($v) !== null ? null : 'must be an object',
            'backfill' => $v === true ? null : 'must be true, or be omitted',
            'extras' => $v instanceof \stdClass || (is_array($v) && $v !== [] && !array_is_list($v)) ? null : 'must be an object (omit it when empty)',
            default => null,
        };

        if ($reason !== null) {
            return [$pointer => $reason];
        }

        return match ($member) {
            'allocations' => self::allocations($v, $pointer, $payload),
            'fees' => self::list($v, $pointer, self::feeErrors(...)),
            'lines' => self::list($v, $pointer, self::lineErrors(...)),
            'refund_of' => self::referenceErrors($v, $pointer),
            'treatment' => self::treatmentErrors($v, $pointer),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function allocations(mixed $v, string $pointer, array $payload): array
    {
        $errors = self::list($v, $pointer, self::allocationErrors(...));

        if ($errors === [] && is_array($v) && is_int($payload['amount_minor'] ?? null)) {
            $sum = array_sum(array_map(static fn ($a) => self::object($a)['amount_minor'] ?? 0, $v));

            if ($sum > $payload['amount_minor']) {
                $errors[$pointer] = 'must not allocate more than amount_minor';
            }
        }

        return $errors;
    }

    /**
     * @param \Closure(mixed, string): array<string, string> $check
     * @return array<string, string>
     */
    private static function list(mixed $v, string $pointer, \Closure $check): array
    {
        if (!is_array($v) || !array_is_list($v)) {
            return [$pointer => 'must be a list (empty when there is none)'];
        }

        $errors = [];

        foreach ($v as $i => $item) {
            $errors += $check($item, "$pointer/$i");
        }

        return $errors;
    }

    /**
     * @param list<string> $members
     * @param list<string> $required
     * @param \Closure(string, mixed): ?string $check
     * @return array<string, string>
     */
    private static function item(mixed $item, string $pointer, array $members, array $required, \Closure $check): array
    {
        $object = self::object($item);

        if ($object === null) {
            return [$pointer => 'must be an object'];
        }

        $errors = [];

        foreach ($required as $member) {
            if (!array_key_exists($member, $object)) {
                $errors["$pointer/$member"] = 'is required';
            }
        }

        foreach ($object as $member => $value) {
            $at = self::pointer($pointer, (string) $member);
            $reason = in_array($member, $members, true) ? $check((string) $member, $value) : 'is not a member; allowed: ' . implode(', ', $members);

            if ($reason !== null) {
                $errors[$at] = $reason;
            }
        }

        return $errors;
    }

    /** @return array<string, mixed>|null an object as an array, or null when it is not one */
    public static function object(mixed $v): ?array
    {
        if ($v instanceof \stdClass) {
            return get_object_vars($v);
        }

        return is_array($v) && ($v === [] || !array_is_list($v)) ? $v : null;
    }

    private static function minor(mixed $v, int $min): bool
    {
        return is_int($v) && $v >= $min && $v <= Jcs::MAX_SAFE_INT;
    }

    private static function currency(mixed $v): bool
    {
        return is_string($v) && CurrencyTable::exponent($v) !== null;
    }

    /** @param list<string> $values */
    private static function either(array $values): string
    {
        $last = array_pop($values);

        return $values === [] ? $last : implode(', ', $values) . ' or ' . $last;
    }

    private static function pointer(string $base, string $key): string
    {
        return $base . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
    }
}
