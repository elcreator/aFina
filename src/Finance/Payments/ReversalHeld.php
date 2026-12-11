<?php

namespace Elcreator\aFina\Finance\Payments;

/** @internal rolls back a lookup answer whose reversal could not be applied to a payment it would take off the poll. */
final class ReversalHeld extends \RuntimeException
{
}
