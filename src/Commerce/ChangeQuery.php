<?php

namespace Elcreator\aFina\Commerce;

/** Orders changed after `cursor`; null starts at the oldest change. */
final readonly class ChangeQuery
{
    public function __construct(
        public ?string $cursor = null,
        public int $limit = 50,
        public ?string $environment = null,
    ) {
        Cursor::assert($cursor);

        if ($limit < 1 || $limit > OrderQuery::MAX_LIMIT) {
            throw new \InvalidArgumentException('The limit is 1 to ' . OrderQuery::MAX_LIMIT . '.');
        }

        if ($environment !== null && !in_array($environment, OrderQuery::ENVIRONMENTS, true)) {
            throw new \InvalidArgumentException('The environment filter is live or test.');
        }
    }
}
