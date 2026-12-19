<?php

namespace Elcreator\aFina\Reconciliation;

/** What became of one reading. */
final readonly class ObserveResult
{
    /** Compared, and something is new. */
    public const COMPARED = 'compared';
    /** Compared, and nothing is. */
    public const SAME = 'same';
    /** A side could not be read; what was known before stays. */
    public const UNREADABLE = 'unreadable';
    /** The record changed after the reading began: dropped, and due for another reading. */
    public const STALE = 'stale';
    /** An export is on its way: dropped, and due for another reading. */
    public const BUSY = 'busy';

    /** @param Comparison|null $comparison with what was agreed before this reading; null for a dropped one */
    public function __construct(public string $outcome, public ReconciliationRecord $record, public ?Comparison $comparison = null)
    {
    }

    /** Whether nothing stands against writing the local side: go on with beginWrite() at `record->revision`. */
    public function writable(): bool
    {
        return $this->comparison?->writable() === true;
    }
}
