<?php

namespace Elcreator\aFina\Security;

/** What a recorded actor id says: `mcp:<user id>` is an AI agent signed in as that manager, `manager:<user id>` a person. */
final class Actor
{
    public static function isAgent(string $actor): bool
    {
        return stripos(ltrim($actor), 'mcp:') === 0;
    }
}
