<?php

namespace Elcreator\aFina\Operations;

/** The idempotency key is already recorded for a different request. */
final class OperationConflictException extends OperationException
{
}
