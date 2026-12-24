<?php

namespace Elcreator\aFina\Review;

/**
 * Optional for a {@see ResolvesWithAction} source with actions that are shown before they run ({@see ReviewAction::$preview}).
 * Such an action is shown and accepted only for a source that implements it, and runs only with the token of its preview.
 */
interface PreviewsReviewAction extends ResolvesWithAction
{
    /**
     * What the action would do with these inputs. It changes nothing and calls no service: aFina asks once to show it and
     * again right before the action runs, and refuses the action when the answer is another one. So the same state and
     * inputs give the same preview: no current time and no random order.
     *
     * The state can still move between that second look and the action; the package checks it again under its own lock
     * ({@see ReviewDecision::$preview} has what the person saw).
     *
     * @param array<string, string|bool> $inputs as resolveWithInputs() gets them
     *
     * @throws ReviewException when these inputs cannot be applied
     */
    public function previewAction(string $id, string $action, string $actor, array $inputs): ReviewPreview;
}
