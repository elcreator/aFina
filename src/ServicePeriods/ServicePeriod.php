<?php

namespace Elcreator\aFina\ServicePeriods;

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;

/**
 * One interval in which a service is supplied, or a change to one, as its source stated it. Not an accounting period
 * (Periods\Period) and no recognition entry: it says what was sold for which time, and the books decide the rest.
 *
 * What the source did not say is null and stays unknown. It is never taken from a payment, an invoice or today.
 *
 * A period that was sold never changes. An upgrade, a cancellation or a credit is an entry of its own that names the
 * `original`, so both stay readable. Amounts are signed from the view of the service: sold is positive, ended and
 * credited is negative, whatever signs a document prints.
 */
final readonly class ServicePeriod
{
    /** Service sold for the interval. With an `original` it takes the place of that one, as after an upgrade. */
    public const SERVICE = 'service';
    /** The interval of the original in which its service is not supplied after all. */
    public const ENDED = 'ended';
    /** Money given back for the original. It does not say whether the service went on. */
    public const CREDIT = 'credit';
    public const UNKNOWN = 'unknown';
    public const KINDS = [self::SERVICE, self::ENDED, self::CREDIT, self::UNKNOWN];

    public const REASONS = ['first', 'renewal', 'upgrade', 'downgrade', 'cancellation', 'refund', 'correction', 'other'];

    /** An `end` that is known not to be agreed. An unknown end is null. */
    public const OPEN = 'open';

    public const SOURCE = '/^[a-z][a-z0-9_.-]{1,63}$/D';

    /** The members that can differ between an order, its documents and the register: each states its own share and line. */
    public const SHARE = ['line', 'amount', 'amount_includes_tax', 'proration'];

    private const TYPES = ['source' => 'is_string', 'id' => 'is_string', 'kind' => 'is_string', 'reason' => 'is_string', 'subscription_id' => 'is_string',
        'billing_period_id' => 'is_string', 'original' => 'is_string', 'start' => 'is_string', 'end' => 'is_string', 'end_included' => 'is_bool',
        'time_zone' => 'is_string', 'line' => 'is_string', 'amount' => 'is_array', 'amount_includes_tax' => 'is_bool', 'proration' => 'is_array'];

    /** Members of toArray(), in order. */
    public const MEMBERS = ['source', 'id', 'kind', 'reason', 'subscription_id', 'billing_period_id', 'original', 'start', 'end', 'end_included',
        'time_zone', 'line', 'amount', 'amount_includes_tax', 'proration'];

    /**
     * @param string $source lowercase id of the system that gave the ids, such as `subscriptions`
     * @param string $id the source's own id of this interval (1 to 191 characters): the same one in every order, document,
     *        event and repeat of it, and never used for another interval
     * @param string $kind a KINDS value
     * @param string|null $start an instant (RFC 3339 UTC) or a calendar day (Y-m-d); it belongs to the service
     * @param string|null $end in the form of the start, or OPEN
     * @param bool|null $endIncluded whether the end itself belongs to the service: false for "until the next one begins"
     * @param string|null $timeZone IANA zone in which the source counts the days
     * @param string|null $subscriptionId the source's id of the subscription; null when there is none or nobody told
     * @param string|null $billingPeriodId the source's id of the billing period; one can have several service intervals
     * @param string|null $original key() of the period this one changes; needed unless it is SERVICE, and unknown when null
     * @param string|null $reason a REASONS value
     * @param string|null $line the line of the order or document it belongs to, as that one names it
     * @param Money|null $amount the part of the line or document that is for this interval
     * @param bool|null $amountIncludesTax whether that amount contains the added taxes
     */
    public function __construct(
        public string $source,
        public string $id,
        public string $kind = self::SERVICE,
        public ?string $start = null,
        public ?string $end = null,
        public ?bool $endIncluded = null,
        public ?string $timeZone = null,
        public ?string $subscriptionId = null,
        public ?string $billingPeriodId = null,
        public ?string $original = null,
        public ?string $reason = null,
        public ?string $line = null,
        public ?Money $amount = null,
        public ?bool $amountIncludesTax = null,
        public ?Proration $proration = null,
    ) {
        $text = static fn (?string $v): bool => $v === null || EventValidator::boundedString($v, 1, 191);
        $form = static fn (?string $v): ?string => match (true) {
            $v === null || $v === self::OPEN => null,
            DocumentDates::date($v) => 'day',
            Timestamp::parse($v) !== null => 'instant',
            default => 'none',
        };
        $bounds = [$form($start), $form($end)];
        $errors = array_keys(array_filter([
            'source is a lowercase id such as subscriptions' => preg_match(self::SOURCE, $source) !== 1,
            'id is 1 to 191 characters' => !EventValidator::boundedString($id, 1, 191),
            'kind is one of ' . implode(', ', self::KINDS) => !in_array($kind, self::KINDS, true),
            'reason is one of ' . implode(', ', self::REASONS) => $reason !== null && !in_array($reason, self::REASONS, true),
            'start and end are RFC 3339 UTC times with milliseconds or calendar dates Y-m-d, both in one form' => in_array('none', $bounds, true)
                || count(array_unique(array_filter($bounds))) > 1 || $start === self::OPEN,
            'the end is not before the start' => $bounds[0] !== null && $bounds[1] !== null
                && ($end < $start || ($end === $start && $endIncluded === false)),
            'endIncluded goes with an end' => $endIncluded !== null && $bounds[1] === null,
            'timeZone is an IANA zone such as Europe/Bratislava' => $timeZone !== null && !self::zone($timeZone),
            'subscriptionId, billingPeriodId and line are 1 to 191 characters' => !$text($subscriptionId) || !$text($billingPeriodId) || !$text($line),
            'original is the key of another period, source:id' => $original !== null && (self::ref($original) === null || $original === "{$source}:{$id}"),
            'what is sold has no negative amount, what is ended or credited no positive one' => $amount !== null && match ($kind) {
                self::SERVICE => $amount->amount_minor < 0,
                self::ENDED, self::CREDIT => $amount->amount_minor > 0,
                default => false,
            },
            'amountIncludesTax goes with an amount' => $amountIncludesTax !== null && $amount === null,
            'the full price is in the currency of the amount' => $amount !== null && $proration?->full !== null && $proration->full->currency !== $amount->currency,
        ]));

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid service period: ' . implode('; ', $errors) . '.');
        }
    }

    /** A period that is there, but of which nothing else could be read. */
    public static function unknown(string $source, string $id): self
    {
        return new self($source, $id, self::UNKNOWN);
    }

    /** The identity of the interval everywhere: `source:id`. */
    public function key(): string
    {
        return $this->source . ':' . $this->id;
    }

    /** @return array{string, string}|null source and id of a key() */
    public static function ref(string $key): ?array
    {
        $parts = explode(':', $key, 2);

        return count($parts) === 2 && preg_match(self::SOURCE, $parts[0]) === 1 && EventValidator::boundedString($parts[1], 1, 191) ? $parts : null;
    }

    /**
     * The facts the source did not give: `kind`, `original`, `start`, `end`, `end_included`, `time_zone`, `amount`,
     * `amount_includes_tax`. Ids, the reason and the proration are not listed: not every service has them.
     *
     * @return list<string>
     */
    public function unknowns(): array
    {
        return array_keys(array_filter([
            'kind' => $this->kind === self::UNKNOWN,
            'original' => $this->original === null && in_array($this->kind, [self::ENDED, self::CREDIT], true),
            'start' => $this->start === null,
            'end' => $this->end === null,
            'end_included' => $this->end !== null && $this->end !== self::OPEN && $this->endIncluded === null,
            'time_zone' => $this->timeZone === null,
            'amount' => $this->amount === null,
            'amount_includes_tax' => $this->amount !== null && $this->amountIncludesTax === null,
        ]));
    }

    /**
     * The first calendar day of the service. A day the source stated stays as it is. An instant is a day only in a
     * time zone: the source's, or the one you name, such as that of the books. Null when it is unknown.
     */
    public function firstDay(?string $timeZone = null): ?string
    {
        return self::day($this->start, 0, $timeZone ?? $this->timeZone);
    }

    /** The last calendar day with service; null when it is unknown or open. See firstDay(). */
    public function lastDay(?string $timeZone = null): ?string
    {
        return $this->end === self::OPEN || $this->endIncluded === null ? null : self::day($this->end, $this->endIncluded ? 0 : 1, $timeZone ?? $this->timeZone);
    }

    /**
     * The members in which two entries of one key contradict each other: both know them and they differ. An unknown
     * fact contradicts nothing.
     *
     * @param list<string> $except such as SHARE, to compare an order with one of its documents
     * @return list<string>
     */
    public function contradictions(self $other, array $except = []): array
    {
        [$own, $their] = [$this->toArray(), $other->toArray()];

        // An unknown kind is written as a word, not as null.
        foreach (['own', 'their'] as $side) {
            $$side['kind'] = $$side['kind'] === self::UNKNOWN ? null : $$side['kind'];
        }

        return array_values(array_filter(array_diff(self::MEMBERS, $except), static fn (string $k) => self::differ($own[$k], $their[$k])));
    }

    /** This entry with what only the other one knows. */
    public function filledFrom(self $other): self
    {
        $known = static fn (array $data) => array_filter($data, static fn ($v) => $v !== null);
        $facts = static fn (self $p) => $known(['kind' => $p->kind === self::UNKNOWN ? null : $p->kind, 'proration' => null] + $p->toArray());
        $proration = $known($this->proration?->toArray() ?? []) + $known($other->proration?->toArray() ?? []);

        return self::fromArray($facts($this) + $facts($other) + ['kind' => self::UNKNOWN] + ($proration === [] ? [] : ['proration' => $proration]));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'id' => $this->id,
            'kind' => $this->kind,
            'reason' => $this->reason,
            'subscription_id' => $this->subscriptionId,
            'billing_period_id' => $this->billingPeriodId,
            'original' => $this->original,
            'start' => $this->start,
            'end' => $this->end,
            'end_included' => $this->endIncluded,
            'time_zone' => $this->timeZone,
            'line' => $this->line,
            'amount' => $this->amount?->toArray(),
            'amount_includes_tax' => $this->amountIncludesTax,
            'proration' => $this->proration?->toArray(),
        ];
    }

    /** @param array<string, mixed> $data toArray() output; a member left out is unknown */
    public static function fromArray(array $data): self
    {
        // Not "any type will do": weak typing would turn a number into a date or an id.
        foreach (self::TYPES as $key => $is) {
            if (isset($data[$key]) && !$is($data[$key])) {
                throw new \InvalidArgumentException("The {$key} of a service period has the wrong type.");
            }
        }

        return new self($data['source'] ?? '', $data['id'] ?? '', $data['kind'] ?? self::UNKNOWN, $data['start'] ?? null, $data['end'] ?? null,
            $data['end_included'] ?? null, $data['time_zone'] ?? null, $data['subscription_id'] ?? null, $data['billing_period_id'] ?? null,
            $data['original'] ?? null, $data['reason'] ?? null, $data['line'] ?? null, isset($data['amount']) ? Money::fromArray($data['amount']) : null,
            $data['amount_includes_tax'] ?? null, isset($data['proration']) ? Proration::fromArray($data['proration']) : null);
    }

    /**
     * Periods a shop stored, in toArray() shape. Null: it stored none. One that cannot be read, is in another currency
     * or repeats the key of a different one stays in the list as unknown(), so a broken value never passes for a
     * service without a period. An exact repeat is one period.
     *
     * @return list<self>|null
     */
    public static function read(mixed $stored, string $currency): ?array
    {
        if ($stored === null) {
            return null;
        }

        $out = [];

        foreach (is_array($stored) && array_is_list($stored) ? $stored : [$stored] as $item) {
            try {
                $period = is_array($item) ? self::fromArray($item) : null;
            } catch (\Throwable) {
                $period = null;
            }

            if ($period !== null && !in_array($period->currency(), [null, $currency], true)) {
                $period = null;
            }

            if ($period !== null && isset($out[$period->key()]) && $out[$period->key()]->toArray() !== $period->toArray()) {
                $period = null;
            }

            $period ??= self::unreadable($item, $out);
            $out[$period->key()] = $period;
        }

        return array_values($out);
    }

    /**
     * @param array<array-key, mixed>|null $periods
     * @throws \InvalidArgumentException not a list of periods, a period twice, or another currency
     */
    public static function assertList(?array $periods, ?string $currency = null): void
    {
        $keys = [];

        foreach ($periods ?? [] as $period) {
            if (!$period instanceof self || !array_is_list($periods)) {
                throw new \InvalidArgumentException('Service periods are a list of ServicePeriod.');
            }

            $own = $period->currency();
            $currency ??= $own;

            if ($own !== null && $own !== $currency) {
                throw new \InvalidArgumentException("Service periods are in the currency of their line or document, {$currency}.");
            }

            if (isset($keys[$period->key()])) {
                throw new \InvalidArgumentException("The service period {$period->key()} is in the list twice.");
            }

            $keys[$period->key()] = true;
        }
    }

    /** @param list<self>|null $periods @return list<array<string, mixed>>|null */
    public static function arrays(?array $periods): ?array
    {
        return $periods === null ? null : array_map(static fn (self $p) => $p->toArray(), $periods);
    }

    public function currency(): ?string
    {
        return ($this->amount ?? $this->proration?->full)?->currency;
    }

    /** Whether two values contradict each other; of amounts and prorations any member that both know. */
    private static function differ(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            return array_filter(array_keys($a), static fn (string $k) => self::differ($a[$k], $b[$k] ?? null)) !== [];
        }

        return $a !== null && $b !== null && $a !== $b;
    }

    /**
     * Under its own key when that can be read and is free, else under one made from the stored value, so that reading
     * it again gives the same key.
     *
     * @param array<string, self> $taken
     */
    private static function unreadable(mixed $item, array $taken): self
    {
        [$source, $id] = [is_array($item) ? $item['source'] ?? null : null, is_array($item) ? $item['id'] ?? null : null];

        if (is_string($source) && is_string($id) && self::ref("{$source}:{$id}") !== null && !isset($taken["{$source}:{$id}"])) {
            return self::unknown($source, $id);
        }

        return self::unknown('unreadable', substr(hash('sha256', (string) json_encode($item, JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 32));
    }

    private static function day(?string $bound, int $before, ?string $timeZone): ?string
    {
        if ($bound === null) {
            return null;
        }

        $at = Timestamp::parse($bound);

        if ($at === null) {
            return (new \DateTimeImmutable($bound, new \DateTimeZone('UTC')))->modify("-{$before} days")->format('Y-m-d');
        }

        // The last moment before an excluded end: an end at local midnight belongs to the day before.
        return $timeZone === null ? null : $at->modify("-{$before} milliseconds")->setTimezone(new \DateTimeZone($timeZone))->format('Y-m-d');
    }

    private static function zone(string $timeZone): bool
    {
        try {
            new DocumentDates($timeZone);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return true;
    }
}
