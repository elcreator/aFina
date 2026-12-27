<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Settings\StoredSettingKind;

/**
 * Which e-mails buyers get and who sends them, one setting per environment:
 *
 *     ['invoice' => ['on' => true, 'sender' => 'service'], 'proforma' => ['on' => false, 'sender' => null], ...]
 *
 * All are off by default. An agent may preview a change; only a person applies one.
 */
final class BuyerMailSetting extends StoredSettingKind
{
    public const KIND = 'buyer_mail';
    public const ID = 'purposes';

    public static function key(string $environment): SettingKey
    {
        return new SettingKey(self::KIND, self::ID, $environment);
    }

    public function kind(): string
    {
        return self::KIND;
    }

    /**
     * What counts now for one purpose.
     *
     * @return array{on: bool, sender: ?string, version: int}
     */
    public function of(string $environment, string $purpose): array
    {
        $state = $this->read(self::key($environment));
        $set = is_array($state->value) ? ($state->value[$purpose] ?? null) : null;

        return ['on' => ($set['on'] ?? false) === true, 'sender' => $set['sender'] ?? null, 'version' => $state->version];
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        $refuse = static fn (string $why) => new SettingException(SettingException::INVALID, $why, $key);

        if (!in_array($key->environment, ['live', 'test'], true) || $key->id !== self::ID || $key->connectionId !== '') {
            throw $refuse('The e-mails to buyers are set for live or test, with the id "' . self::ID . '".');
        }

        if ($value === null) {
            return null;
        }

        if (!is_array($value) || array_diff(array_map('strval', array_keys($value)), BuyerMail::PURPOSES) !== []) {
            throw $refuse('The setting names the purposes ' . implode(', ', BuyerMail::PURPOSES) . '.');
        }

        $checked = [];

        foreach (BuyerMail::PURPOSES as $purpose) {
            $set = array_key_exists($purpose, $value) ? $value[$purpose] : [];

            if (!is_array($set) || array_diff(array_map('strval', array_keys($set)), ['on', 'sender']) !== [] || !is_bool($set['on'] ?? false)
                || !in_array($set['sender'] ?? null, [null, BuyerMail::AFINA, BuyerMail::SERVICE], true)) {
                throw $refuse("Each purpose has `on` (true or false) and `sender` (afina, service or null); {$purpose} has not.");
            }

            $checked[$purpose] = ['on' => $set['on'] ?? false, 'sender' => $set['sender'] ?? null];
        }

        return $checked;
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        if (DecisionEvidence::roleOf((string) $decision->actor) === DecisionEvidence::AGENT) {
            throw new SettingException(SettingException::INVALID, 'Only a person changes which e-mails buyers get.', $key);
        }

        parent::write($key, $value, $current, $decision);
    }

    public function watched(): iterable
    {
        return [self::key('live'), self::key('test')];
    }

    protected function fileValue(SettingKey $key): mixed
    {
        return null;
    }

    protected function label(SettingKey $key): string
    {
        return "E-mails to buyers ({$key->environment})";
    }
}
