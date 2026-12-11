<?php

/** Declarations PHPStan cannot find in the borrowed core; scanned, never executed. */

namespace {
    /** The class `evo()` is documented to return in the core's preload functions. */
    class DocumentParser extends \EvolutionCMS\Core
    {
    }
}

namespace Illuminate\JsonSchema\Types {
    /** Fluent builders of laravel/json-schema, which the borrowed core does not install. */
    /**
     * @method static description(string $text)
     * @method static required()
     * @method static default(mixed $value)
     * @method static enum(array $values)
     * @method static min(int|float $value)
     * @method static max(int|float $value)
     * @method static items(mixed $type)
     */
    abstract class Type
    {
    }

    class StringType extends Type
    {
    }

    class IntegerType extends Type
    {
    }

    class BooleanType extends Type
    {
    }

    class ArrayType extends Type
    {
    }

    class ObjectType extends Type
    {
    }
}
