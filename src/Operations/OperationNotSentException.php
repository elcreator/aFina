<?php

namespace Elcreator\aFina\Operations;

/**
 * Thrown by an effect that knows the request never reached the remote, or was
 * refused before any effect (connection refused, a 429 with no processing). The
 * operation goes back to pending and the next run() executes it again. When in
 * doubt, throw anything else: the outcome is then unknown.
 */
class OperationNotSentException extends \RuntimeException
{
}
