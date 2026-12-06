<?php

namespace Elcreator\aFina\Operations;

/** Thrown by an effect whose request the remote definitely rejected without effect. The operation fails for good. */
class OperationRejectedException extends \RuntimeException
{
}
