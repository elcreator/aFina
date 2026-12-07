<?php

/**
 * An eMCP from before the extension contracts: ToolProvider only. In a fresh process, runs
 * Compat::ensure() and prints what it aliased and whether writes could be gated, as JSON.
 */

namespace EvolutionCMS\eMCP\Contracts {
    interface ToolProvider
    {
        public function server(): string;

        public function tools(): array;
    }
}

namespace {
    require dirname(__DIR__) . '/autoload.php';

    use Elcreator\aFina\Mcp\Compat;

    Compat::ensure();

    echo json_encode([
        'missing' => Compat::$missing,
        'declared' => interface_exists('EvolutionCMS\\eMCP\\Contracts\\DestructiveSite') && interface_exists('EvolutionCMS\\eMCP\\Contracts\\RequiresPermission'),
        'writes' => Compat::gatesWrites(),
        'destructive' => Compat::gatesDestructive(),
    ]);
}
