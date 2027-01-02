<?php

namespace Elcreator\aFina\Connections;

/** What a connection check showed, apart from whether the connection may be used (its status). */
enum CheckOutcome: string
{
    /** The service answered and took the login, also with limited functionality. */
    case Accepted = 'accepted';

    /** The service answered and refused the login (401, 403). */
    case Refused = 'refused';

    /** No usable answer came: a timeout, an outage, a rate limit or an error of the service. */
    case Unreachable = 'unreachable';

    /** The service was not asked, e.g. the package has no check or only read the settings. */
    case NotAsked = 'not_asked';

    /** Something has to be filled in or connected first. */
    case Misconfigured = 'misconfigured';
}
