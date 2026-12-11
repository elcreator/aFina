<?php

namespace Elcreator\aFina\Review;

/**
 * Optional for a {@see ReviewSource} whose reviews offer decisions ({@see ReviewItem::$actions}) or must be closed
 * only through one ({@see ReviewItem::CLOSABLE_ACTIONS_ONLY}). Without it, actions and `closableBy` are ignored and
 * the review closes through resolve()/dismiss() as before.
 *
 * aFina looks the review up with find() before every resolve, dismiss and action: it refuses an action the review does
 * not offer and a generic close of an `actions_only` review, without calling the source.
 */
interface ResolvesWithAction extends ReviewSource
{
    /** The open review with this id as open() lists it, null when it is unknown or closed. */
    public function find(string $id): ?ReviewItem;

    /**
     * Applies the operator's decision $action (one of the review's actions). The package records the actor, the
     * action and the reason, and closes the review unless the decision leaves it open on purpose.
     *
     * @throws ReviewException when the review is not open any more or the decision cannot be applied
     */
    public function resolveWith(string $id, string $action, string $actor, string $reason): void;
}
