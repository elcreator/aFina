<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Documents\DocumentDates;

/** A range of posting days with one state, as the accounting system reports it. Both ends belong to it. */
final readonly class Period
{
    public const OPEN = 'open';
    public const LOCKED = 'locked';
    /** Nobody told, or the answer is not certain. It is neither open nor locked. */
    public const UNKNOWN = 'unknown';
    /** The stricter one first: it wins where periods overlap. */
    public const STATES = [self::LOCKED, self::UNKNOWN, self::OPEN];

    /**
     * @param string|null $from the first day, null for no beginning
     * @param string|null $until the last day, null for no end
     */
    public function __construct(public string $state, public ?string $from = null, public ?string $until = null)
    {
        if (!in_array($state, self::STATES, true) || ($from !== null && !DocumentDates::date($from)) || ($until !== null && !DocumentDates::date($until))
            || ($from !== null && $until !== null && $from > $until)) {
            throw new \InvalidArgumentException('A period is open, locked or unknown, from one calendar date Y-m-d until the same or a later one.');
        }
    }

    /**
     * For a system that knows one lock date: everything up to it is locked, everything after it is open.
     *
     * @param string|null $date the last locked day; null when the system says that nothing is locked
     * @return list<self>
     */
    public static function lockedThrough(?string $date): array
    {
        return $date === null ? [new self(self::OPEN)]
            : [new self(self::LOCKED, null, $date), new self(self::OPEN, (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'))];
    }

    public function covers(string $date): bool
    {
        return ($this->from === null || $date >= $this->from) && ($this->until === null || $date <= $this->until);
    }

    /** @return array{state: string, from: ?string, until: ?string} */
    public function toArray(): array
    {
        return ['state' => $this->state, 'from' => $this->from, 'until' => $this->until];
    }

    /** @param array{state: string, from?: ?string, until?: ?string} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['state'], $data['from'] ?? null, $data['until'] ?? null);
    }
}
