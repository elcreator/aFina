<?php

namespace Elcreator\aFina\Connections\OAuth\Hybrid;

use Hybridauth\Storage\StorageInterface;

/** hybridauth's storage for one protocol step: in memory and gone with the adapter, never the PHP session. */
final class MemoryStorage implements StorageInterface
{
    /** @var array<string, mixed> */
    private array $items = [];

    public function get($key)
    {
        return $this->items[$key] ?? null;
    }

    public function set($key, $value)
    {
        $this->items[$key] = $value;
    }

    public function delete($key)
    {
        unset($this->items[$key]);
    }

    public function deleteMatch($key)
    {
        foreach (array_keys($this->items) as $name) {
            if (str_starts_with((string) $name, (string) $key)) {
                unset($this->items[$name]);
            }
        }
    }

    public function clear()
    {
        $this->items = [];
    }
}
