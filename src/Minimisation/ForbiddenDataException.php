<?php

namespace Elcreator\aFina\Minimisation;

/** Card data was found. The message carries a JSON Pointer only, never the value. */
final class ForbiddenDataException extends \RuntimeException
{
    public function __construct(public readonly string $pointer)
    {
        parent::__construct("forbidden_data: card data at {$pointer}");
    }
}
