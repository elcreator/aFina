<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Support\EventTime;

/** One payment still waiting for the provider, as PaymentQueries::pending() reads it; amounts in minor units. */
final readonly class PendingPayment
{
    /**
     * @param string $id the payment's public uuid, which create() got as PaymentRequest::$paymentId
     * @param string|null $remotePaymentId the provider's id from create(); null until it answered
     * @param string|null $stage PaymentStatus::AWAITING_CUSTOMER or PROCESSING; null for payments stored before stages
     * @param int $pollAttempts status lookups in a row that changed nothing
     */
    public function __construct(
        public string $id,
        public string $connectionId,
        public string $provider,
        public string $environment,
        public ?string $remotePaymentId,
        public ?string $stage,
        public int $amountMinor,
        public string $currency,
        public string $methodCode,
        public \DateTimeImmutable $createdAt,
        public int $pollAttempts = 0,
        public ?\DateTimeImmutable $pollNextAt = null,
    ) {
    }

    /** Seconds since the payment was stored, at $now (default: now). */
    public function ageSeconds(?\DateTimeInterface $now = null): int
    {
        return max(0, ($now ?? new \DateTimeImmutable())->getTimestamp() - $this->createdAt->getTimestamp());
    }

    /** @internal from an afina_payments row */
    public static function fromRow(object $p): self
    {
        $time = static fn ($v): ?\DateTimeImmutable => $v === null ? null : \Carbon\Carbon::parse((string) $v)->utc()->toImmutable();

        return new self(
            (string) $p->uuid,
            (string) $p->connection_id,
            (string) $p->provider,
            (string) $p->environment,
            $p->remote_payment_id === null ? null : (string) $p->remote_payment_id,
            PaymentStatus::stage((string) $p->status, $p->pending_stage ?? null),
            (int) $p->amount_minor,
            (string) $p->currency,
            (string) $p->method_code,
            // The later moment where the row allows two: a payment never looks older than it is.
            EventTime::fixed($p, 'created_at', EventTime::LATER) ?? new \DateTimeImmutable('@0'),
            (int) ($p->poll_attempts ?? 0),
            $time($p->poll_next_at ?? null),
        );
    }
}
