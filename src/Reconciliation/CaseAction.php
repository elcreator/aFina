<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;

/**
 * A decision a connector offers for a difference. Its effect is fixed here and not by the form: taking one records the
 * decision and never calls the connector or its service.
 */
final readonly class CaseAction
{
    /** Recorded only: the difference stays open and no write may rely on it. */
    public const NOTE = 'note';
    /** Both sides, as read again right before, become the agreed pair and the review closes. */
    public const SETTLE = 'settle';
    /** The difference stays open, and the connector may write for it through Reconciliation::beginWrite(). */
    public const WRITE = 'write';

    private const RESERVED = [Reconciliation::ACCEPT, ReconciliationReviews::RECHECK];
    private const MAX_TEXT = 500;

    private function __construct(public string $effect, public ReviewAction $action)
    {
        if (preg_match(Reconciliation::ACTION, $action->key) !== 1 || in_array($action->key, self::RESERVED, true)) {
            throw new \InvalidArgumentException('A decision has a lowercase key of its own; ' . implode(' and ', self::RESERVED) . ' are taken.');
        }

        if ($effect !== self::NOTE && trim($action->confirm) === '') {
            throw new \InvalidArgumentException("The decision {$action->key} has to say what follows from it.");
        }

        foreach ($action->inputs as $input) {
            if ($input->type === 'text' && $input->maxLength > self::MAX_TEXT) {
                throw new \InvalidArgumentException("The input {$input->key} takes at most " . self::MAX_TEXT . ' characters.');
            }
        }
    }

    /**
     * Such as asking for a correction, handing the case on or noting what the accountant said.
     *
     * @param string $label like $confirm a translation key of the package or plain text
     * @param list<ReviewActionInput> $inputs ids, codes and references; no personal data. `evidence` is kept as the evidence
     * @param string|null $permission needed besides afina_manage
     * @param bool $peopleOnly an agent sees the decision and cannot take it ({@see ReviewAction::$peopleOnly})
     */
    public static function note(string $key, string $label, string $confirm = '', array $inputs = [], ?string $permission = null, bool $peopleOnly = false): self
    {
        return new self(self::NOTE, new ReviewAction($key, $label, $confirm, inputs: $inputs, permission: $permission, peopleOnly: $peopleOnly));
    }

    /** Such as accepting the version of the service with the number of its correction. @param list<ReviewActionInput> $inputs */
    public static function settle(string $key, string $label, string $confirm, array $inputs = [], ?string $permission = null, bool $peopleOnly = false): self
    {
        return new self(self::SETTLE, new ReviewAction($key, $label, $confirm, inputs: $inputs, permission: $permission, peopleOnly: $peopleOnly));
    }

    /**
     * Such as writing the version of the shop again, linking or allocating.
     *
     * @param string $permission has to be named: afina_refund for what pays back, Permissions::MANAGE when that is enough
     * @param list<ReviewActionInput> $inputs
     */
    public static function write(string $key, string $label, string $confirm, string $permission, array $inputs = [], bool $peopleOnly = false): self
    {
        return new self(self::WRITE, new ReviewAction($key, $label, $confirm, inputs: $inputs, permission: $permission, peopleOnly: $peopleOnly));
    }
}
