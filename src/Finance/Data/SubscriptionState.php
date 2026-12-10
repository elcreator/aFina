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
 * Map provider statuses onto the five of SubscriptionContract::STATUSES, e.g. Stripe `unpaid` to past_due and
 * `incomplete_expired` to canceled. Report a trial as `trialing` with $trialEndsAt, never as active yourself: Finance
 * keeps it and shows it as active to consumers while `subscriptions.trialing_as_active` is on (SubscriptionStates::visible()).
 */
final readonly class SubscriptionState
{
    /** Reported by a notification (the default); it never wins a tie at the same instant at the same status. */
    public const ORIGIN_WEBHOOK = 'webhook';
    /** The provider's answer to a call of this site (RecurringPayments sets it); it wins a tie at the same instant. */
    public const ORIGIN_CALL = 'call';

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
     *        none; then $origin decides such a tie.
     * @param string $origin ORIGIN_WEBHOOK or ORIGIN_CALL. Finance sets it itself: ORIGIN_CALL for a fresh answer to a call
     *        through RecurringPayments, ORIGIN_WEBHOOK for a state from normalize() or a replayed answer.
     * @param string|null $trialEndsAt when the trial ends or ended (e.g. Stripe `trial_end`), RFC 3339 UTC; null without a trial
     * @param PendingUpdate|null $pendingUpdate a price change that waits for its update invoice to be paid (ChangesPriceWhenPaid);
     *        $priceRef is still the old price meanwhile
     * @param bool $trialAsActive set only by SubscriptionStates::visible(): the status `active` stands for `trialing`, so trial()
     *        stays true. A provider never sets it.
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
        public string $origin = self::ORIGIN_WEBHOOK,
        public ?string $trialEndsAt = null,
        public ?PendingUpdate $pendingUpdate = null,
        public bool $trialAsActive = false,
    ) {
        if ($subscriptionRef === '' || strlen($subscriptionRef) > SubscriptionContract::MAX_REF) {
            throw new FinanceException('A subscription id is 1 to ' . SubscriptionContract::MAX_REF . ' bytes.');
        }

        if (!in_array($status, SubscriptionContract::STATUSES, true)) {
            throw new FinanceException('A subscription status is one of ' . implode(', ', SubscriptionContract::STATUSES) . '.');
        }

        foreach ([$observedAt, $currentPeriodStart, $currentPeriodEnd, $canceledAt, $trialEndsAt] as $time) {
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

        if ($trialAsActive && $status !== SubscriptionContract::ACTIVE) {
            throw new FinanceException('Only an active status stands for a trial.');
        }

        if ($origin !== self::ORIGIN_WEBHOOK && $origin !== self::ORIGIN_CALL) {
            throw new FinanceException('A subscription state comes from a webhook or a call.');
        }
    }

    /** The same state, as reported by $origin. */
    public function withOrigin(string $origin): self
    {
        return $origin === $this->origin ? $this : $this->with(origin: $origin);
    }

    /**
     * A copy with the named constructor arguments replaced, e.g. `$state->with(status: 'active')`.
     *
     * @param mixed ...$changes constructor arguments by name
     */
    public function with(mixed ...$changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /** Whether the subscription is in its trial now: status `trialing`, also when it is shown as active. */
    public function trial(): bool
    {
        return $this->status === SubscriptionContract::TRIALING || $this->trialAsActive;
    }

    /** What decides whether a newer state is a change: everything but the observation time, sequence and origin. */
    public function content(): array
    {
        $data = $this->toArray();
        unset($data['observed_at'], $data['sequence'], $data['origin']);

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
        ] + ($this->trialEndsAt === null ? [] : ['trial_ends_at' => $this->trialEndsAt])
            + ($this->pendingUpdate === null ? [] : ['pending_update' => $this->pendingUpdate->toArray()])
            + ($this->trialAsActive ? ['trial_as_active' => true] : [])
            + ($this->sequence === null ? [] : ['sequence' => $this->sequence])
            + ($this->origin === self::ORIGIN_WEBHOOK ? [] : ['origin' => $this->origin]);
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
            ($data['origin'] ?? null) === self::ORIGIN_CALL ? self::ORIGIN_CALL : self::ORIGIN_WEBHOOK,
            $text('trial_ends_at'),
            is_array($data['pending_update'] ?? null) ? PendingUpdate::fromArray($data['pending_update']) : null,
            ($data['trial_as_active'] ?? false) === true,
        );
    }
}
