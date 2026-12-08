<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;

/**
 * The state of one provider subscription at $observedAt, as a RecurringProvider answers it or normalize()
 * reports it (a webhook carries it in ProviderFacts). Finance keeps the newest one per subscription and
 * publishes SubscriptionChanged when it differs; an older state never overwrites a newer one.
 *
 * Map provider statuses onto the four of SubscriptionContract::STATUSES, e.g. Stripe `trialing` to active,
 * `unpaid` to past_due and `incomplete_expired` to canceled.
 */
final readonly class SubscriptionState
{
    /**
     * @param string $subscriptionRef the provider's subscription id, at most 128 bytes
     * @param string $observedAt provider time of this state, RFC 3339 UTC with milliseconds: the event time of a
     *        notification, or the time the provider was read. Report milliseconds when the provider has them.
     * @param string $planRef the provider's product or plan id; empty when it has none
     * @param string $priceRef the provider's price id that bills now
     * @param PendingChange|null $pendingChange a price change the provider will apply on its own
     * @param string|null $customerRef the provider's customer id, an opaque reference (never a name or address)
     * @param string|null $localRef the subscriber reference the site passed at checkout, echoed back from metadata
     * @param int|null $sequence a counter the provider raises with every change of the subscription (e.g. an object
     *        version), when it has one: it orders two states observed at the same instant. Null when the provider has
     *        none; then the stored state wins such a tie at the same status.
     */
    public function __construct(
        public string $subscriptionRef,
        public string $status,
        public string $observedAt,
        public string $planRef = '',
        public string $priceRef = '',
        public ?string $currentPeriodStart = null,
        public ?string $currentPeriodEnd = null,
        public bool $cancelAtPeriodEnd = false,
        public ?string $canceledAt = null,
        public ?PendingChange $pendingChange = null,
        public ?string $customerRef = null,
        public ?string $localRef = null,
        public ?int $sequence = null,
    ) {
        if ($subscriptionRef === '' || strlen($subscriptionRef) > SubscriptionContract::MAX_REF) {
            throw new FinanceException('A subscription id is 1 to ' . SubscriptionContract::MAX_REF . ' bytes.');
        }

        if (!in_array($status, SubscriptionContract::STATUSES, true)) {
            throw new FinanceException('A subscription status is one of ' . implode(', ', SubscriptionContract::STATUSES) . '.');
        }

        foreach ([$observedAt, $currentPeriodStart, $currentPeriodEnd, $canceledAt] as $time) {
            if ($time !== null && Timestamp::parse($time) === null) {
                throw new FinanceException('Subscription times are RFC 3339 UTC with milliseconds.');
            }
        }

        if (strlen($planRef) > 191 || strlen($priceRef) > 191) {
            throw new FinanceException('Plan and price references are at most 191 bytes.');
        }

        foreach ([$customerRef, $localRef] as $ref) {
            if ($ref !== null && ($ref === '' || strlen($ref) > 191)) {
                throw new FinanceException('Customer and local references are 1 to 191 bytes.');
            }
        }

        if ($sequence !== null && $sequence < 0) {
            throw new FinanceException('A subscription sequence is not negative.');
        }
    }

    /** What decides whether a newer state is a change: everything but the observation time and sequence. */
    public function content(): array
    {
        $data = $this->toArray();
        unset($data['observed_at'], $data['sequence']);

        return $data;
    }

    public function toArray(): array
    {
        return [
            'subscription_ref' => $this->subscriptionRef,
            'status' => $this->status,
            'observed_at' => $this->observedAt,
            'plan_ref' => $this->planRef,
            'price_ref' => $this->priceRef,
            'current_period_start' => $this->currentPeriodStart,
            'current_period_end' => $this->currentPeriodEnd,
            'cancel_at_period_end' => $this->cancelAtPeriodEnd,
            'canceled_at' => $this->canceledAt,
            'pending_change' => $this->pendingChange?->toArray(),
            'customer_ref' => $this->customerRef,
            'local_ref' => $this->localRef,
        ] + ($this->sequence === null ? [] : ['sequence' => $this->sequence]);
    }

    /** @param array<string, mixed> $data the toArray() form */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key): ?string => isset($data[$key]) ? (string) $data[$key] : null;

        return new self(
            (string) ($data['subscription_ref'] ?? ''),
            (string) ($data['status'] ?? ''),
            (string) ($data['observed_at'] ?? ''),
            (string) ($data['plan_ref'] ?? ''),
            (string) ($data['price_ref'] ?? ''),
            $text('current_period_start'),
            $text('current_period_end'),
            (bool) ($data['cancel_at_period_end'] ?? false),
            $text('canceled_at'),
            is_array($data['pending_change'] ?? null) ? PendingChange::fromArray($data['pending_change']) : null,
            $text('customer_ref'),
            $text('local_ref'),
            isset($data['sequence']) ? (int) $data['sequence'] : null,
        );
    }
}
