<?php

namespace Elcreator\aFina\Review;

/**
 * The registered {@see ReviewSource}s, by key. A package registers in its service provider's boot():
 *
 *     $this->app->make(ReviewSources::class)->add(new MyReviewSource());
 */
final class ReviewSources
{
    /**
     * What this version of aFina does with a review beyond the basics. A package that also runs on an older one, where the
     * constant is missing, asks before it relies on a feature:
     *
     *     defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true)
     */
    public const FEATURES = ['preview', 'table', 'paged_details', 'number_input', 'notice', 'people_only', 'proposals', 'written_details', 'notice_link'];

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
