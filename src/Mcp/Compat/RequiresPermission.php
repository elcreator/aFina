<?php

namespace Elcreator\aFina\Mcp\Compat;

/** Stands in for eMCP's RequiresPermission on an eMCP that does not have it (see Compat). */
interface RequiresPermission
{
    public static function permission(): string|array;
}
