<?php

namespace Elcreator\aFina\Obligations;

/**
 * A package's accounting duties (a refund that still needs its credit note, a confirmation the accountant owes): they
 * appear in the Obligations tab, its counts and the reminders. The package keeps the data in its own tables and aFina
 * only reads through this interface, so a connector without one works as before. Register in
 * {@see ObligationSources} from a service provider's boot().
 *
 * A source reports the outcome, never that an event was delivered: a delivered export that left the invoice unissued
 * is `due`, `blocked` or `unknown`, not `verified`.
 */
interface ObligationSource
{
    public const PAGE_SIZE = 50;

    /** Short stable id, 2 to 32 lower-case letters, digits and underscores. */
    public function key(): string;

    /** A translation key of the package or plain text. */
    public function label(): string;

    /**
     * The scope filters it can apply, of {@see ObligationScope::FILTERS}. Anything else set in a scope leaves it out
     * of that list.
     *
     * @return list<string>
     */
    public function filters(): array;

    /**
     * How many duties it has in each state under the scope's filters, whatever the scope's state; states with none may
     * be left out.
     *
     * @return array<string, int>
     */
    public function counts(ObligationScope $scope): array;

    /** One page (from 1) of the duties in the scope's states, oldest first, at most {@see PAGE_SIZE}. */
    public function page(ObligationScope $scope, int $page): ObligationPage;

    /** The duty with this ref as it stands now, in any state; null when it is unknown or gone. */
    public function find(string $ref, ObligationScope $scope): ?Obligation;
}
