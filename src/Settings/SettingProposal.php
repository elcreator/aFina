<?php

namespace Elcreator\aFina\Settings;

/** One setting to change, with the whole value it is to have. */
final readonly class SettingProposal
{
    /** @param mixed $value null to remove the setting; a mask shown for a hidden place keeps what is stored there */
    public function __construct(public SettingKey $key, #[\SensitiveParameter] public mixed $value)
    {
    }
}
