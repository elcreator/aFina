<?php

namespace Elcreator\aFina\Admin;

/**
 * A channel's gate for a call that destroys data although its tool is not destructive as a
 * whole (deleting a connection, overwriting its secrets through `afina.connection.save`).
 */
interface DestructiveCallGate extends WriteGate
{
    /** @throws AdminFailure when this channel may not make this destructive call */
    public function checkDestructiveCall(): void;
}
