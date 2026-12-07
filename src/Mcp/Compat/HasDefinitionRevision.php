<?php

namespace Elcreator\aFina\Mcp\Compat;

/** Stands in for eMCP's HasDefinitionRevision on an eMCP that does not have it (see Compat). */
interface HasDefinitionRevision
{
    public function definitionRevision(): string;
}
