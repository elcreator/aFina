<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Settings\StoredSettingKind;

/**
 * The address that is told by e-mail when an adjustment by an agent is held. Empty by default: nobody is. Only a person
 * changes it, since it is how people hear about agents.
 */
final class AgentNoticeSetting extends StoredSettingKind
{
    public const KIND = 'agent_notice';
    public const ID = 'email';
    /** Of the configuration file; while it is set, the manager cannot change the address. */
    public const FILE = 'periods.agent_adjustment_notice_email';

    /** @param \Closure(): mixed $file what the configuration file sets */
    public function __construct(SettingRecorder $recorder, private \Closure $file)
    {
        parent::__construct($recorder);
    }

    public static function key(): SettingKey
    {
        return new SettingKey(self::KIND, self::ID);
    }

    /** Whether one e-mail can go there. */
    public static function valid(mixed $address): bool
    {
        return is_string($address) && strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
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

        return $value === null || self::valid($value) ? $value
            : throw new SettingException(SettingException::INVALID, 'This is not one e-mail address. To send no e-mail, remove the setting.', $key);
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        if (DecisionEvidence::roleOf((string) $decision->actor) === DecisionEvidence::AGENT) {
            throw new SettingException(SettingException::INVALID, 'Only a person changes who is told about adjustments of agents: in the Settings tab of the manager.', $key);
        }

        parent::write($key, $value, $current, $decision);
    }

    public function watched(): iterable
    {
        return [self::key()];
    }

    protected function fileValue(SettingKey $key): mixed
    {
        $value = ($this->file)();
        $value = is_string($value) ? trim($value) : $value;

        return $value === '' ? null : $value;
    }

    protected function label(SettingKey $key): string
    {
        return 'E-mail address for held adjustments of agents';
    }

    protected function where(SettingKey $key): string
    {
        return 'cms.settings.aFina.' . self::FILE;
    }
}
