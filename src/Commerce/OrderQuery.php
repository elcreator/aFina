<?php

namespace Elcreator\aFina\Commerce;

/** Filters of an order listing. Empty lists mean no filter; the period is [createdFrom, createdBefore). */
final readonly class OrderQuery
{
    public const MAX_LIMIT = 200;
    public const MAX_IDS = 1000;
    public const ENVIRONMENTS = ['live', 'test'];

    /**
     * @param list<int> $statuses the source's own order status codes
     * @param list<int> $paymentStatuses the source's own payment status codes
     * @param list<string> $ids local order ids
     */
    public function __construct(
        public ?string $environment = null,
        public ?\DateTimeImmutable $createdFrom = null,
        public ?\DateTimeImmutable $createdBefore = null,
        public array $statuses = [],
        public array $paymentStatuses = [],
        public array $ids = [],
        public ?string $cursor = null,
        public int $limit = 50,
    ) {
        if ($environment !== null && !in_array($environment, self::ENVIRONMENTS, true)) {
            throw new \InvalidArgumentException('The environment filter is live or test.');
        }

        if ($createdFrom !== null && $createdBefore !== null && $createdFrom >= $createdBefore) {
            throw new \InvalidArgumentException('createdFrom must be before createdBefore.');
        }

        foreach ([$statuses, $paymentStatuses] as $codes) {
            if (!array_is_list($codes) || array_filter($codes, static fn ($code) => !is_int($code)) !== []) {
                throw new \InvalidArgumentException('Status filters are lists of integers.');
            }
        }

        if (!array_is_list($ids) || count($ids) > self::MAX_IDS || array_filter($ids, static fn ($id) => !is_string($id) || $id === '') !== []) {
            throw new \InvalidArgumentException('ids is a list of at most ' . self::MAX_IDS . ' non-empty strings.');
        }

        Cursor::assert($cursor);

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('The limit is 1 to ' . self::MAX_LIMIT . '.');
        }
    }
}
