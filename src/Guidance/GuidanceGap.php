<?php

namespace Elcreator\aFina\Guidance;

/** Why guidance does not settle a question. None of them says that nothing applies. */
enum GuidanceGap: string
{
    /** The jurisdiction or the registration was not stated; one of them alone selects nothing. */
    case CONTEXT_MISSING = 'context_missing';
    /** No installed package has guidance for this topic, jurisdiction and registration. */
    case NOT_COVERED = 'not_covered';
    /** There is guidance, for other days only. */
    case NOT_EFFECTIVE = 'not_effective';
    /** Several records cover the case, and nobody has compared them. */
    case OVERLAPPING = 'overlapping';
    /** The guidance of a package was refused, so something may be missing. */
    case UNREADABLE = 'unreadable';
    /** A source was never compared with the official text. */
    case SOURCE_UNVERIFIED = 'source_unverified';
    /** No professional has reviewed the content. */
    case UNREVIEWED = 'unreviewed';
    /** The sources should have been read again by now. That does not prove that the law changed. */
    case REVIEW_OVERDUE = 'review_overdue';
    /** The text starts after today and may change before it applies. */
    case FUTURE_TEXT = 'future_text';
    /** A later version of the same id covers days of this one. */
    case SUPERSEDED = 'superseded';
    /** The package withdrew the text. */
    case WITHDRAWN = 'withdrawn';
}
