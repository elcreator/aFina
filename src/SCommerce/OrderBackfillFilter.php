<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;

/** Which existing orders a backfill sends: a creation period (inclusive days), statuses and order ids; empty means any. */
final readonly class OrderBackfillFilter
{
    /** Most order ids one filter may list. */
    public const MAX_IDS = 1000;

    /**
     * @param string|null $from first creation day, Y-m-d
     * @param string|null $to last creation day, Y-m-d
     * @param list<int> $statuses sCommerce status codes
     * @param list<int> $ids order ids
     */
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
        public array $statuses = [],
        public array $ids = [],
    ) {
        foreach (['from' => $from, 'to' => $to] as $key => $day) {
            if ($day !== null && !self::isDay($day)) {
                throw new InvalidOrderBackfillFilter($key, "{$key} is a date as YYYY-MM-DD.");
            }
        }

        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidOrderBackfillFilter('from', 'from is after to.');
        }

        if (count($ids) > self::MAX_IDS) {
            throw new InvalidOrderBackfillFilter('ids', 'At most ' . self::MAX_IDS . ' order ids.');
        }
    }

    /**
     * From loose input (a form, CLI options, tool arguments): days as strings, statuses and ids as
     * lists or comma-separated strings.
     *
     * @param array<string, mixed> $in
     * @throws \InvalidArgumentException
     */
    public static function fromInput(array $in): self
    {
        $day = static function (mixed $value): ?string {
            $value = is_scalar($value) ? trim((string) $value) : '';

            return $value === '' ? null : $value;
        };

        return new self($day($in['from'] ?? null), $day($in['to'] ?? null), self::integers($in['statuses'] ?? $in['status'] ?? [], 'status'),
            self::integers($in['ids'] ?? $in['id'] ?? [], 'id'));
    }

    /** @param array<string, mixed> $data as stored by toArray() */
    public static function fromArray(array $data): self
    {
        return new self(
            isset($data['from']) ? (string) $data['from'] : null,
            isset($data['to']) ? (string) $data['to'] : null,
            array_values(array_map('intval', (array) ($data['statuses'] ?? []))),
            array_values(array_map('intval', (array) ($data['ids'] ?? []))),
        );
    }

    /** @return array{from: ?string, to: ?string, statuses: list<int>, ids: list<int>} */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'statuses' => $this->statuses, 'ids' => $this->ids];
    }

    /** @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query */
    public function apply(object $query): void
    {
        if ($this->from !== null) {
            $query->where('created_at', '>=', $this->from . ' 00:00:00');
        }

        if ($this->to !== null) {
            $query->where('created_at', '<=', $this->to . ' 23:59:59');
        }

        if ($this->statuses !== []) {
            $query->whereIn('status', $this->statuses);
        }

        if ($this->ids !== []) {
            $query->whereIn('id', $this->ids);
        }
    }

    /** @return list<int> */
    private static function integers(mixed $value, string $key): array
    {
        $items = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
        $out = [];

        foreach ($items as $item) {
            $item = is_scalar($item) ? trim((string) $item) : '';

            if ($item === '' || $item === '*') {
                continue;
            }

            if (!ctype_digit($item)) {
                throw new InvalidOrderBackfillFilter($key === 'id' ? 'ids' : $key, "{$key} is a whole number or a comma-separated list of them.");
            }

            $out[(int) $item] = (int) $item;
        }

        ksort($out);

        return array_values($out);
    }

    private static function isDay(string $day): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
            return false;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $day)->format('Y-m-d') === $day;
        } catch (\Throwable) {
            return false;
        }
    }
}
