<?php

namespace Elcreator\aFina\Review;

/**
 * Optional contract of a review source whose decisions are for people only: an agent (`afina.review.propose`) may propose one
 * of the actions the open review offers. A proposal is shown with the review and replaces the one before. It decides nothing:
 * the review stays open, no event is published and nothing booked changes.
 *
 * A kernel without {@see ReviewSources::FEATURES} `proposals` does not have this interface.
 */
interface TakesProposals extends ResolvesWithAction
{
    /** In bytes: as much as a review shows of one detail, so the person reads all of it. */
    public const MAX_REASON = 300;

    /**
     * @param string $action a key the review offers now
     * @param string $reason never empty, at most MAX_REASON bytes
     * @throws ReviewException when the review is not open any more or the proposal could not be kept
     */
    public function propose(string $id, string $action, string $actor, string $reason): void;
}
