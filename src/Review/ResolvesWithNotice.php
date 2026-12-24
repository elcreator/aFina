<?php

namespace Elcreator\aFina\Review;

/**
 * Optional for a {@see ResolvesWithAction} source that tells the person something after an action. aFina then calls
 * resolveWithNotice() for every action, with or without inputs, in place of resolveWith() and resolveWithInputs().
 */
interface ResolvesWithNotice extends ResolvesWithAction
{
    /**
     * Applies the decision under the rules of {@see ResolvesWithAction::resolveWith()}. The notice is shown once, after
     * the action; null shows none.
     *
     * @throws ReviewException when the review is not open any more or the decision cannot be applied
     */
    public function resolveWithNotice(ReviewDecision $decision): ?ReviewNotice;
}
