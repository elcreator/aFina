<?php

namespace Elcreator\aFina\Mcp;

/**
 * eMCP versions before the extension contracts have ToolProvider but not every marker the tools
 * implement. ensure() aliases each missing marker to an inert local interface so the tool classes
 * still load; the tools then refuse what that eMCP cannot gate (writes, destructive calls)
 * instead of running them ungated. Without SpendsMoney a refund keeps the destructive gate it always had. Called once, before the provider is registered.
 */
final class Compat
{
    public const CONTRACTS = ['WritesSite', 'DestructiveSite', 'RequiresPermission', 'HasDefinitionRevision', 'SpendsMoney'];

    /** @var list<string> contracts this eMCP lacks */
    public static array $missing = [];

    public static function ensure(): void
    {
        foreach (self::CONTRACTS as $name) {
            $contract = 'EvolutionCMS\\eMCP\\Contracts\\' . $name;

            if (!interface_exists($contract)) {
                class_alias(__NAMESPACE__ . '\\Compat\\' . $name, $contract);
                self::$missing[] = $name;
            }
        }
    }

    /** Whether eMCP applies its write gate (enable_write_tools, write scope) to WritesSite tools. */
    public static function gatesWrites(): bool
    {
        return !in_array('WritesSite', self::$missing, true);
    }

    /** Whether eMCP applies its destructive gate to DestructiveSite tools. */
    public static function gatesDestructive(): bool
    {
        return self::gatesWrites() && !in_array('DestructiveSite', self::$missing, true);
    }
}
