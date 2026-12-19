<?php

namespace Elcreator\aFina\Documents\Issuers;

/** An issuer that cannot be assigned, or a claim made wrongly. The message is safe to show to the operator. */
final class IssuerException extends \RuntimeException
{
}
