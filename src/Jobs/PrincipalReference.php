<?php

namespace Elcreator\aFina\Jobs;

/** Who a job acts for: a type (system, machine, user) and an id. Part of the deduplication scope. */
final readonly class PrincipalReference implements \Stringable
{
    public function __construct(public string $type, public string $id)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $type) || $id === '' || strlen($type) + strlen($id) + 1 > 191 || str_contains($id, "\0")) {
            throw new JobException('A principal is a lowercase type and a non-empty id, at most 191 bytes together.');
        }
    }

    public static function system(string $id = 'afina'): self
    {
        return new self('system', $id);
    }

    public static function parse(string $value): self
    {
        $parts = explode(':', $value, 2);

        return new self($parts[0], $parts[1] ?? '');
    }

    public function __toString(): string
    {
        return $this->type . ':' . $this->id;
    }
}
