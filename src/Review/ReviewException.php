<?php

namespace Elcreator\aFina\Review;

/** A review cannot be closed (unknown, or closed already). The message is shown to the operator: no secrets in it. */
final class ReviewException extends \RuntimeException
{
}
