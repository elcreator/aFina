<?php

namespace Elcreator\aFina\Obligations;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aFina\Support\BusinessZone;

/**
 * What a list asks for: the filters, who may see amounts and personal values, and the clock. A source narrows its
 * query by every filter it supports ({@see ObligationSource::filters()}); it is left out, and reported as such, when
 * a filter is set that it cannot apply, so a list never shows more than was asked for.
 */
final readonly class ObligationScope
{
    public const FILTERS = ['entity', 'connection', 'environment', 'order', 'period', 'code'];

    public CarbonInterface $now;

    /**
     * @param array<string, string> $filters by name in {@see FILTERS}
     * @param string|null $state a state, or {@see ObligationState::FILTER_OUTSTANDING}; null: any
     * @param bool $amounts the viewer may see amounts
     * @param bool $personal the viewer may see personal values; no kernel source reports any
     */
    public function __construct(public array $filters = [], public ?string $state = null, public bool $amounts = false, public bool $personal = false, ?CarbonInterface $now = null)
    {
        $this->now = Carbon::instance($now ?? Carbon::now());

        if (array_diff_key($filters, array_flip(self::FILTERS)) !== []) {
            throw new \InvalidArgumentException('The filters of an obligation list are ' . implode(', ', self::FILTERS) . '.');
        }

        if (isset($filters['period']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $filters['period']) !== 1) {
            throw new \InvalidArgumentException('The period is a month as YYYY-MM.');
        }

        if ($state !== null && $state !== ObligationState::FILTER_OUTSTANDING && !in_array($state, ObligationState::ALL, true)) {
            throw new \InvalidArgumentException('The state is outstanding or one of ' . implode(', ', ObligationState::ALL) . '.');
        }
    }

    public function filter(string $name): ?string
    {
        $value = $this->filters[$name] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /** The states a list asks for. */
    public function states(): array
    {
        return match ($this->state) {
            null => ObligationState::ALL,
            ObligationState::FILTER_OUTSTANDING => ObligationState::OUTSTANDING,
            default => [$this->state],
        };
    }

    /** Today in the time zone of the business, else in the shop's own (the clock's), for dates that carry no zone. Reads the setting: ask once per list. */
    public function today(): string
    {
        $books = BusinessZone::current();

        return $books->isSet ? $books->dayOf($this->now) : $this->now->format('Y-m-d');
    }

    public function withState(?string $state): self
    {
        return new self($this->filters, $state, $this->amounts, $this->personal, $this->now);
    }
}
