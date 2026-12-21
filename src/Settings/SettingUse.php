<?php

namespace Elcreator\aFina\Settings;

/** Which version of a setting a transaction uses, from its first step to its last retry. */
final readonly class SettingUse
{
    /** It was in force at the transaction's business time. */
    public const IN_FORCE = 'in_force';
    /** The oldest recorded version: the history begins after the transaction, so what counted then is not known. */
    public const ASSUMED = 'assumed';

    /** A change planned for a date before the transaction was not applied and waits for a person. */
    public const PLAN_OPEN = 'SETTING_PLAN_OPEN';
    /** The version has a hidden value that has changed since. */
    public const VALUE_GONE = 'SETTING_VALUE_GONE';

    /**
     * @param mixed $value the real value to work with, null when the setting did not exist; never store or show it
     * @param bool $superseded a newer version counts for other transactions by now
     * @param ?string $review why the transaction has to wait for a person, PLAN_OPEN or VALUE_GONE; $value is null then
     */
    public function __construct(
        public ?SettingRevision $revision,
        #[\SensitiveParameter] public mixed $value,
        public string $basis = self::IN_FORCE,
        public bool $superseded = false,
        public ?string $review = null,
    ) {
    }

    public function needsReview(): bool
    {
        return $this->review !== null;
    }
}
