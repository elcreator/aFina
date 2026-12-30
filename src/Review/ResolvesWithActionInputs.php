<?php

namespace Elcreator\aFina\Review;

/**
 * Optional for a {@see ResolvesWithAction} source whose actions declare input fields ({@see ReviewAction::$inputs}).
 * An action with inputs is shown and accepted only for a source that implements it. aFina checks the shape of each
 * value (type, enum list, real date, length) and passes only the declared keys; the package decides whether the values
 * make sense and refuses with a ReviewException.
 */
interface ResolvesWithActionInputs extends ResolvesWithAction
{
    /**
     * Like resolveWith() for an action that declares inputs. $inputs holds the declared keys the operator filled in
     * (text, enum, date, number and country as strings, bool as bool); an optional field left empty is absent. $reason is '' when none was given.
     *
     * @param array<string, string|bool> $inputs
     *
     * @throws ReviewException when the review is not open any more or the values cannot be applied
     */
    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void;
}
