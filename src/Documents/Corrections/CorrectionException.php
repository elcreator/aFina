<?php

namespace Elcreator\aFina\Documents\Corrections;

use Elcreator\aFina\Documents\DocumentException;

/**
 * A correction or settlement refused before anything was stored. `reason` is a stable code: original_unknown,
 * original_not_issued, original_cancelled, currency_mismatch, exceeds_correctable, remaining_unknown, remaining_not_covered,
 * line_mismatch, conflict, not_linked, issuer_mismatch, not_pending, not_issued, nothing_to_settle, wrong_settlement, exceeds_settleable,
 * refund_unknown, refund_failed, refund_not_related, refund_exhausted, offset_unknown, lines_required, correction_unknown, document_mismatch, document_not_issued,
 * document_not_cancelled, applied_not_original, open_unknown, exceeds_open, document_ambiguous; and of a person's decision
 * (CorrectionDecisions): changed, already_recorded, not_blocked, reason_required, document_unknown, number_ambiguous.
 */
final class CorrectionException extends DocumentException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
