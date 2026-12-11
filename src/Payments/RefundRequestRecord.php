<?php

namespace Elcreator\aFina\Payments;

/** One refund request as its requester and the manager see it; note and evidence are the requester's. */
final readonly class RefundRequestRecord
{
    public const REQUESTED = 'requested';
    public const APPROVED = 'approved';
    public const REFUNDED = 'refunded';
    public const FAILED = 'failed';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const STATUSES = [self::REQUESTED, self::APPROVED, self::REFUNDED, self::FAILED, self::REJECTED, self::CANCELLED];

    /** Withdrawal under consumer law, a trial that did not suit, a goodwill refund, anything else. */
    public const REASONS = ['withdrawal', 'trial', 'goodwill', 'other'];
    public const REQUESTERS = ['customer', 'system', 'package'];

    /**
     * @param string $paymentId aFina payment uuid
     * @param int $amountMinor the requested amount (for a full request: what was left to refund when it was made)
     * @param bool $full the requester asked for everything left
     * @param array<string, scalar> $evidence e.g. `waiver_acknowledged` => true
     * @param int|null $approvedMinor the amount the manager approved
     * @param string|null $refundId the afina_refunds uuid of the approved refund
     */
    public function __construct(
        public string $id,
        public string $paymentId,
        public string $status,
        public int $amountMinor,
        public string $currency,
        public bool $full,
        public string $reasonCode,
        public string $requestedBy,
        public string $source,
        public string $requestKey,
        public string $note,
        public array $evidence,
        public ?int $approvedMinor,
        public ?string $refundId,
        public ?string $decidedBy,
        public ?string $decidedAt,
        public string $decisionReason,
        public ?string $errorCode,
        public ?string $createdAt,
    ) {
    }
}
