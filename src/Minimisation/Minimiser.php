<?php

namespace Elcreator\aFina\Minimisation;

use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\EventValidator;

/**
 * Builds the view of a stored record one consumer may see. Filtering and the card scan
 * run first; the view's payload_hash is computed over the filtered payload only, and
 * every removed or masked path is listed in transport.redactions.
 *
 * Per consumer id: `observe` (default) keeps an opaque id, status, amount, currency,
 * time, environment, a `backfill: true` marker and an order's `payment_method`; `allowlist` keeps the listed JSON
 * Pointers (`*` matches one segment, but never the top-level `extras`: source-specific data
 * reaches a consumer only when its policy names `/extras`) and may mask listed ones (strings, ints and floats, the result is a string) to their last
 * 4 characters; `full` keeps the payload. Observe and analytics drop `extras` and `fees`.
 * `analytics` is the observe view plus `method_code` and the order link of each allocation
 * (`commerce_source`, `order_local_id`): conversions with a value, nothing about the payer or
 * the provider account.
 */
final class Minimiser
{
    public const OBSERVE = 'observe';
    public const ALLOWLIST = 'allowlist';
    public const FULL = 'full';
    public const ANALYTICS = 'analytics';

    /** Event types whose payload is an order snapshot, the only ones whose `payment_method` observe keeps. */
    public const ORDER_EVENTS = ['OrderCreated', 'OrderUpdated'];

    /**
     * @param array<string, array{mode?: string, allow?: list<string>, mask?: list<string>}> $recipients
     * @param array{mode?: string, allow?: list<string>, mask?: list<string>} $default
     */
    public function __construct(private array $recipients = [], private array $default = ['mode' => self::OBSERVE])
    {
        foreach ([$default, ...array_values($recipients)] as $policy) {
            if (!in_array($policy['mode'] ?? self::OBSERVE, [self::OBSERVE, self::ALLOWLIST, self::FULL, self::ANALYTICS], true)) {
                throw new \InvalidArgumentException('A minimisation mode is observe, allowlist, full or analytics.');
            }
        }
    }

    /** @param array<string, mixed> $config the `minimisation` config section */
    public static function fromConfig(array $config): self
    {
        return new self((array) ($config['recipients'] ?? []), (array) ($config['default'] ?? ['mode' => self::OBSERVE]));
    }

    /** @throws ForbiddenDataException */
    public function project(EventRecord $record, string $consumerId): EventRecord
    {
        $policy = $this->recipients[$consumerId] ?? $this->default;
        $mode = $policy['mode'] ?? self::OBSERVE;
        $payload = $record->event->payload;

        if ($mode === self::FULL) {
            $this->guard($payload);

            return $record;
        }

        $redactions = [];

        if ($mode === self::OBSERVE) {
            $kept = self::observe($record, $redactions);
        } elseif ($mode === self::ANALYTICS) {
            $kept = self::analytics($record, $redactions);
        } else {
            $kept = self::filter($payload, '', (array) ($policy['allow'] ?? []), $redactions);
            $kept = is_array($kept) ? $kept : [];
            self::mask($kept, '', (array) ($policy['mask'] ?? []), $redactions);
        }

        $this->guard($kept);

        $event = $record->event->withPayload($kept);

        return new EventRecord(
            $event,
            $record->stream_seq,
            $record->aggregate_key,
            $record->aggregate_seq,
            EventValidator::payloadHash($kept),
            $record->residency,
            [...$record->redactions, ...$redactions],
            $record->replay,
        );
    }

    /** @param array<array-key, mixed> $payload */
    private function guard(array $payload): void
    {
        $hit = PanScanner::find($payload);

        if ($hit !== null) {
            throw new ForbiddenDataException($hit);
        }
    }

    /**
     * @param list<array{path: string, method: string}> $redactions
     * @return array<string, mixed>
     */
    private static function observe(EventRecord $record, array &$redactions): array
    {
        $payload = $record->event->payload;
        $money = is_array($payload['money'] ?? null) ? $payload['money'] : $payload;
        $status = $payload['status'] ?? null;
        $view = ['id' => $record->event->event_id];
        $view['status'] = is_string($status) && $status !== '' ? $status : $record->event->event_type;

        if (is_int($money['amount_minor'] ?? null) && is_string($money['currency'] ?? null)) {
            $view['amount_minor'] = $money['amount_minor'];
            $view['currency'] = $money['currency'];
        }

        $view['occurred_at'] = $record->event->occurred_at;

        // Not personal data, and a consumer must be able to tell test from live on its own.
        if (in_array($payload['environment'] ?? null, ['live', 'test', 'sandbox'], true)) {
            $view['environment'] = $payload['environment'];
        }

        // A history marker (sCommerce backfill), so a consumer can treat old orders apart.
        if (($payload['backfill'] ?? null) === true) {
            $view['backfill'] = true;
        }

        // An order's payment method is not personal data: any consumer may tell a bank transfer from a card.
        // Only of order events: another event's schema may give the same key other content.
        $order = $record->event->source_entity_type === 'order' && in_array($record->event->event_type, self::ORDER_EVENTS, true);
        $method = $order ? self::paymentMethod($payload['payment_method'] ?? null, $redactions) : null;

        if ($method !== null) {
            $view['payment_method'] = $method;
        }

        foreach (array_keys($payload) as $key) {
            $key = (string) $key;
            $kept = match ($key) {
                'status' => $view['status'] === $status,
                'amount_minor', 'currency' => !is_array($payload['money'] ?? null) && isset($view[$key]),
                'environment', 'backfill', 'payment_method' => isset($view[$key]),
                default => false,
            };

            if ($key === 'money' && is_array($payload['money'])) {
                foreach (array_keys($payload['money']) as $inner) {
                    if (!in_array($inner, ['amount_minor', 'currency'], true) || !isset($view[$inner])) {
                        $redactions[] = ['path' => self::pointer('/money', (string) $inner), 'method' => 'drop'];
                    }
                }
            } elseif (!$kept) {
                $redactions[] = ['path' => self::pointer('', $key), 'method' => 'drop'];
            }
        }

        return $view;
    }

    /**
     * The `code`, `kind`, `provider` and `label` of a snapshot's payment method, by shape: strings, a kind from the
     * closed list, nothing else. Null without a string code.
     *
     * @param list<array{path: string, method: string}> $redactions
     * @return array<string, ?string>|null
     */
    private static function paymentMethod(mixed $method, array &$redactions): ?array
    {
        if (!is_array($method) || !is_string($method['code'] ?? null) || $method['code'] === '') {
            return null;
        }

        $kept = [];

        foreach ($method as $key => $value) {
            $valid = match ($key) {
                'code' => true,
                'kind' => $value === null || in_array($value, PaymentMethod::KINDS, true),
                'provider', 'label' => $value === null || is_string($value),
                default => false,
            };

            if ($valid) {
                $kept[$key] = $value;
            } else {
                $redactions[] = ['path' => self::pointer('/payment_method', (string) $key), 'method' => 'drop'];
            }
        }

        return $kept;
    }

    /**
     * @param list<array{path: string, method: string}> $redactions
     * @return array<string, mixed>
     */
    private static function analytics(EventRecord $record, array &$redactions): array
    {
        $payload = $record->event->payload;
        $observed = [];
        $view = self::observe($record, $observed);

        if (is_string($payload['method_code'] ?? null) && $payload['method_code'] !== '') {
            $view['method_code'] = $payload['method_code'];
        }

        $allocations = $payload['allocations'] ?? null;
        $inner = [];

        if (is_array($allocations) && array_is_list($allocations)) {
            $view['allocations'] = [];

            foreach ($allocations as $i => $allocation) {
                if (!is_array($allocation)) {
                    $inner[] = ['path' => '/allocations/' . $i, 'method' => 'drop'];

                    continue;
                }

                $link = [];

                foreach ($allocation as $key => $value) {
                    if (in_array($key, ['commerce_source', 'order_local_id'], true) && is_string($value)) {
                        $link[$key] = $value;
                    } else {
                        $inner[] = ['path' => self::pointer('/allocations/' . $i, (string) $key), 'method' => 'drop'];
                    }
                }

                $view['allocations'][] = $link;
            }
        }

        foreach ($observed as $redaction) {
            if (!in_array($redaction['path'], ['/allocations', '/method_code'], true) || !isset($view[substr($redaction['path'], 1)])) {
                $redactions[] = $redaction;
            }
        }

        array_push($redactions, ...$inner);

        return $view;
    }

    /**
     * Keeps allowed subtrees; every pruned path is recorded once, at its highest pruned level.
     *
     * @param list<string> $allow
     * @param list<array{path: string, method: string}> $redactions
     */
    private static function filter(mixed $value, string $pointer, array $allow, array &$redactions): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if ($pointer !== '' && self::matches($pointer, $allow, allowing: true)) {
            return $value;
        }

        // Unless the policy names it, extras goes whole, not as an empty object.
        $unnamed = $pointer === '/extras' && array_filter($allow, static fn ($p) => (explode('/', (string) $p)[1] ?? '') === 'extras') === [];

        if (!is_array($value) || $value === [] || $unnamed) {
            if ($pointer !== '') {
                $redactions[] = ['path' => $pointer, 'method' => 'drop'];
            }

            return null;
        }

        $out = [];
        $list = array_is_list($value);

        foreach ($value as $key => $child) {
            $kept = self::filter($child, self::pointer($pointer, (string) $key), $allow, $redactions);

            if ($kept !== null) {
                $out[$key] = $kept;
            }
        }

        return $list ? array_values($out) : $out;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<string> $mask
     * @param list<array{path: string, method: string}> $redactions
     */
    private static function mask(array &$node, string $pointer, array $mask, array &$redactions): void
    {
        foreach ($node as $key => &$child) {
            $at = self::pointer($pointer, (string) $key);

            if (self::matches($at, $mask, true) && (is_string($child) || is_int($child) || is_float($child))) {
                $child = self::maskString((string) $child);
                $redactions[] = ['path' => $at, 'method' => 'mask'];
            } elseif (is_array($child)) {
                self::mask($child, $at, $mask, $redactions);
            }
        }
    }

    /** Masks all but the last 4 characters (not bytes, so a multibyte one is never split). */
    private static function maskString(string $value): string
    {
        $length = mb_strlen($value, 'UTF-8');

        return $length > 4 ? str_repeat('*', $length - 4) . mb_substr($value, -4, null, 'UTF-8') : str_repeat('*', $length);
    }

    /**
     * @param list<string> $patterns
     * @param bool $allowing allowlist matching, where a `*` never matches the top-level `extras`; masks match it
     */
    private static function matches(string $pointer, array $patterns, bool $exact = false, bool $allowing = false): bool
    {
        $segments = explode('/', $pointer);

        foreach ($patterns as $pattern) {
            $p = explode('/', (string) $pattern);

            if (count($p) > count($segments) || ($exact && count($p) !== count($segments))) {
                continue;
            }

            foreach ($p as $i => $segment) {
                if ($allowing && $segment === '*' && $i === 1 && $segments[1] === 'extras') {
                    continue 2;
                }

                if ($segment !== '*' && $segment !== $segments[$i]) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    private static function pointer(string $base, string $key): string
    {
        return $base . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
    }
}
