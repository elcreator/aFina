<?php

namespace Elcreator\aFina\Guidance;

/**
 * Whether an official address answers. It says nothing about what the page says: that a source still reads as the
 * guidance quotes it is for a person (docs/guidance.md), and a broken link never changes what a text is worth.
 */
interface LinkProbe
{
    public function reachable(string $url): bool;
}
