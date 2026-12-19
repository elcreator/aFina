<?php

namespace Elcreator\aFina\Guidance;

/** What a statement of a guidance record is. A screen names the kind beside the text and never merges two. */
enum GuidanceKind: string
{
    /** What a law says, with its source. */
    case LAW = 'law';
    /** What the software does or does not do, whatever the law says. */
    case PRODUCT = 'product';
    /** Made-up facts that show how to read the rest. */
    case EXAMPLE = 'example';
}
