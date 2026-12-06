<?php

namespace Elcreator\aFina\Operations;

/** How much harm a repeated or unwanted effect can do. The receiving handler sets the minimum. */
enum OperationClass: string
{
    case READ = 'read';
    case NORMAL_WRITE = 'normal_write';
    case FINANCIAL_WRITE = 'financial_write';
    case IRREVERSIBLE = 'irreversible';

    /** Accepts the stored value (`normal_write`) or the case name (`NORMAL_WRITE`). */
    public static function parse(string $class): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->value === $class || $case->name === $class) {
                return $case;
            }
        }

        return null;
    }

    public function rank(): int
    {
        return match ($this) {
            self::READ => 0,
            self::NORMAL_WRITE => 1,
            self::FINANCIAL_WRITE => 2,
            self::IRREVERSIBLE => 3,
        };
    }

    public function atLeast(self $minimum): bool
    {
        return $this->rank() >= $minimum->rank();
    }
}
