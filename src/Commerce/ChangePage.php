<?php

namespace Elcreator\aFina\Commerce;

final readonly class ChangePage
{
    /**
     * @param list<OrderSnapshot> $items
     * @param string $nextCursor where the next call continues; kept even when nothing changed
     * @param bool $hasMore more changes are already waiting after this page
     */
    public function __construct(public array $items, public string $nextCursor, public bool $hasMore = false)
    {
        OrderPage::assertItems($items);
        Cursor::assert($nextCursor);
    }
}
