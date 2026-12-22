<?php

namespace Elcreator\aFina\Setup;

/**
 * What a setup answer rests on. It is told apart from the answer itself: "passed" on this site's data, on a test
 * service and on the live service are three different things, and none of them says anything about a law.
 */
enum SetupBasis: string
{
    /** This site's own data and settings; no service was asked. */
    case LOCAL = 'local';
    /** A test or sandbox service answered. It shows that the call works, not what the live service will do. */
    case SIMULATION = 'simulation';
    /** The live service answered. */
    case SERVICE = 'service';
}
