<?php

namespace Elcreator\aFina\Commerce;

/**
 * The order sources installed on the site, filled by the shop adapters (sCommerce registers `scommerce`).
 * Empty means no adapter reported, so a name cannot be judged unknown.
 */
final class OrderSources
{
    /** @var array<string, true> */
    private array $names = [];

    public function register(string $name): void
    {
        $name = trim($name);

        if ($name !== '') {
            $this->names[$name] = true;
        }
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map('strval', array_keys($this->names));
    }

    /** A name no adapter reported; never while none reported, as then nothing can be judged. */
    public function isUnknown(string $name): bool
    {
        return $name !== '' && $this->names !== [] && !isset($this->names[$name]);
    }

    public function has(string $name): bool
    {
        return isset($this->names[$name]);
    }
}
