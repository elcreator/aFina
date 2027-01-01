<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Delivery\Remedy;

/** A short message for the person who just took a decision, such as that the refund still has no matching document. */
final readonly class ReviewNotice
{
    public const SUCCESS = 'success';
    public const INFO = 'info';
    public const WARNING = 'warning';
    public const LEVELS = [self::SUCCESS, self::INFO, self::WARNING];

    /**
     * @param string $text finished text in the operator's language, or a translation key of the package. No customer data
     * @param ReviewLink|null $link a screen of the aFina module to go on with ({@see ReviewLink::screen()}); any other address is
     *        refused. Ask for `notice_link` in {@see ReviewSources::FEATURES} first: an older aFina takes no link
     */
    public function __construct(public string $level, public string $text, public ?ReviewLink $link = null)
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException('The level of a notice is ' . implode(', ', self::LEVELS) . '.');
        }

        if (trim($text) === '') {
            throw new \InvalidArgumentException('A notice has a text.');
        }

        if ($link !== null && !$link->isScreen()) {
            throw new \InvalidArgumentException('A notice links to a screen of aFina only: one of its tabs, with filters of that tab.');
        }
    }

    /** @return array{level: string, text: string, link?: array{label: string, url: string}} the link only when set */
    public function toArray(): array
    {
        return ['level' => $this->level, 'text' => Remedy::shown($this->text, 500)] + ($this->link === null ? [] : ['link' => $this->link->toArray()]);
    }
}
