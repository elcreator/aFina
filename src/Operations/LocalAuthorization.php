<?php

namespace Elcreator\aFina\Operations;

/**
 * An explicit go-ahead given locally, by a manager or a local policy, for one
 * operation. IRREVERSIBLE operations run only with one; it is never derived from
 * a hosted suggestion or an unattended default.
 */
final readonly class LocalAuthorization
{
    public function __construct(public string $actorId, public string $reason)
    {
        if (trim($actorId) === '' || strlen($actorId) > 64) {
            throw new \InvalidArgumentException('An authorizing actor id is 1 to 64 bytes.');
        }

        if (trim($reason) === '') {
            throw new \InvalidArgumentException('An authorization needs a reason.');
        }
    }
}
