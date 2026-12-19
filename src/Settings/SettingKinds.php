<?php

namespace Elcreator\aFina\Settings;

/**
 * The kinds of settings under version control. A package adds its own from its service provider:
 *
 *     $this->callAfterResolving(SettingKinds::class, fn (SettingKinds $kinds, $app) => $kinds->add(new MyKind(...)));
 */
final class SettingKinds
{
    /** @var array<string, SettingKind> */
    private array $kinds = [];

    public function add(SettingKind $kind): void
    {
        if (isset($this->kinds[$kind->kind()]) && $this->kinds[$kind->kind()]::class !== $kind::class) {
            throw new \InvalidArgumentException("The setting kind {$kind->kind()} is registered already.");
        }

        $this->kinds[$kind->kind()] = $kind;
    }

    /** @throws SettingException NOT_FOUND when its package is not installed */
    public function get(string $kind): SettingKind
    {
        return $this->kinds[$kind] ?? throw new SettingException(SettingException::NOT_FOUND, "No installed package has settings of the kind {$kind}.");
    }

    /** @return list<SettingKind> */
    public function all(): array
    {
        return array_values($this->kinds);
    }
}
