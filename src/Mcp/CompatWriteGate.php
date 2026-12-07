<?php

namespace Elcreator\aFina\Mcp;

use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\DestructiveCallGate;

/** A write tool on an eMCP that cannot gate writes (or destructive calls) is refused rather than run ungated (Compat). */
final class CompatWriteGate implements DestructiveCallGate
{
    /** eMCP's per-call answer for tools that only sometimes destroy data. */
    public const CALL_PERMISSIONS = 'EvolutionCMS\eMCP\Support\CallPermissions';

    public function check(bool $destructive): void
    {
        if (!Compat::gatesWrites() || ($destructive && !Compat::gatesDestructive())) {
            throw AdminFailure::refused('This eMCP is too old to gate ' . ($destructive ? 'destructive' : 'write') . ' tools; update evolution-cms/emcp.');
        }
    }

    /** Fails closed: without eMCP's CallPermissions nothing can tell whether this caller may destroy data. */
    public function checkDestructiveCall(): void
    {
        $this->check(true);
        $permissions = self::CALL_PERMISSIONS;

        if (!class_exists($permissions)) {
            throw AdminFailure::refused('This eMCP cannot gate single destructive calls; update evolution-cms/emcp.');
        }

        if (!$permissions::destructiveAllowed()) {
            throw AdminFailure::refused('This call deletes or overwrites data: eMCP must allow destructive tools for this caller'
                . ' (security.enable_destructive_tools and the mcp:destructive scope).', 403);
        }
    }
}
