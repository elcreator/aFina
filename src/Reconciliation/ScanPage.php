<?php

namespace Elcreator\aFina\Reconciliation;

/**
 * One page a service answered.
 *
 * The cursor is stored after every entity of the page was handled, so a crash repeats the page. It says where the
 * next call goes on, also after the last page: there it is where the next run starts, with the overlap the service
 * needs. Keep a window in it fixed until its last page, so that what changes meanwhile shifts nothing past the poll.
 */
final readonly class ScanPage
{
    /**
     * @param array<string, Observation> $entities by stable id: what the list shows of each. Fields a list does not
     *        give are left out; an entity is then read by its id, unless its revision is the one already known and the
     *        local side did not change either. Give a revision only when it moves with every change, also with a second
     *        one in the same moment.
     * @param array<string, mixed> $cursor
     * @param bool $more whether the run goes on with another page
     * @param bool $complete false for a page the service cut short: its entities are handled and the cursor stays
     */
    public function __construct(public array $entities, public array $cursor, public bool $more, public bool $complete = true)
    {
        foreach ($entities as $observation) {
            if (!$observation instanceof Observation) {
                throw new \InvalidArgumentException('A page has Observation objects by stable id.');
            }
        }
    }
}
