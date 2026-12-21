<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Capabilities\StatutoryRequirement;

/** One statement of a guidance record: its kind, its text and, for a law, the source that was read. */
final readonly class GuidanceStatement
{
    private function __construct(
        public GuidanceKind $kind,
        public string $text,
        public ?StatutoryRequirement $source = null,
    ) {
        if (trim($text) === '') {
            throw new GuidanceException('A statement of guidance has a text.');
        }
    }

    /**
     * @param StatutoryRequirement $source the provision and the version read; it stays the same in every language
     * @param string $text translation key or plain text
     */
    public static function law(StatutoryRequirement $source, string $text): self
    {
        return new self(GuidanceKind::LAW, $text, $source);
    }

    public static function product(string $text): self
    {
        return new self(GuidanceKind::PRODUCT, $text);
    }

    public static function example(string $text): self
    {
        return new self(GuidanceKind::EXAMPLE, $text);
    }
}
