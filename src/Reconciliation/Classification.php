<?php

namespace Elcreator\aFina\Reconciliation;

/**
 * How two sides stand to the pair they last agreed on. That pair may itself be unequal (a difference a person
 * accepted), so "unchanged" means "as agreed" and not "equal".
 */
final class Classification
{
    public const UNCHANGED = 'unchanged';
    /** At least one side changed, or nothing was agreed yet, and both are equal now. */
    public const CONVERGED = 'converged';
    public const LOCAL_ONLY = 'local_only';
    public const EXTERNAL_ONLY = 'external_only';
    /** Both sides changed and differ. In one group also when they changed different fields: a write replaces the whole. */
    public const CONFLICTING = 'conflicting';
    /** One side is proven deleted, which nobody agreed to. */
    public const MISSING = 'missing';
    /** Nobody can say: a value is unavailable, or the sides differ and nothing was agreed before. Never a guess. */
    public const UNKNOWN = 'unknown';

    /** The worse one wins when several are summed up. */
    private const RANK = [self::UNCHANGED => 0, self::CONVERGED => 1, self::LOCAL_ONLY => 2, self::EXTERNAL_ONLY => 3, self::UNKNOWN => 4, self::CONFLICTING => 5, self::MISSING => 6];

    /** @param list<string> $classes */
    public static function worst(array $classes): string
    {
        usort($classes, static fn (string $a, string $b) => self::RANK[$b] <=> self::RANK[$a]);

        return $classes[0] ?? self::UNCHANGED;
    }
}
