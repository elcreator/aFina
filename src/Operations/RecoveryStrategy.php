<?php

namespace Elcreator\aFina\Operations;

/** What a request declares for an unknown outcome. */
enum RecoveryStrategy: string
{
    /** The remote can be queried (natural key, provider idempotency key); run() needs a recovery callback. */
    case QUERY = 'query';
    /** No safe way to learn the outcome: an unknown operation waits for manual resolution. */
    case NONE = 'none';
}
