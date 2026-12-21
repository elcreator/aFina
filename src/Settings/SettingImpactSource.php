<?php

namespace Elcreator\aFina\Settings;

/**
 * Says what a change of a setting means for a package's own work, registered in {@see SettingImpacts}. Reads only:
 * it runs for a preview.
 */
interface SettingImpactSource
{
    /**
     * @param list<array<string, mixed>> $diff without secrets, see SettingRedactor::diff()
     * @return ?list<SettingImpact> null when the setting is none of this package's business
     */
    public function impact(SettingKey $key, array $diff): ?array;
}
