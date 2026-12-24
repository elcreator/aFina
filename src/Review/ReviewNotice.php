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

    /** @param string $text finished text in the operator's language, or a translation key of the package. No customer data */
    public function __construct(public string $level, public string $text)
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException('The level of a notice is ' . implode(', ', self::LEVELS) . '.');
        }

        if (trim($text) === '') {
            throw new \InvalidArgumentException('A notice has a text.');
        }
    }

    /** @return array{level: string, text: string} */
    public function toArray(): array
    {
        return ['level' => $this->level, 'text' => Remedy::shown($this->text, 500)];
    }
}
