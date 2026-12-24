<?php

namespace Elcreator\aFina\References;

use RuntimeException;

/** A refused binding. Thrown as it is for invalid input; the subclasses say what a caller can do about the other refusals. */
class ReferenceException extends RuntimeException
{
}
