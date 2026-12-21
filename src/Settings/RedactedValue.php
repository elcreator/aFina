<?php

namespace Elcreator\aFina\Settings;

/** A value that may be shown and kept: hidden places hold {@see \Elcreator\aFina\Security\SecretMask::MASK}. */
final readonly class RedactedValue
{
    /** @param list<string> $hidden JSON pointers of the hidden places */
    public function __construct(public mixed $value, public array $hidden)
    {
    }
}
