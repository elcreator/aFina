<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Setup\SetupCheck;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Illuminate\Contracts\Container\Container;

/** aFina's own checks: their texts are in lang/en/setup.php, by the code of the finding. */
abstract class KernelCheck implements SetupCheck
{
    public function __construct(protected Container $app)
    {
    }

    public function label(): string
    {
        return 'aFina::setup.check_' . $this->key();
    }

    /** @param array<string, scalar> $params */
    protected function finding(SetupStatus $status, string $code, ?bool $continues = null, array $params = [], ?SetupTarget $target = null, SetupRole $who = SetupRole::MANAGER, string $subject = ''): SetupFinding
    {
        return new SetupFinding($status, $code, "aFina::setup.{$code}", 'aFina::setup.affects_' . $this->key(), $continues, $who, "aFina::setup.{$code}_action", $target, $params, subject: $subject);
    }

    /** @param array<string, scalar> $params */
    protected function unknown(string $code, array $params = [], ?SetupTarget $target = null, SetupRole $who = SetupRole::MANAGER): SetupFinding
    {
        return $this->finding(SetupStatus::UNKNOWN, $code, null, $params, $target, $who);
    }

    protected function setting(string $key, int $default): int
    {
        $value = $this->app->make('config')->get('cms.settings.' . aFinaServiceProvider::NAME . '.setup.' . $key, $default);

        return is_numeric($value) ? max(1, (int) $value) : $default;
    }

    /** @param list<string> $values */
    protected static function few(array $values, int $max = 8): string
    {
        $values = array_values(array_unique($values));

        return implode(', ', array_slice($values, 0, $max)) . (count($values) > $max ? ', … (' . count($values) . ')' : '');
    }
}
