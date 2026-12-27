<?php

namespace Elcreator\aFina\Settings;

/** A setting as it is stored now. Holds the real value: show and keep only what {@see SettingRedactor} returns. */
final readonly class SettingState
{
    /** Changed through aFina. */
    public const MANAGER = 'manager';
    /** Set in the configuration files. */
    public const FILE = 'file';
    /** Kept by a hosted service. */
    public const HOSTED = 'hosted';

    public mixed $value;

    /**
     * @param mixed $value JSON-encodable; null when the setting does not exist
     * @param int $version the setting's own revision number; every write through aFina raises it
     * @param string $where for a setting managed elsewhere: where to change it
     * @param list<string> $secrets secret values known to belong to the setting, hidden wherever they appear in the value
     * @param int $openText for a setting whose texts are published, such as those of e-mails: up to so many bytes they are
     *        shown and kept without looking for what may be a credential. 0: they are not
     */
    public function __construct(
        mixed $value,
        public int $version = 0,
        public string $managedBy = self::MANAGER,
        public string $label = '',
        public string $where = '',
        #[\SensitiveParameter] public array $secrets = [],
        public int $openText = 0,
    ) {
        $this->value = SettingRedactor::stored($value);
    }
}
