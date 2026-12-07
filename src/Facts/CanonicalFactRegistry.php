<?php

namespace Elcreator\aFina\Facts;

interface CanonicalFactRegistry
{
    public function record(FactCandidate $candidate): CanonicalFactResult;
}
