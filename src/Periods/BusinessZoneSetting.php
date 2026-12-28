<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Settings\StoredSettingKind;
use Elcreator\aFina\Support\EventTime;

/**
 * The time zone of the books, one for the site. Not set by default. Read it through {@see \Elcreator\aFina\Support\BusinessZone}.
 * Only a person changes it, since it decides the days in the books; an agent may preview a change.
 */
final class BusinessZoneSetting extends StoredSettingKind
{
    public const KIND = 'business_zone';
    public const ID = 'time_zone';
    public const PEOPLE_ONLY = 'Only a person changes the time zone of the business. Tell the owner the zone you propose; they save it in the Setting history tab of the aFina module.';

    public static function key(): SettingKey
    {
        return new SettingKey(self::KIND, self::ID);
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        if ($key->hash !== self::key()->hash) {
            throw new SettingException(SettingException::INVALID, 'The only setting of this kind is "' . self::ID . '".', $key);
        }

        $value = is_string($value) ? trim($value) : $value;

        return $value === null || (is_string($value) && EventTime::isZone($value)) ? $value
            : throw new SettingException(SettingException::INVALID, 'This is not the name of a time zone, such as America/Los_Angeles; an offset is none. To leave it open, remove the setting.', $key);
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        if (DecisionEvidence::roleOf((string) $decision->actor) === DecisionEvidence::AGENT) {
            throw new SettingException(SettingException::PEOPLE_ONLY, self::PEOPLE_ONLY, $key);
        }

        parent::write($key, $value, $current, $decision);
    }

    public function watched(): iterable
    {
        return [self::key()];
    }

    protected function fileValue(SettingKey $key): mixed
    {
        return null;
    }

    protected function label(SettingKey $key): string
    {
        return 'Time zone of the business';
    }
}
