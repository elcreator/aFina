<?php

namespace Elcreator\aFina\Review;

/**
 * Something a package needs an operator to look at (a possible duplicate refund, a refund without an invoice):
 * its open reviews appear in the aFina module's Reviews tab, in the daily digest and in health. The package keeps
 * the data in its own tables; aFina only reads through this interface and asks it to close an item. Optional:
 * a package registers one in {@see ReviewSources}, a package without it works as before.
 */
interface ReviewSource
{
    public const PAGE_SIZE = 50;

    /** Short stable id, 2 to 32 lower-case letters, digits and underscores, such as `fakturoid`. */
    public function key(): string;

    /** A translation key of the package (`aExample::global.reviews`) or plain text. */
    public function label(): string;

    /** Open reviews, only those created at or after $since when given. */
    public function openCount(?\DateTimeInterface $since = null): int;

    /**
     * One page (from 1) of open reviews, oldest first, at most {@see PAGE_SIZE}.
     *
     * @param array{code?: string} $filters
     * @return list<ReviewItem>
     */
    public function open(int $page, array $filters = []): array;

    /**
     * Marks the review done: the operator dealt with the cause. The package records the actor and the reason.
     *
     * @throws ReviewException when the review is unknown or not open any more
     */
    public function resolve(string $id, string $actor, string $reason): void;

    /**
     * Closes the review without acting on it (the operator judged it harmless). Same rules as resolve().
     *
     * @throws ReviewException
     */
    public function dismiss(string $id, string $actor, string $reason): void;
}
