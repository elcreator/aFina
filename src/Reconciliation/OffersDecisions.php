<?php

namespace Elcreator\aFina\Reconciliation;

/**
 * Optional for a {@see ReconciliationSource}: what it adds to the reviews of its differences, such as its own
 * decisions, links, a deadline and what happens otherwise. Without it a review offers to read again or to accept.
 *
 * A decision is only recorded. Nothing calls the connector back when a person takes one: its own export finds it with
 * ReconciliationQueries::decided() or on the record, checks it and announces the write with Reconciliation::beginWrite().
 */
interface OffersDecisions extends ReconciliationSource
{
    /**
     * Asked for every review a page lists and again when a decision is sent, so it reads local data only and changes
     * nothing. What it does not offer any more is refused. When it throws, the review offers only another reading.
     */
    public function caseOffer(ReconciliationCase $case): CaseOffer;
}
