<?php

namespace Elcreator\aFina\Jobs;

/**
 * Optional merge policy for hints that arrive while a job of the same scope is unfinished.
 * Without it the newer payload replaces the older one. Must be deterministic and bounded.
 */
interface MergesPendingPayload
{
    /**
     * @param array<string, mixed> $older the payload recorded so far
     * @param array<string, mixed> $newer the payload of the latest enqueue
     * @return array<string, mixed>
     */
    public function mergePending(array $older, array $newer): array;
}
