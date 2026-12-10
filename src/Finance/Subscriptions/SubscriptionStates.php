<?php

namespace Elcreator\aFina\Finance\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Subscriptions\SubscriptionEvents;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\PendingChange;
use Elcreator\aFina\Finance\Data\PendingUpdate;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps the newest known state of each provider subscription (afina_subscriptions) and publishes
 * SubscriptionChanged when it changes. A state reported by a notification and one a provider answered a
 * change with go through here alike, ordered by their provider time:
 *
 * - a later observation wins; an earlier one is stale and changes nothing;
 * - at the same instant a higher provider sequence wins, when both states carry one (SubscriptionState::$sequence);
 *   the same sequence keeps the stored state, whatever the status or origin;
 * - otherwise a fresh answer to a call of this site (origin `call`) wins: the site makes its own calls one after
 *   another, so the answer that arrives last is the newest;
 * - a notification (origin `webhook`) wins such a tie only with a status further in the lifecycle (incomplete,
 *   active, past_due, canceled), as in the Buy Me a Coffee subscription state; with the same status the stored state
 *   stays, without a change or an event, so a late notification of one second never undoes a change;
 * - a newer observation with the same content moves the observation time (and sequence) only, without an event.
 *
 * Each change raises `revision` by one, so a consumer applies events by revision and ignores late ones.
 * A reference the newer state lacks (customer, local) keeps its stored value, and an older state still fills a
 * reference the stored one lacks, leaving its lifecycle fields as they are; a filled `local_ref` is published. A state observed more than the
 * event clock skew ahead of now is rejected before anything is written, changed or not, so it never outranks
 * later reports.
 *
 * A trial is kept as `trialing`, the order of the lifecycle included. While `subscriptions.trialing_as_active` is on
 * (the default), consumers see it as `active` in SubscriptionChanged and in find() (visible()); `trial` and
 * `trial_ends_at` tell them about the trial either way, so the first payment (trialing to active) is an ordinary change.
 */
final class SubscriptionStates
{
    public const APPLIED = 'applied';
    public const UNCHANGED = 'unchanged';
    public const STALE = 'stale';

    private const TABLE = 'afina_subscriptions';

    /** @param bool $trialingAsActive config `subscriptions.trialing_as_active`: show `trialing` as `active` to consumers */
    public function __construct(private EventPublisher $publisher, private bool $trialingAsActive = true)
    {
    }

    /** The state as consumers see it: the one place that shows `trialing` as `active` while trialing_as_active is on. */
    public function visible(SubscriptionState $state): SubscriptionState
    {
        return $this->visibleStatus($state->status) === $state->status ? $state : $state->with(status: SubscriptionContract::ACTIVE, trialAsActive: true);
    }

    private function visibleStatus(string $status): string
    {
        return $this->trialingAsActive && $status === SubscriptionContract::TRIALING ? SubscriptionContract::ACTIVE : $status;
    }

    /**
     * Joins the caller's transaction, or runs its own.
     *
     * @param string $causationId what reported the state, e.g. the receipt or the operation; at most 64 bytes
     * @throws QuarantineException when the state does not make a valid event, e.g. a time far ahead
     */
    public function apply(ConnectionInterface $connection, SubscriptionState $state, string $causationId): string
    {
        $observed = Timestamp::parse($state->observedAt);

        if ($observed === null || (int) $observed->format('Uv') > (int) Carbon::now()->format('Uv') + EventValidator::MAX_SKEW_SECONDS * 1000) {
            throw new QuarantineException('invalid_event');
        }

        // Retried on a deadlock when it runs its own transaction (two first reports of one subscription).
        return DB::transaction(fn () => $this->write($connection, $state, $causationId), 3);
    }

    /** The newest known state as consumers see it (visible()), or null when none was reported for this connection. */
    public function find(string $connectionId, string $subscriptionRef): ?SubscriptionState
    {
        $row = DB::table(self::TABLE)->where('connection_id', $connectionId)->where('subscription_ref', $subscriptionRef)->first();

        return $row === null ? null : $this->visible(self::state($row));
    }

    /** The revision of the newest known state; 0 when none was reported. */
    public function revision(string $connectionId, string $subscriptionRef): int
    {
        return (int) DB::table(self::TABLE)->where('connection_id', $connectionId)->where('subscription_ref', $subscriptionRef)->value('revision');
    }

    /**
     * Insert first: the first report is inserted as the complete row of revision 1, or ignored when the row exists;
     * only then is the existing row locked. No locking read ever looks for a row that may not exist yet.
     */
    private function write(ConnectionInterface $connection, SubscriptionState $state, string $causationId): string
    {
        $now = Carbon::now();
        $event = $this->event($connection, $state, null, 1, $causationId);
        $inserted = DB::table(self::TABLE)->insertOrIgnore(self::columns($state) + [
            'uuid' => (string) Str::uuid(),
            'connection_id' => $connection->id(),
            'provider' => $connection->provider(),
            'account_key' => $connection->accountKey(),
            'environment' => $connection->environment(),
            'revision' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted === 1) {
            $this->publisher->publish($event);

            return self::APPLIED;
        }

        $row = DB::table(self::TABLE)->where('connection_id', $connection->id())->where('subscription_ref', $state->subscriptionRef)->lockForUpdate()->first()
            ?? throw new \RuntimeException('The subscription row was neither inserted nor found.');

        $stored = self::state($row);
        $incoming = $state;
        $state = $state->with(customerRef: $state->customerRef ?? $stored->customerRef, localRef: $state->localRef ?? $stored->localRef);
        $changed = $state->content() !== $stored->content();
        $order = strcmp($state->observedAt, $stored->observedAt);
        $sameVersion = false;

        if ($order === 0 && $state->sequence !== null && $stored->sequence !== null) {
            $order = $state->sequence <=> $stored->sequence;
            // The same instant and the same provider version: nothing newer, whatever the status or origin.
            $sameVersion = $order === 0;
        } elseif ($order === 0 && $state->origin === SubscriptionState::ORIGIN_CALL) {
            $order = 1;
        }

        $rank = SubscriptionContract::rank($state->status) <=> SubscriptionContract::rank($stored->status);

        if ($order < 0 || $sameVersion || ($order === 0 && $rank <= 0)) {
            return $this->fillRefs($connection, $row, $stored, $incoming, $causationId);
        }

        if (!$changed) {
            DB::table(self::TABLE)->where('id', $row->id)
                ->update(['observed_at' => self::column($state->observedAt), 'sequence' => $state->sequence, 'updated_at' => $now]);

            return self::UNCHANGED;
        }

        $revision = (int) $row->revision + 1;
        $event = $this->event($connection, $state, $stored->status, $revision, $causationId);
        DB::table(self::TABLE)->where('id', $row->id)->update(self::columns($state) + ['revision' => $revision, 'updated_at' => $now]);
        $this->publisher->publish($event);

        return self::APPLIED;
    }

    /** A stale state still fills the references the stored one lacks; only `local_ref` is in SubscriptionChanged. */
    private function fillRefs(ConnectionInterface $connection, object $row, SubscriptionState $stored, SubscriptionState $incoming, string $causationId): string
    {
        $local = $stored->localRef ?? $incoming->localRef;
        $customer = $stored->customerRef ?? $incoming->customerRef;

        if ($local === $stored->localRef && $customer === $stored->customerRef) {
            return self::STALE;
        }

        $now = Carbon::now();
        $refs = ['local_ref' => $local, 'customer_ref' => $customer, 'updated_at' => $now];

        if ($local === $stored->localRef) {
            DB::table(self::TABLE)->where('id', $row->id)->update($refs);

            return self::UNCHANGED;
        }

        $merged = $stored->with(customerRef: $customer, localRef: $local);
        $revision = (int) $row->revision + 1;
        $event = $this->event($connection, $merged, $stored->status, $revision, $causationId);
        DB::table(self::TABLE)->where('id', $row->id)->update($refs + ['revision' => $revision]);
        $this->publisher->publish($event);

        return self::APPLIED;
    }

    private function event(ConnectionInterface $connection, SubscriptionState $state, ?string $previous, int $revision, string $causationId): IntegrationEvent
    {
        try {
            return SubscriptionEvents::event(SubscriptionContract::CHANGED, [
                'subscription_id' => $state->subscriptionRef,
                'provider' => $connection->provider(),
                'provider_account' => $connection->accountKey(),
                'environment' => $connection->environment(),
                'status' => $this->visibleStatus($state->status),
                'previous_status' => $previous === null ? null : $this->visibleStatus($previous),
                'plan_ref' => $state->planRef,
                'price_ref' => $state->priceRef,
                'current_period_start' => $state->currentPeriodStart,
                'current_period_end' => $state->currentPeriodEnd,
                'cancel_at_period_end' => $state->cancelAtPeriodEnd,
                'canceled_at' => $state->canceledAt,
                'pending_change' => $state->pendingChange?->toArray(),
                'pending_update' => $state->pendingUpdate?->toArray(),
                'trial' => $state->trial(),
                'trial_ends_at' => $state->trialEndsAt,
                'local_ref' => $state->localRef,
                'revision' => $revision,
                'observed_at' => $state->observedAt,
            ], 'afina', $connection->id(), $state->observedAt, causationId: substr($causationId, 0, 64));
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event');
        }
    }

    /** @return array<string, mixed> */
    private static function columns(SubscriptionState $state): array
    {
        return [
            'subscription_ref' => $state->subscriptionRef,
            'local_ref' => $state->localRef,
            'customer_ref' => $state->customerRef,
            'status' => $state->status,
            'plan_ref' => $state->planRef,
            'price_ref' => $state->priceRef,
            'current_period_start' => self::column($state->currentPeriodStart),
            'current_period_end' => self::column($state->currentPeriodEnd),
            'cancel_at_period_end' => $state->cancelAtPeriodEnd,
            'canceled_at' => self::column($state->canceledAt),
            'pending_price_ref' => $state->pendingChange?->priceRef,
            'pending_effective_at' => self::column($state->pendingChange?->effectiveAt),
            'observed_at' => self::column($state->observedAt),
            'sequence' => $state->sequence,
            'trial_ends_at' => self::column($state->trialEndsAt),
            'pending_update_price_ref' => $state->pendingUpdate?->priceRef,
            'pending_update_invoice_ref' => $state->pendingUpdate?->invoiceRef,
        ];
    }

    private static function column(?string $time): ?string
    {
        return $time === null ? null : Timestamp::parse($time)->format('Y-m-d H:i:s.v');
    }

    private static function time(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Timestamp::format(Carbon::parse((string) $value, 'UTC'));
    }

    private static function state(object $row): SubscriptionState
    {
        return new SubscriptionState(
            (string) $row->subscription_ref,
            (string) $row->status,
            (string) self::time($row->observed_at),
            (string) $row->plan_ref,
            (string) $row->price_ref,
            self::time($row->current_period_start),
            self::time($row->current_period_end),
            (bool) $row->cancel_at_period_end,
            self::time($row->canceled_at),
            $row->pending_price_ref === null ? null : new PendingChange((string) $row->pending_price_ref, (string) self::time($row->pending_effective_at)),
            $row->customer_ref === null ? null : (string) $row->customer_ref,
            $row->local_ref === null ? null : (string) $row->local_ref,
            isset($row->sequence) ? (int) $row->sequence : null,
            trialEndsAt: self::time($row->trial_ends_at ?? null),
            pendingUpdate: isset($row->pending_update_price_ref, $row->pending_update_invoice_ref)
                ? new PendingUpdate((string) $row->pending_update_price_ref, (string) $row->pending_update_invoice_ref) : null,
        );
    }
}
