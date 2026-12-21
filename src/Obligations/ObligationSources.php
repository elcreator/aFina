<?php

namespace Elcreator\aFina\Obligations;

/**
 * The obligation sources packages registered, by key:
 *
 *     $this->app->make(ObligationSources::class)->add(new MyObligationSource());
 *
 * The kernel's own sources and an adapter for every review source come on top ({@see Obligations}).
 */
final class ObligationSources
{
    /** Keys aFina uses itself; `review_` starts the adapters of review sources. */
    public const RESERVED = ['deadlines', 'polls', 'configuration'];
    public const REVIEW_PREFIX = 'review_';

    /** @var array<string, ObligationSource> */
    private array $sources = [];

    /** @throws \InvalidArgumentException for a bad, reserved or taken key */
    public function add(ObligationSource $source): void
    {
        $key = $source->key();

        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key) !== 1) {
            throw new \InvalidArgumentException('An obligation source key is 2 to 32 lower-case letters, digits and underscores.');
        }

        if (in_array($key, self::RESERVED, true) || str_starts_with($key, self::REVIEW_PREFIX)) {
            throw new \InvalidArgumentException("The obligation source key {$key} is reserved for aFina.");
        }

        if (isset($this->sources[$key])) {
            throw new \InvalidArgumentException("The obligation source {$key} is taken.");
        }

        $this->sources[$key] = $source;
    }

    /** @return array<string, ObligationSource> in registration order */
    public function all(): array
    {
        return $this->sources;
    }
}
