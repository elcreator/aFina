<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;

/** Provider answer to refund() or findRefund(); ambiguity is UNKNOWN, never a boolean failure. */
final readonly class RefundResult
{
    /**
     * Error code of recordedElsewhere(): the refund the provider holds for this request is recorded under another aFina
     * refund, so this one returned no money of its own.
     */
    public const RECORDED_ELSEWHERE = 'refund_recorded_elsewhere';

    /**
     * @param string|null $providerRefundId required for CONFIRMED; for PENDING when the provider gave one; for
     *        REJECTED with RECORDED_ELSEWHERE the refund recorded elsewhere
     * @param string|null $refundedAt required for CONFIRMED: provider time, RFC 3339 UTC with milliseconds
     * @param string|null $errorCode for REJECTED: a lowercase code such as `charge_already_refunded`, never message text
     * @param array<string, scalar|null> $evidence normalized, without secrets or card data
     * @param list<PaymentFee> $fees for CONFIRMED: fees the provider reported for the refund, carried into PaymentRefunded
     */
    public function __construct(
        public OutcomeStatus $status,
        public ?string $providerRefundId = null,
        public ?string $refundedAt = null,
        public ?string $errorCode = null,
        public array $evidence = [],
        public array $fees = [],
    ) {
        if ($providerRefundId !== null && ($providerRefundId === '' || strlen($providerRefundId) > 191)) {
            throw new FinanceException('A provider refund id is 1 to 191 bytes.');
        }

        if ($status === OutcomeStatus::CONFIRMED && ($providerRefundId === null || $refundedAt === null)) {
            throw new FinanceException('A confirmed refund carries the provider refund id and its time.');
        }

        if ($refundedAt !== null && Timestamp::parse($refundedAt) === null) {
            throw new FinanceException('A refund time is RFC 3339 UTC with milliseconds.');
        }

        if ($errorCode !== null && !preg_match(ProviderFact::REASON, $errorCode)) {
            throw new FinanceException('A refund error code is a lowercase code of at most 64 bytes.');
        }

        if (!array_is_list($fees) || array_filter($fees, static fn ($fee) => !$fee instanceof PaymentFee) !== []) {
            throw new FinanceException('Refund fees are a list of PaymentFee.');
        }
    }

    /** @param list<PaymentFee> $fees */
    public static function confirmed(string $providerRefundId, string $refundedAt, array $evidence = [], array $fees = []): self
    {
        return new self(OutcomeStatus::CONFIRMED, $providerRefundId, $refundedAt, null, $evidence, $fees);
    }

    public static function pending(?string $providerRefundId = null, array $evidence = []): self
    {
        return new self(OutcomeStatus::PENDING, $providerRefundId, null, null, $evidence);
    }

    public static function rejected(string $errorCode, array $evidence = []): self
    {
        return new self(OutcomeStatus::REJECTED, null, null, $errorCode, $evidence);
    }

    /**
     * "Not this refund", final: the only refund the provider holds for this request is $providerRefundId, and aFina
     * recorded it under another refund of the payment (it is in RefundRequest::$recordedRefundRefs). From findRefund(),
     * aFina releases the reservation (`failed`, error code RECORDED_ELSEWHERE) only when it holds that id under another
     * refund of the same payment that keeps its amount; otherwise the refund stays reserved as unclear.
     */
    public static function recordedElsewhere(string $providerRefundId, array $evidence = []): self
    {
        return new self(OutcomeStatus::REJECTED, $providerRefundId, null, self::RECORDED_ELSEWHERE, $evidence);
    }

    /** Whether this is a recordedElsewhere() answer. */
    public function isRecordedElsewhere(): bool
    {
        return $this->status === OutcomeStatus::REJECTED && $this->errorCode === self::RECORDED_ELSEWHERE && $this->providerRefundId !== null;
    }

    public static function unknown(): self
    {
        return new self(OutcomeStatus::UNKNOWN);
    }

    /** @param array<string, mixed> $data the toArray() form */
    public static function fromArray(array $data): self
    {
        return new self(
            OutcomeStatus::from((string) ($data['status'] ?? '')),
            isset($data['provider_refund_id']) ? (string) $data['provider_refund_id'] : null,
            isset($data['refunded_at']) ? (string) $data['refunded_at'] : null,
            isset($data['error_code']) ? (string) $data['error_code'] : null,
            (array) ($data['evidence'] ?? []),
            array_map(static fn ($fee) => PaymentFee::fromArray($fee), array_values((array) ($data['fees'] ?? []))),
        );
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'provider_refund_id' => $this->providerRefundId,
            'refunded_at' => $this->refundedAt,
            'error_code' => $this->errorCode,
            'evidence' => $this->evidence,
        ] + ($this->fees === [] ? [] : ['fees' => array_map(static fn (PaymentFee $fee) => $fee->toArray(), $this->fees)]);
    }
}
