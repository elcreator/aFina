<?php

namespace Elcreator\aFina\Security;

/** The key file exists but this process cannot read it: a setup error that must not pass for a missing key. */
final class UnreadableSecretException extends CryptException
{
}
