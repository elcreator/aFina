<?php

namespace Elcreator\aFina\Documents\Corrections;

/**
 * Something still owed around the corrections of a document, each tracked on its own. aFina acts on none of them:
 * a manager or the package decides, and a refund is never started from here.
 */
final readonly class CorrectionDuty
{
    /** A reserved correction is not issued yet; with a code when the issuer's API cannot issue it (the external route). */
    public const ISSUE = 'issue_due';
    /** An issued credit is neither refunded, nor applied to this or another document, nor kept as the customer's credit yet. */
    public const SETTLE = 'settlement_due';
    /** An issued debit is not paid yet. */
    public const PAY = 'payment_due';
    /** Money went back for this document and no correction accounts for it yet (a refund that only follows money the accounting service took away is none, see MirroredRefund); no amount when corrections name the refund and the open part is not known. */
    public const CORRECT = 'correction_due';
    /** A correcting document is recorded without a correction here: what it changed is counted from its totals, its settlement is not tracked. */
    public const RECORD = 'record_due';
    /**
     * A person looks: a correcting document whose effect aFina cannot tell (`effect_unknown`), an issued document under the
     * expected external id (or key) of a correction without a document that is not what the correction stands for (`expected_document_differs`), one the service shows and
     * aFina has not recorded (`followed_unrecorded`), a correcting document cancelled later (`correcting_document_cancelled`),
     * a withdrawn correction that still holds settlements no other correction took over (`withdrawn_settled`), a refund several corrections name that they may fully hold as one part or as several (`refund_overlap_unknown`), a payment recorded after a credit was applied to
     * the document itself that leaves it paid above its open amount (`applied_then_paid`), or remaining amounts below zero (`over_corrected`).
     */
    public const REVIEW = 'review';
    public const KINDS = [self::ISSUE, self::SETTLE, self::PAY, self::CORRECT, self::RECORD, self::REVIEW];

    /** @param int|null $amountMinor never below zero, the correction tells the direction; null when not known */
    public function __construct(
        public string $kind,
        public ?int $amountMinor,
        public ?string $currency,
        public ?string $correctionId = null,
        public ?string $documentId = null,
        public ?string $refundId = null,
        public ?string $code = null,
        public ?string $externalId = null,
    ) {
    }
}
