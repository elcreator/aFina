<?php

namespace Elcreator\aFina\Commerce;

final readonly class OrderPage
{
    /**
     * @param list<OrderSnapshot> $items
     * @param string|null $nextCursor null on the last page
     */
    public function __construct(public array $items, public ?string $nextCursor = null)
    {
        OrderPage::assertItems($items);
        Cursor::assert($nextCursor);
    }

    /** @internal */
    public static function assertItems(array $items): void
    {
        if (!array_is_list($items) || array_filter($items, static fn ($item) => !$item instanceof OrderSnapshot) !== []) {
            throw new \InvalidArgumentException('Page items are a list of OrderSnapshot.');
        }
    }
}
