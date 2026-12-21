<?php

namespace Elcreator\aFina\Setup;

/** A regular run of a package, and when it last succeeded. */
final readonly class SyncNeed
{
    /**
     * @param string $label translation key or text: what is read or written
     * @param ?\DateTimeInterface $lastSuccessAt null: never, or not known
     * @param int $maxAgeMinutes a success older than this means that it has stopped
     */
    public function __construct(public string $label, public ?\DateTimeInterface $lastSuccessAt, public int $maxAgeMinutes)
    {
        if (trim($label) === '' || $maxAgeMinutes < 1) {
            throw new SetupException('A sync need has a label and an age of at least one minute.');
        }
    }
}
