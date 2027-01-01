<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\Support\BusinessZone;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Money a person recorded in the shop by hand, kept with what proves it: the shop's ledger row (the source of truth),
 * amount, currency, method, the day it was paid, the bank or terminal reference and who recorded it.
 *
 * A paid status alone (sCommerce's "Paid" on an order or for several orders) names no method, day or reference, so it
 * is no money: it waits for a person to say it was received, with those details, or that no money came.
 */
final class ManualMoney
{
    public const TABLE = 'afina_shop_manual_money';

    public const RECORDED = 'recorded';
    public const PAID_FLAG = 'paid_flag';

    /** Kind and basis of a refund row the shop wrote that Finance could not count. */
    public const REFUND = 'refund';

    public const HELD = 'held';
    public const CAPTURED = 'captured';
    public const DECLINED = 'declined';
    public const WITHDRAWN = 'withdrawn';
    /** A payment counted from a paid status that a person checked later and found right (EarlierCaptures). */
    public const CONFIRMED = 'confirmed';

    /** Review code of a paid status without a recorded receipt. */
    public const CODE_PAID_FLAG = 'SHOP_PAID_WITHOUT_RECEIPT';

    /** Review code of a refund recorded in the shop that is more than its payment still holds in Finance. */
    public const CODE_REFUND_ABOVE = 'SHOP_REFUND_ABOVE_CAPTURE';

    public const RECEIVED = 'received';
    public const NO_MONEY = 'no_money';
    /** A refund the accountant deals with outside Finance; Finance never counts it. */
    public const HANDLED = 'handled';

    /** Ledger metadata of a receipt recorded in aFina's form. */
    public const PAID_ON = 'paid_on';
    /** The time zone `paid_on` was told in, an IANA name; a row of an older form has none. */
    public const PAID_ON_ZONE = 'paid_on_zone';
    public const TRANSACTION_REF = 'transaction_ref';
    public const RECORDED_BY = 'recorded_by';

    public const MAX_REF = 191;

    private bool $zoned = false;

    /** @param (\Closure(int): void)|null $counted called with the ledger row id in the transaction that counts a paid status as received */
    public function __construct(
        private SCommerceAdapter $adapter,
        private InternalPayments $payments,
        private ?ManualReceipts $receipts = null,
        private ?\Closure $counted = null,
    ) {
    }

    /**
     * A captured row made by a paid status: sCommerce writes `admin_override` when a manager sets the status (a new row,
     * or an existing one turned captured) and `source: manager_bulk_paid` for "Paid" on several orders.
     */
    public static function paidFlag(object $row): bool
    {
        $metadata = OrderMapper::json($row->metadata ?? null);
        $override = $metadata['admin_override'] ?? null;

        if (is_array($override)) {
            // Set to captured by the manager; another status set by hand earlier says nothing of a later capture.
            return !array_key_exists('to', $override) || $override['to'] === 'captured';
        }

        return ($metadata['source'] ?? null) === 'manager_bulk_paid';
    }

    /**
     * Whether a counted row came from a paid status, also when the shop took that status back since: only a paid status
     * makes a row of the provider `manual`. Of another provider's row taken back nothing tells who had set it captured.
     */
    public static function flagged(object $row): bool
    {
        $metadata = OrderMapper::json($row->metadata ?? null);

        return self::paidFlag($row) || ($row->provider === ShopPayments::MANUAL && is_array($metadata['admin_override'] ?? null) && !isset($metadata[ManualReceipts::METHOD]));
    }

    /**
     * RFC 3339 time of a payment made on $paidOn, always on that day in $zone: the ledger's time when it is on that day,
     * else noon UTC, else (far east of UTC, where noon UTC is the next day) SiteDay::at().
     *
     * @param string|null $zone the time zone the day was told in; null for the website's
     */
    public static function occurredAt(?string $paidOn, \DateTimeInterface $capturedAt, ?string $zone = null): string
    {
        $zone ??= SiteDay::zone();

        if ($paidOn === null || !self::validDate($paidOn, $zone)) {
            return Timestamp::format($capturedAt);
        }

        $time = Carbon::instance($capturedAt);

        if (SiteDay::of($time, $zone) !== $paidOn) {
            // Noon UTC is that day in most zones, so books kept in another zone than the website's get the same day.
            $noon = Carbon::parse($paidOn . ' 12:00:00', 'UTC');
            $time = SiteDay::of($noon, $zone) === $paidOn ? $noon : Carbon::instance(SiteDay::at($paidOn, $zone));
        }

        // Never ahead of now: the day may have begun in the zone while it is not noon UTC yet.
        return Timestamp::format($time->min(Carbon::now()));
    }

    /**
     * The time zone the day of a ledger row was told in: the one kept with it, else the website's.
     *
     * @param array<string, mixed> $metadata of the ledger row
     */
    public static function zoneTold(array $metadata): string
    {
        $zone = $metadata[self::PAID_ON_ZONE] ?? null;

        return is_string($zone) && EventTime::isZone($zone) ? $zone : SiteDay::zone();
    }

    /**
     * Whether a receipt keeps no time zone, as one of an earlier form: what zoneTold() says of it is a guess.
     *
     * @param array<string, mixed> $metadata of the ledger row
     */
    public static function zoneAssumed(array $metadata): bool
    {
        return isset($metadata[ManualReceipts::METHOD]) && ($metadata[self::PAID_ON_ZONE] ?? null) !== self::zoneTold($metadata);
    }

    /** YYYY-MM-DD of a real day, not after today in $zone (null for the website's). */
    public static function validDate(string $value, ?string $zone = null): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && $value >= '2000-01-01' && $value <= SiteDay::of(Carbon::now(), $zone);
    }

    /** A bank or terminal reference: up to 191 bytes, no control characters. */
    public static function validRef(string $value): bool
    {
        return strlen($value) <= self::MAX_REF && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1 && mb_check_encoding($value, 'UTF-8');
    }

    public function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Whether the row waits for a decision or was decided not to be money, so it never becomes a capture by itself. */
    public function keepsOut(int $rowId): bool
    {
        return $this->installed() && DB::table(self::TABLE)->where('commerce_source', OrderMapper::SOURCE)->where('ledger_row_id', $rowId)
            ->whereIn('state', [self::HELD, self::DECLINED])->exists();
    }

    /**
     * Blanks what people wrote about money of erased orders. The reference stays, as evidence and to match an accounting copy.
     *
     * @param list<string> $orders
     */
    public static function forget(Connection $db, array $orders): void
    {
        if ($orders !== [] && $db->getSchemaBuilder()->hasTable(self::TABLE)) {
            $db->table(self::TABLE)->where('commerce_source', OrderMapper::SOURCE)->whereIn('order_local_id', array_values(array_unique($orders)))->whereNotNull('reason')->update(['reason' => null]);
        }
    }

    /** A paid status to decide on; nothing when it is there already. */
    public function hold(object $row, Model $order, string $environment, string $method): void
    {
        if (!$this->installed()) {
            return;
        }

        $now = Carbon::now();
        // Marked paid again after the shop took the status back: a new question.
        // The zone stays: sCommerce sets `captured_at` once, so the row still shows the time of the zone kept here.
        DB::table(self::TABLE)->where('commerce_source', OrderMapper::SOURCE)->where('ledger_row_id', (int) $row->id)->where('state', self::WITHDRAWN)
            ->update(['state' => self::HELD, 'code' => self::CODE_PAID_FLAG, 'revision' => DB::raw('revision + 1'), 'opened_at' => $now,
                'amount_minor' => SCommerceLedger::money((string) $row->amount, strtoupper((string) $row->currency))->amount_minor, 'method_code' => $method,
                'decision' => null, 'decided_by' => null, 'reason' => null, 'decided_at' => null, 'updated_at' => $now]);
        DB::table(self::TABLE)->insertOrIgnore($this->base($row, $order, $environment) + [
            'basis' => self::PAID_FLAG,
            'method_code' => $method,
            'actor' => self::flagActor($row),
            'state' => self::HELD,
            'code' => self::CODE_PAID_FLAG,
            'opened_at' => $now,
        ]);
    }

    /**
     * A refund row above what its Finance payment $payment still holds: it waits for a person, Finance stays as it is.
     * Nothing when it waits already; a refund the shop took back and wrote again asks again.
     */
    public function exceeds(object $row, object $payment, Money $money): void
    {
        if (!$this->installed()) {
            return;
        }

        $now = Carbon::now();
        $open = ['state' => self::HELD, 'code' => self::CODE_REFUND_ABOVE, 'opened_at' => $now, 'amount_minor' => $money->amount_minor, 'currency' => $money->currency,
            'payment_uuid' => (string) $payment->uuid, 'updated_at' => $now];
        DB::table(self::TABLE)->where('commerce_source', OrderMapper::SOURCE)->where('ledger_row_id', (int) $row->id)->where('state', self::WITHDRAWN)
            ->update($open + ['revision' => DB::raw('revision + 1'), 'decision' => null, 'decided_by' => null, 'reason' => null, 'decided_at' => null]);
        DB::table(self::TABLE)->insertOrIgnore($open + [
            'uuid' => (string) Str::uuid(),
            'commerce_source' => OrderMapper::SOURCE,
            'ledger_row_id' => (int) $row->id,
            'environment' => (string) $payment->environment,
            'order_local_id' => (string) $payment->order_local_id,
            'kind' => self::REFUND,
            'basis' => self::REFUND,
            'method_code' => (string) $payment->method_code,
            'created_at' => $now,
        ] + $this->zone());
    }

    /** A receipt entered with its details, after its capture: kept so an accounting service's copy of it can be matched. */
    public function recorded(object $row, Model $order, string $environment, string $method, string $paymentUuid): void
    {
        $metadata = OrderMapper::json($row->metadata ?? null);

        if (!$this->installed() || !isset($metadata[ManualReceipts::METHOD])) {
            return;
        }

        $ref = is_string($metadata[self::TRANSACTION_REF] ?? null) ? $metadata[self::TRANSACTION_REF] : '';
        $paidOn = is_string($metadata[self::PAID_ON] ?? null) && self::validDate($metadata[self::PAID_ON], self::zoneTold($metadata)) ? $metadata[self::PAID_ON] : null;
        DB::table(self::TABLE)->insertOrIgnore($this->zone(self::zoneTold($metadata), self::zoneAssumed($metadata) ? EventTime::ASSUMED : EventTime::RECORDED) + $this->base($row, $order, $environment) + [
            'basis' => self::RECORDED,
            'method_code' => $method,
            'transaction_ref' => $ref !== '' && self::validRef($ref) ? $ref : null,
            'paid_on' => $paidOn,
            'actor' => self::recordedBy($row),
            'state' => self::CAPTURED,
            'payment_uuid' => $paymentUuid,
        ]);
    }

    /**
     * The row is not captured any more (marked unpaid again): its open review closes, nothing was counted. A decision of
     * no money ends with it too, so marking the order paid again asks again.
     */
    public function withdraw(int ...$rowIds): void
    {
        if ($rowIds !== [] && $this->installed()) {
            DB::table(self::TABLE)->where('commerce_source', OrderMapper::SOURCE)->whereIn('ledger_row_id', $rowIds)->whereIn('state', [self::HELD, self::DECLINED])
                ->update(['state' => self::WITHDRAWN, 'code' => null, 'revision' => DB::raw('revision + 1'), 'updated_at' => Carbon::now()]);
        }
    }

    /** The reference a person entered for this Finance payment: '' without one, null when it is no receipt recorded here. */
    public function referenceOf(string $paymentId): ?string
    {
        $entry = $this->installed() ? DB::table(self::TABLE)->where('payment_uuid', $paymentId)->where('state', self::CAPTURED)->first(['transaction_ref']) : null;

        return $entry === null ? null : (string) $entry->transaction_ref;
    }

    /**
     * Refunds of an aFina payment that a person recorded in the shop (sCommerce's "record external refund") and that
     * aFina has not heard of yet: minor units by the capture's provider fact id (PaymentRefunder::countOutside()).
     *
     * @return array<string, int>
     */
    public function refundedOutside(object $payment): array
    {
        if ($payment->commerce_source !== OrderMapper::SOURCE || $payment->connection_id === '' || !Schema::hasTable('s_order_payments')) {
            return [];
        }

        try {
            $provider = SCommerceLedger::provider((string) $payment->provider, (string) $payment->environment);
        } catch (\InvalidArgumentException) {
            return [];
        }

        $known = DB::table('afina_refunds')->where('payment_id', $payment->id)->whereNotNull('provider_refund_id')->pluck('provider_refund_id')
            ->map(static fn ($ref) => (string) $ref)->all();
        // Only captures of this payment: another aFina payment of the order through the same provider is refunded on its own.
        $captures = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', FactKind::CAPTURE->value)
            ->pluck('provider_fact_id')->map(static fn ($ref) => (string) $ref)->all();
        $held = [];

        foreach (DB::table('s_order_payments')->where('order_id', (int) $payment->order_local_id)->where('kind', 'refund')->where('provider', $provider)
            ->whereIn('status', ['pending', 'refunded', 'partially_refunded'])->get(['amount', 'currency', 'provider_ref', 'metadata']) as $row) {
            $metadata = OrderMapper::json($row->metadata ?? null);
            $parent = (string) preg_replace('/#\d+$/D', '', trim((string) ($metadata['_ledger']['parent_provider_ref'] ?? '')));

            // Rows aFina wrote, and refunds the provider reported since, are in Finance already.
            if ($parent === '' || !in_array($parent, $captures, true) || isset($metadata['afina_refund_id']) || isset($metadata['afina_fact_id']) || in_array((string) $row->provider_ref, $known, true)
                || strtoupper((string) $row->currency) !== $payment->currency) {
                continue;
            }

            $held[$parent] = ($held[$parent] ?? 0) + SCommerceLedger::money((string) $row->amount, (string) $payment->currency)->amount_minor;
        }

        return $held;
    }

    /**
     * Captures made from a paid status before it waited for a decision (or while `scommerce.paid_status` is `capture`),
     * oldest first, read-only: what an accountant compares with the bank. EarlierCaptures confirms one. Reads at most 500 captures a call.
     *
     * @return array{rows: list<array{payment: string, order: string, ledger_row: int, amount: string, method: string, captured_at: string, zone: string, zone_from: string|null, environment: string, held_minor: int, holds: string}>, next: int|null}
     *         captured_at: when the capture happened, as connectors were told, in the local time of `zone`, the time zone kept with the payment
     *         next: the cursor of the following page, null at the end
     */
    public function earlier(int $limit = 50, int $after = 0): array
    {
        $limit = max(1, min(200, $limit));
        $payments = DB::table('afina_payments')->where('provider', ShopPayments::SOURCE)->where('connection_id', '')->where('id', '>', $after)
            ->where('remote_payment_id', 'like', 'ledger:%')->orderBy('id')->limit(500)->get(['id', 'uuid', 'order_local_id', 'amount_minor', 'currency', 'method_code', 'remote_payment_id', 'created_at', 'environment', 'captured_minor', 'refunded_minor',
                ...(Schema::hasColumns('afina_payments', ['created_ts', 'day_zone', 'day_zone_from']) ? ['created_ts', 'day_zone', 'day_zone_from'] : [])]);
        $decided = $this->installed() ? DB::table(self::TABLE)->where('kind', '!=', self::REFUND)->whereIn('payment_uuid', $payments->pluck('uuid')->all())->pluck('payment_uuid')->all() : [];
        $rows = DB::table('s_order_payments')->whereIn('id', $payments->map(static fn ($p) => (int) substr((string) $p->remote_payment_id, 7))->all())
            ->get(['id', 'provider', 'metadata'])->keyBy('id');
        // The time the capture was told with: the payment itself may have been recorded later.
        $captures = DB::table('afina_transactions')->where('type', FactKind::CAPTURE->value)->whereIn('payment_id', $payments->pluck('id')->all())->orderByDesc('id')->pluck('occurred_at', 'payment_id');
        $found = [];
        $last = null;

        foreach ($payments as $payment) {
            $last = (int) $payment->id;
            $row = $rows->get((int) substr((string) $payment->remote_payment_id, 7));

            if ($row !== null && !in_array($payment->uuid, $decided, true) && self::flagged($row)) {
                $held = max(0, (int) $payment->captured_minor - (int) $payment->refunded_minor);
                $zone = EventTime::zoneOf($payment);
                $at = ($captures[$payment->id] ?? null) === null ? EventTime::told($payment, 'created_at') : new \DateTimeImmutable((string) $captures[$payment->id], new \DateTimeZone('UTC'));
                $found[] = ['payment' => (string) $payment->uuid, 'order' => (string) $payment->order_local_id, 'ledger_row' => (int) $row->id,
                    'amount' => (new Money((int) $payment->amount_minor, (string) $payment->currency))->toDecimalString() . ' ' . $payment->currency,
                    'method' => (string) $payment->method_code, 'captured_at' => (string) $at?->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s'),
                    'zone' => $zone, 'zone_from' => ($payment->day_zone_from ?? null) === null ? null : (string) $payment->day_zone_from,
                    'environment' => (string) $payment->environment, 'held_minor' => $held, 'holds' => (new Money($held, (string) $payment->currency))->toDecimalString() . ' ' . $payment->currency];
            }

            if (count($found) === $limit) {
                break;
            }
        }

        $more = $last !== null && DB::table('afina_payments')->where('provider', ShopPayments::SOURCE)->where('connection_id', '')->where('id', '>', $last)->exists();

        return ['rows' => $found, 'next' => $more ? $last : null];
    }

    /**
     * Money recorded by hand whose Finance time is on another day than the person told, in the time zone kept with it:
     * oldest first, read-only, for a person to correct. Reads at most 500 entries a call.
     *
     * @return array{rows: list<array{payment: string, order: string, environment: string, ledger_row: int, amount: string, method: string, paid_on: string, counted_on: string, occurred_at: string, zone: string, zone_from: string|null, event: string|null}>, next: int|null}
     *         next: the cursor of the following page, null at the end
     */
    public function misdated(int $limit = 50, int $after = 0): array
    {
        if (!$this->installed()) {
            return ['rows' => [], 'next' => null];
        }

        $limit = max(1, min(200, $limit));
        $told = static fn (int $after) => DB::table(self::TABLE)->where('id', '>', $after)->where('state', self::CAPTURED)->where('kind', '!=', self::REFUND)
            ->whereNotNull('paid_on')->whereNotNull('payment_uuid');
        $entries = $told($after)->orderBy('id')->limit(500)->get();
        $captures = DB::table('afina_transactions as t')->join('afina_payments as p', 'p.id', '=', 't.payment_id')->where('t.type', FactKind::CAPTURE->value)
            ->whereIn('p.uuid', $entries->pluck('payment_uuid')->all())->get(['p.uuid as payment', 't.occurred_at', 't.event_id'])->keyBy('payment');
        $found = [];
        $last = null;

        foreach ($entries as $entry) {
            $last = (int) $entry->id;
            $capture = $captures->get($entry->payment_uuid);
            $zone = EventTime::zoneOf($entry);
            $at = $capture === null ? null : new \DateTimeImmutable((string) $capture->occurred_at, new \DateTimeZone('UTC'));
            $paidOn = substr((string) $entry->paid_on, 0, 10);

            if ($at !== null && SiteDay::of($at, $zone) !== $paidOn) {
                $found[] = ['payment' => (string) $entry->payment_uuid, 'order' => (string) $entry->order_local_id, 'environment' => (string) $entry->environment,
                    'ledger_row' => (int) $entry->ledger_row_id, 'amount' => self::amount($entry), 'method' => (string) $entry->method_code, 'paid_on' => $paidOn,
                    'counted_on' => SiteDay::of($at, $zone), 'occurred_at' => Timestamp::format($at), 'zone' => $zone,
                    'zone_from' => ($entry->day_zone_from ?? null) === null ? null : (string) $entry->day_zone_from,
                    'event' => $capture->event_id === null ? null : (string) $capture->event_id];
            }

            if (count($found) === $limit) {
                break;
            }
        }

        return ['rows' => $found, 'next' => $last !== null && $told($last)->exists() ? $last : null];
    }

    /** The manager's actor id written by the receipt form. */
    public static function recordedBy(object $row): ?string
    {
        $by = OrderMapper::json($row->metadata ?? null)[self::RECORDED_BY] ?? null;

        return is_int($by) || (is_string($by) && ctype_digit($by)) ? 'manager:' . (int) $by : null;
    }

    /**
     * Methods to choose from when the money is said to be received: the shop's for this order, and the one guessed.
     *
     * @return list<string>
     */
    public function methodsOf(object $entry): array
    {
        $order = $this->adapter->orders()->whereKey((int) $entry->order_local_id)->first();
        $codes = $order !== null && $this->receipts !== null ? array_keys($this->receipts->methods($order)) : [];

        return array_values(array_unique(array_filter([...$codes, (string) $entry->method_code], static fn (string $c) => $c !== '')));
    }

    /**
     * A person's decision on an open review; $revision is the one shown.
     *
     * @param array<string, string|bool> $inputs for self::RECEIVED: `method`, `paid_on` (YYYY-MM-DD), `transaction_ref`
     * @return string the new state
     * @throws ReviewException
     */
    public function decide(int $id, int $revision, string $action, string $actor, string $reason, array $inputs = []): string
    {
        $refused = null;
        $state = DB::transaction(function () use ($id, $revision, $action, $actor, $reason, $inputs, &$refused): ?string {
            $entry = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();

            if ($entry === null || $entry->code === null || (int) $entry->revision !== $revision) {
                throw new ReviewException('This review is not open any more or changed since it was shown; read it again.');
            }

            $refund = $entry->kind === self::REFUND;

            if (!in_array($action, $refund ? [self::HANDLED] : [self::RECEIVED, self::NO_MONEY], true)) {
                throw new ReviewException("The review does not offer {$action}.");
            }

            $closed = ['code' => null, 'revision' => (int) $entry->revision + 1, 'decision' => $action, 'decided_by' => substr($actor, 0, 64),
                'reason' => trim($reason) === '' ? null : $reason, 'decided_at' => Carbon::now(), 'updated_at' => Carbon::now()];
            $row = DB::table('s_order_payments')->where('id', (int) $entry->ledger_row_id)->first();

            // Records nothing: the refund stays out of Finance for good.
            if ($refund) {
                $gone = $row === null || !in_array($row->status, ShopPayments::REFUNDED, true) || (string) $row->order_id !== (string) $entry->order_local_id;
                DB::table(self::TABLE)->where('id', $id)->update(['state' => $gone ? self::WITHDRAWN : self::DECLINED] + $closed);
                $refused = $gone ? 'The shop does not show this refund any more; nothing was recorded.' : null;

                return $gone ? null : self::DECLINED;
            }

            // Marked unpaid again or removed meanwhile: nothing is left to decide.
            if ($row === null || $row->status !== 'captured' || (string) $row->order_id !== (string) $entry->order_local_id) {
                DB::table(self::TABLE)->where('id', $id)->update(['state' => self::WITHDRAWN] + $closed);
                $refused = 'The shop does not show this payment any more; nothing was recorded.';

                return null;
            }

            if ($action === self::NO_MONEY) {
                DB::table(self::TABLE)->where('id', $id)->update(['state' => self::DECLINED] + $closed);

                return self::DECLINED;
            }

            $money = SCommerceLedger::money((string) $row->amount, strtoupper((string) $row->currency));

            // Changed in the shop since it was shown: the person decides on the new amount, never on the old one.
            if ($money->currency !== (string) $entry->currency || $money->amount_minor !== (int) $entry->amount_minor) {
                DB::table(self::TABLE)->where('id', $id)->update(['currency' => $money->currency, 'amount_minor' => $money->amount_minor,
                    'revision' => (int) $entry->revision + 1, 'updated_at' => Carbon::now()]);
                $refused = 'The shop changed the amount of this payment since the review was shown; nothing was recorded. Read it again.';

                return null;
            }

            $method = is_string($inputs['method'] ?? null) ? trim($inputs['method']) : '';
            $paidOn = is_string($inputs['paid_on'] ?? null) ? trim($inputs['paid_on']) : '';
            // The person tells the day now, so in the zone of the business as it is now, whatever it was when the review opened.
            $zone = BusinessZone::current()->zone;
            $ref = is_string($inputs['transaction_ref'] ?? null) ? trim($inputs['transaction_ref']) : '';

            if (!in_array($method, $this->methodsOf($entry), true)) {
                throw new ReviewException('Choose how it was paid.');
            }

            if (!self::validDate($paidOn, $zone)) {
                throw new ReviewException('Enter the day the money was received, not after today.');
            }

            if (!self::validRef($ref)) {
                throw new ReviewException('The reference is at most 191 characters, on one line.');
            }

            $order = $this->adapter->orders()->whereKey((int) $entry->order_local_id)->first() ?? throw new ReviewException('The order does not exist any more.');
            $environment = (string) $entry->environment;
            OrderMoneyLock::take($environment, OrderMapper::SOURCE, 'order', (string) $order->getKey());
            $counted = (int) DB::table('afina_payments')->where('environment', $environment)->where('commerce_source', OrderMapper::SOURCE)
                ->where('order_local_type', 'order')->where('order_local_id', (string) $order->getKey())->where('currency', $entry->currency)
                ->sum(DB::raw('captured_minor - refunded_minor'));
            $total = SCommerceLedger::money((string) $order->getAttribute('cost'), (string) $entry->currency)->amount_minor;

            // Paid meanwhile in aFina, such as a payment adopted from the accounting service: this would count it twice.
            if ($counted + (int) $entry->amount_minor > $total) {
                throw new ReviewException('aFina counts other money for this order since the review opened, and this would be more than it costs. Check the order\'s payments; if this is the same money, choose No money.');
            }
            // The shop wrote it in the website's zone of then, which the review kept.
            $capturedAt = $row->captured_at === null ? Carbon::now() : Carbon::parse($row->captured_at, EventTime::zoneOf($entry))->min(Carbon::now());
            $capture = $this->payments->capture(new InternalCapture(
                source: ShopPayments::SOURCE,
                reference: 'ledger:' . $row->id,
                money: $money,
                environment: (string) $entry->environment,
                ledgerKind: (string) $row->kind,
                commerceSource: OrderMapper::SOURCE,
                orderLocalId: (string) $order->getKey(),
                methodCode: $method,
                occurredAt: self::occurredAt($paidOn, $capturedAt, $zone),
                actorId: substr($actor, 0, 64),
                shopRecorded: true,
                dayZone: $zone,
            ));
            DB::table(self::TABLE)->where('id', $id)->update(['state' => self::CAPTURED, 'method_code' => $method, 'paid_on' => $paidOn,
                'transaction_ref' => $ref === '' ? null : $ref, 'payment_uuid' => $capture->paymentId] + $this->zone($zone) + $closed);

            // Refunds the shop recorded of it while it waited, with the capture or not at all: the scan may be past them.
            try {
                $this->counted === null || ($this->counted)((int) $entry->ledger_row_id);
            } catch (\Throwable $e) {
                throw new ReviewException('aFina could not record the refunds the shop recorded of this payment, so nothing was recorded. Try again.', 0, $e);
            }

            return self::CAPTURED;
        });

        return $refused === null ? (string) $state : throw new ReviewException($refused);
    }

    /** @return array<string, mixed> */
    private function base(object $row, Model $order, string $environment): array
    {
        $now = Carbon::now();

        return [
            'uuid' => (string) Str::uuid(),
            'commerce_source' => OrderMapper::SOURCE,
            'ledger_row_id' => (int) $row->id,
            'environment' => $environment,
            'order_local_id' => (string) $order->getKey(),
            'kind' => 'receipt',
            'currency' => strtoupper((string) $row->currency),
            'amount_minor' => SCommerceLedger::money((string) $row->amount, strtoupper((string) $row->currency))->amount_minor,
            'created_at' => $now,
            'updated_at' => $now,
        ] + $this->zone();
    }

    /** @return array<string, string> the zone a person told the day in, null for the website's; nothing before migration 2027_01_18_000001 ran */
    public function zone(?string $zone = null, string $from = EventTime::RECORDED): array
    {
        $this->zoned = $this->zoned || Schema::hasColumns(self::TABLE, ['day_zone', 'day_zone_from']);

        return $this->zoned ? EventTime::zone($zone, $from) : [];
    }

    private static function flagActor(object $row): ?string
    {
        $metadata = OrderMapper::json($row->metadata ?? null);
        $id = $metadata['admin_override']['manager_user_id'] ?? $metadata['manager_user_id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? 'manager:' . (int) $id : null;
    }

    /** What an entry is worth, for the review. */
    public static function amount(object $entry): string
    {
        return (new Money((int) $entry->amount_minor, (string) $entry->currency))->toDecimalString() . ' ' . $entry->currency;
    }
}
