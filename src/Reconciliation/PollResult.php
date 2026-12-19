<?php

namespace Elcreator\aFina\Reconciliation;

/** What one poll did. */
final class PollResult
{
    public int $pages = 0;
    /** Linked entities compared, or known to be unchanged by their revision. */
    public int $checked = 0;
    /** Those with something new. */
    public int $changed = 0;
    /** Entities read by their id. */
    public int $reads = 0;
    /** Readings that gave nothing; they are repeated later. */
    public int $failed = 0;
    /** Listed entities without a local link: not read, and their link is asked for again for some days. */
    public int $unlinked = 0;
    /** Why the run ended early: cancelled, max_pages, incomplete, other_run or failing; null when all was listed. */
    public ?string $stopped = null;
}
