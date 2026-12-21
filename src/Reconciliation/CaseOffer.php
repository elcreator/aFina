<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewLink;

/** What a connector adds to one review. Texts are translation keys of the package or plain text, without personal data. */
final readonly class CaseOffer
{
    public const MAX_ACTIONS = ReviewItem::MAX_ACTIONS - 2;

    /**
     * @param list<CaseAction> $actions only those that fit this case now
     * @param list<ReviewLink> $links to both sides, or to the place where the cause is corrected
     * @param string|null $deadline the last day to decide, as YYYY-MM-DD; aFina knows none by itself
     * @param string $consequence what happens, or does not, while nobody decides
     * @param string $pending what the connector waits for or will do next
     * @param bool $accept false withholds the plain *Accept the difference*, such as where one of $actions has to say how
     */
    public function __construct(
        public array $actions = [],
        public array $links = [],
        public ?string $deadline = null,
        public string $consequence = '',
        public string $pending = '',
        public bool $accept = true,
    ) {
        $keys = array_map(static fn (CaseAction $one) => $one->action->key, $actions);

        if (count($keys) > self::MAX_ACTIONS || count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('A case has at most ' . self::MAX_ACTIONS . ' different decisions of its connector.');
        }

        ReviewItem::assertExtras($links, $deadline);
    }

    public function action(string $key): ?CaseAction
    {
        foreach ($this->actions as $one) {
            if ($one->action->key === $key) {
                return $one;
            }
        }

        return null;
    }
}
