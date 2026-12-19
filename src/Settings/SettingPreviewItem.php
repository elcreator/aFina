<?php

namespace Elcreator\aFina\Settings;

/** One setting of a preview. Only what {@see SettingPreview::toArray()} gives may be shown: $value is the real one. */
final readonly class SettingPreviewItem
{
    /**
     * @param mixed $value the validated value to store
     * @param list<array<string, mixed>> $diff
     * @param ?SettingException $problem why it cannot be applied
     * @param list<SettingImpact> $impact
     * @param list<SettingChange> $open changes of the same setting that wait for their date or a person
     * @param bool $outside the stored value differs from the last recorded version: it was changed past aFina
     */
    public function __construct(
        public SettingKey $key,
        public SettingState $current,
        #[\SensitiveParameter] public mixed $value,
        public RedactedValue $shownCurrent,
        public RedactedValue $shownValue,
        public array $diff,
        public ?SettingException $problem,
        public array $impact,
        public array $open,
        public ?int $revision,
        public bool $outside,
    ) {
    }

    public function changes(): bool
    {
        return $this->diff !== [];
    }
}
