<?php

namespace Elcreator\aFina\Mcp;

use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\WriteGate;

/** A write tool on an eMCP that cannot gate writes (or destructive calls) is refused rather than run ungated (Compat). */
final class CompatWriteGate implements WriteGate
{
    public function check(bool $destructive): void
    {
        if (!Compat::gatesWrites() || ($destructive && !Compat::gatesDestructive())) {
            throw AdminFailure::refused('This eMCP is too old to gate ' . ($destructive ? 'destructive' : 'write') . ' tools; update evolution-cms/emcp.');
        }
    }
}
