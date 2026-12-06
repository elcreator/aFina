<?php

namespace Elcreator\aFina\Finance\Data;

/** Outcome of a provider mutation; ambiguity is UNKNOWN, never a boolean failure. */
enum OutcomeStatus: string
{
    case CONFIRMED = 'confirmed';
    case PENDING = 'pending';
    case REJECTED = 'rejected';
    case UNKNOWN = 'unknown';
}
