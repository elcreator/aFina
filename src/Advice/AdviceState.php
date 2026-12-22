<?php

namespace Elcreator\aFina\Advice;

/**
 * Where professional review of a decision stands. It is read from what was recorded, never chosen as a label, and it
 * is never mixed with the answer of a setup check: a passed check says nothing about it, a confirmation lifts no block.
 *
 * - `suggested`: a setup check names an accountant or tax adviser for an open decision; nothing was recorded;
 * - `awaiting_response`: the owner recorded that the question was asked;
 * - `owner_reported`: the owner recorded what they were told, without a named adviser and a reference;
 * - `confirmed`: a named adviser, a date and a reference were recorded. aFina checks no credentials;
 * - `due`: a confirmation or a report whose review-by day passed or whose setting changed since.
 */
enum AdviceState: string
{
    case SUGGESTED = 'suggested';
    case AWAITING_RESPONSE = 'awaiting_response';
    case OWNER_REPORTED = 'owner_reported';
    case CONFIRMED = 'confirmed';
    case DUE = 'due';
}
