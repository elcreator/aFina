<?php

namespace Elcreator\aFina\Admin;

/** A channel's extra condition for changes, checked by every write of {@see Operations}. */
interface WriteGate
{
    /** @throws AdminFailure when this channel may not make the change */
    public function check(bool $destructive): void;
}
