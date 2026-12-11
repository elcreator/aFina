<?php

namespace Elcreator\aFina\Connections;

/**
 * A connection that exposes its public id, the token in its webhook URLs. Optional next to
 * ConnectionInterface so that existing implementations keep working; Connection implements it.
 */
interface HasPublicId
{
    public function publicId(): string;
}
