<?php

namespace Elcreator\aFina\Review;

/** Optional for a {@see ReviewSource} that can show one review with the values behind it, on a page of its own. */
interface ShowsReviewCase extends ReviewSource
{
    /**
     * The open review as it is now, null when it is unknown or closed.
     *
     * @param string $id as listed; a source may accept an older id of the same review here, but never for a decision
     * @param bool $personal the person may see personal values and asked for them: they are read now and never stored.
     *        aFina checks the permission before it passes true
     */
    public function reviewCase(string $id, bool $personal = false): ?ReviewCase;
}
