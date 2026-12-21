<?php

namespace Elcreator\aFina\Setup;

/**
 * One question about the setup, asked for every scope it names. It reads local data only: no request to a service and
 * no write. A check that throws, or whose scopes() throws, is shown as unknown.
 */
interface SetupCheck
{
    /** Short stable id, 2 to 32 lower-case letters, digits and underscores; a package starts it with its own name. */
    public function key(): string;

    /** Translation key or plain text. */
    public function label(): string;

    /** @return list<SetupScope> also those it will answer as inapplicable, so the owner sees why */
    public function scopes(): array;

    public function run(SetupScope $scope): SetupResult;
}
