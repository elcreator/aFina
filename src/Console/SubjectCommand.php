<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Console\Command;

/** Shared subject options of afina:subject:find|export|erase. */
abstract class SubjectCommand extends Command
{
    protected function subject(): ?SubjectSelector
    {
        try {
            return SubjectSelector::parse(
                array_map('strval', (array) $this->option('local')),
                array_map('strval', (array) $this->option('external')),
                (string) $this->option('provider'),
            );
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Use --local=type:id and/or --external=id.');

            return null;
        }
    }
}
