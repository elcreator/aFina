<?php

namespace Elcreator\aFina\Operations;

/** How much harm a repeated or unwanted effect can do. The receiving handler sets the minimum. */
enum OperationClass: string
{
    case READ = 'read';
    case NORMAL_WRITE = 'normal_write';
    case FINANCIAL_WRITE = 'financial_write';
    case IRREVERSIBLE = 'irreversible';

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
