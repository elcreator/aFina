<?php

namespace Elcreator\aFina\Security;

/** Neither `AFINA_SECRET` nor the key file holds a key: work that needs one can wait instead of failing. */
final class MissingSecretException extends CryptException
{
}
