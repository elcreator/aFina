<?php

namespace Elcreator\aFina\Review;

/**
 * The registered {@see ReviewSource}s, by key. A package registers in its service provider's boot():
 *
 *     $this->app->make(ReviewSources::class)->add(new MyReviewSource());
 */
final class ReviewSources
{
    /** @var array<string, ReviewSource> */
    private array $sources = [];

    /** @throws \InvalidArgumentException for a bad or taken key */
    public function add(ReviewSource $source): void
    {
        $key = $source->key();

        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key) !== 1) {
            throw new \InvalidArgumentException('A review source key is 2 to 32 lower-case letters, digits and underscores.');
        }

        if (isset($this->sources[$key])) {
            throw new \InvalidArgumentException("The review source {$key} is taken.");
        }

        $this->sources[$key] = $source;
    }

    public function get(string $key): ?ReviewSource
    {
        return $this->sources[$key] ?? null;
    }

    /** @return array<string, ReviewSource> in registration order */
    public function all(): array
    {
        return $this->sources;
    }
}
