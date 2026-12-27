<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\ChangePage;
use Elcreator\aFina\Commerce\ChangeQuery;
use Elcreator\aFina\Commerce\CustomerProviderInterface;
use Elcreator\aFina\Commerce\CustomerSnapshot;
use Elcreator\aFina\Commerce\IdentityConflictException;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderPage;
use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\ProductMatch;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Commerce\SkuQuery;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read side of the sCommerce adapter. Orders go through the model class (so soft deletes and the
 * site's connection apply); customers and products are read from their tables, which keeps the
 * adapter free of sCommerce and Evolution CMS user classes.
 */
final class SCommerceAdapter implements OrderQueryProviderInterface, CustomerProviderInterface, ProductProviderInterface
{
    /** Guests are found among this many newest guest orders. */
    private const GUEST_SCAN_LIMIT = 2000;

    /**
     * Payment statuses of an order not paid in full (sOrder::PAYMENT_STATUS_*): pending, awaiting confirmation,
     * partially paid, failed, cancelled, rejected, authorized, pending verification, expired.
     */
    public const OPEN_PAYMENT_STATUSES = [0, 1, 2, 4, 9, 10, 11, 12, 13];

    /** Order statuses that end an order (sOrder::ORDER_STATUS_*): deleted, cancelled, returned, failed. */
    public const CLOSED_ORDER_STATUSES = [0, 9, 12, 13];

    /** @param class-string<Model> $orderModel */
    public function __construct(
        private string $orderModel,
        private OrderMapper $mapper,
        private OrderIngest $ingest,
        /** @var null|callable(string): bool */
        private mixed $featureProbe = null,
    ) {
    }

    public function source(): string
    {
        return OrderMapper::SOURCE;
    }

    /** Negotiated source features, e.g. `line-identity`; false when the engine cannot tell. */
    public function supportsIntegration(string $key): bool
    {
        return $this->featureProbe !== null && ($this->featureProbe)($key);
    }

    public function get(string $localId): OrderSnapshot
    {
        $row = $this->row($localId) ?? throw new NotFoundException("sCommerce order {$localId} does not exist.");

        return $this->ingest->recorded([$this->mapper->snapshot($row)])[0];
    }

    public function list(OrderQuery $query): OrderPage
    {
        return $this->page($this->filtered($query), $query);
    }

    public function openOrders(OrderQuery $query): OrderPage
    {
        $orders = $this->filtered($query)->whereIn('payment_status', self::OPEN_PAYMENT_STATUSES)->whereNotIn('status', self::CLOSED_ORDER_STATUSES);

        if ($this->softDeletes()) {
            $orders->whereNull((new $this->orderModel())->getDeletedAtColumn());
        }

        return $this->page($orders, $query);
    }

    /** The keyset of OrderScanner, with the position kept in the cursor instead of a checkpoint. */
    public function changes(ChangeQuery $query): ChangePage
    {
        $at = $query->cursor === null ? ['u' => '1970-01-01 00:00:00', 'i' => 0] : self::decodeCursor($query->cursor, 'changes');
        $orders = $this->changedAfter($at['u'], $at['i']);
        $this->whereEnvironment($orders, $query->environment);
        $rows = $orders->limit($query->limit + 1)->get();
        $more = $rows->count() > $query->limit;
        $rows = $rows->take($query->limit);
        $last = $rows->last();

        if ($last !== null) {
            $at = ['u' => self::keysetTime($last->updated_at ?? $last->created_at), 'i' => (int) $last->getKey()];
        }

        return new ChangePage($this->snapshots($rows), self::encodeCursor(['k' => 'changes', 'u' => $at['u'], 'i' => $at['i']]), $more);
    }

    /** Orders after the position (updated_at, id), oldest change first; `updated_at` as the database stores it. */
    public function changedAfter(string $updatedAt, int $id): Builder
    {
        return $this->orders()
            ->where(static fn ($q) => $q->where('updated_at', '>', $updatedAt)->orWhere(static fn ($q) => $q->where('updated_at', $updatedAt)->where('id', '>', $id)))
            ->orderBy('updated_at')->orderBy('id');
    }

    /** A row time as the keyset compares it. */
    public static function keysetTime(mixed $time): string
    {
        return ($time instanceof \DateTimeInterface ? Carbon::instance(\DateTime::createFromInterface($time)) : Carbon::parse((string) $time))->format('Y-m-d H:i:s');
    }

    private function filtered(OrderQuery $query): Builder
    {
        $orders = $this->orders();
        $this->whereEnvironment($orders, $query->environment);

        // A day more on each side, as no zone is that far from UTC: page() leaves the orders of the period.
        foreach (['>=' => [$query->createdFrom, '-1 day'], '<' => [$query->createdBefore, '+1 day']] as $operator => [$time, $day]) {
            if ($time !== null) {
                $orders->where('created_at', $operator, $time->setTimezone(new \DateTimeZone('UTC'))->modify($day)->format('Y-m-d H:i:s'));
            }
        }

        if ($query->statuses !== []) {
            $orders->whereIn('status', $query->statuses);
        }

        if ($query->paymentStatuses !== []) {
            $orders->whereIn('payment_status', $query->paymentStatuses);
        }

        if ($query->ids !== []) {
            $orders->whereIn('id', array_map('intval', array_filter($query->ids, 'ctype_digit')) ?: [0]);
        }

        if ($query->cursor !== null) {
            $orders->where('id', '>', self::decodeCursor($query->cursor, 'list')['i']);
        }

        return $orders;
    }

    /**
     * A bound of a period as orders store their time, in the website's zone. The hour the clocks repeat in autumn reads the
     * same twice, so a bound in it takes in the whole hour: an order may be given for both periods, but never for none.
     */
    private static function localBound(\DateTimeInterface $time, bool $end): string
    {
        $zone = date_default_timezone_get();
        $local = Carbon::instance($time)->setTimezone($zone);
        $moments = EventTime::moments($local->format('Y-m-d H:i:s'), $zone);

        if (count($moments) > 1 && $local->getTimestamp() === $moments[$end ? 1 : 0]->getTimestamp()) {
            $repeated = $moments[1]->getTimestamp() - $moments[0]->getTimestamp();
            $transitions = (new \DateTimeZone($zone))->getTransitions($moments[0]->getTimestamp(), $moments[1]->getTimestamp()) ?: [];
            // The clocks go back at this moment: to the start of the hour, from its end.
            $back = Carbon::createFromTimestamp(end($transitions)['ts'] ?? $time->getTimestamp(), $zone)->format('Y-m-d H:i:s');

            return $end ? Carbon::parse($back, 'UTC')->addSeconds($repeated)->format('Y-m-d H:i:s') : $back;
        }

        return $local->format('Y-m-d H:i:s');
    }

    private function page(Builder $orders, OrderQuery $query): OrderPage
    {
        $inPeriod = self::period($query);
        $found = [];
        $after = null;

        do {
            $rows = self::attributes((clone $orders)->when($after !== null, static fn ($q) => $q->where('id', '>', $after))
                ->orderBy('id')->limit($query->limit + 1)->get());
            $drafts = $this->mapper->snapshots($rows);

            foreach ($this->ingest->recorded($drafts) as $i => $order) {
                if ($inPeriod === null || $inPeriod((string) $rows[$i]['created_at'], $drafts[$i]->createdAt, $order->createdAt)) {
                    $found[] = $order;
                }
            }

            $after = $rows === [] ? null : (int) end($rows)['id'];
        } while (count($found) <= $query->limit && count($rows) > $query->limit);

        $items = array_slice($found, 0, $query->limit);

        return new OrderPage($items, count($found) > $query->limit ? self::encodeCursor(['k' => 'list', 'i' => (int) end($items)->localId]) : null);
    }

    /**
     * Whether an order is in the period of the query: one recorded before the website's zone changed by the creation time it
     * keeps, any other by the local time of the shop. Null without a period.
     *
     * @return null|\Closure(string, string, string): bool the shop's local time, the creation time it reads as now, the one the snapshot tells
     */
    private static function period(OrderQuery $query): ?\Closure
    {
        [$from, $before] = [$query->createdFrom, $query->createdBefore];

        if ($from === null && $before === null) {
            return null;
        }

        $localFrom = $from === null ? null : self::localBound($from, false);
        $localBefore = $before === null ? null : self::localBound($before, true);

        return static function (string $local, string $read, string $told) use ($from, $before, $localFrom, $localBefore): bool {
            $shop = new \DateTimeImmutable($local, new \DateTimeZone('UTC'));
            $kept = $told === $read ? null : Timestamp::parse($told);

            if ($kept !== null && !self::editedByDays($shop, $kept, Timestamp::parse($read))) {
                return ($from === null || $kept >= $from) && ($before === null || $kept < $before);
            }

            $local = $shop->format('Y-m-d H:i:s');

            return ($localFrom === null || $local >= $localFrom) && ($localBefore === null || $local < $localBefore);
        };
    }

    /**
     * Whether the shop's creation time was edited by a day or more, not only read in another zone: it is about a day away in
     * the present zone (23 hours when the clocks change between), or no zone on Earth (UTC-12 to UTC+14) explains the distance.
     */
    private static function editedByDays(\DateTimeImmutable $shop, \DateTimeImmutable $kept, ?\DateTimeImmutable $read): bool
    {
        $offset = $shop->getTimestamp() - $kept->getTimestamp();

        return $offset < -12 * 3600 || $offset > 14 * 3600 || ($read !== null && abs($read->getTimestamp() - $kept->getTimestamp()) >= 23 * 3600);
    }

    /** As OrderMapper reads it: no `meta.integration.environment` or `live` is live, anything else is test. */
    private function whereEnvironment(Builder $orders, ?string $environment): void
    {
        if ($environment === null) {
            return;
        }

        $path = 'meta->integration->environment';

        if ($environment === 'live') {
            $orders->where(static fn ($q) => $q->whereNull('meta')->orWhereNull($path)->orWhere($path, 'live'));
        } else {
            $orders->whereNotNull($path)->where($path, '!=', 'live');
        }
    }

    /** @return list<OrderSnapshot> as OrderIngest::recorded() gives them */
    private function snapshots(Collection $rows): array
    {
        return $this->ingest->recorded($this->mapper->snapshots(self::attributes($rows)));
    }

    /** @return list<array<string, mixed>> */
    private static function attributes(Collection $rows): array
    {
        return array_values(array_map(static fn (Model $order) => $order->getAttributes(), $rows->all()));
    }

    private function softDeletes(): bool
    {
        return in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($this->orderModel), true);
    }

    /** @param array<string, string|int> $data */
    private static function encodeCursor(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{u: string, i: int} */
    private static function decodeCursor(string $cursor, string $kind): array
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        $valid = is_array($data) && ($data['k'] ?? null) === $kind && is_int($data['i'] ?? null) && $data['i'] >= 0
            && ($kind !== 'changes' || (is_string($data['u'] ?? null) && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $data['u']) === 1));

        if (!$valid) {
            throw new \InvalidArgumentException("Not a sCommerce {$kind} cursor.");
        }

        return ['u' => (string) ($data['u'] ?? ''), 'i' => $data['i']];
    }

    /** @return array<string, mixed>|null raw attributes, soft-deleted included */
    public function row(string $localId): ?array
    {
        if (!ctype_digit($localId)) {
            return null;
        }

        $order = $this->orders()->whereKey((int) $localId)->first();

        return $order?->getAttributes();
    }

    public function orders(): \Illuminate\Database\Eloquent\Builder
    {
        $query = (new $this->orderModel())->newQuery();

        return $this->softDeletes() ? $query->withTrashed() : $query;
    }

    /** EVO 3.x tables `users` / `user_attributes` (renamed from web_users); the query builder applies the prefix. */
    public function getCustomer(string $localId): CustomerSnapshot
    {
        $user = ctype_digit($localId) && Schema::hasTable('users')
            ? DB::table('users')->where('id', (int) $localId)->first()
            : null;

        if ($user === null) {
            throw new NotFoundException("sCommerce customer {$localId} does not exist.");
        }

        $attributes = Schema::hasTable('user_attributes')
            ? DB::table('user_attributes')->where('internalKey', $user->id)->first()
            : null;

        return new CustomerSnapshot(OrderMapper::SOURCE, (string) $user->id, null,
            (string) ($attributes->fullname ?? $user->username ?? ''),
            (string) ($attributes->email ?? ''), (string) ($attributes->phone ?? ''));
    }

    public function getGuest(string $guestIdentity): CustomerSnapshot
    {
        $rows = $this->orders()->where('user_id', 0)->orderByDesc('id')->limit(self::GUEST_SCAN_LIMIT)->get();

        foreach ($rows as $order) {
            $snapshot = $this->mapper->snapshot($order->getAttributes());

            if ($snapshot->guestIdentity === $guestIdentity) {
                $c = $snapshot->contact;

                return new CustomerSnapshot(OrderMapper::SOURCE, null, $guestIdentity,
                    trim((string) ($c['name'] ?? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')))),
                    strtolower(trim((string) ($c['email'] ?? ''))), (string) ($c['phone'] ?? ''));
            }
        }

        throw new NotFoundException('No guest order carries this identity.');
    }

    public function resolveSku(SkuQuery $query): ProductMatch
    {
        $products = DB::table('s_products')->where('sku', $query->sku)->get(['id', 'sku']);

        // Collations may fold case; identity is exact.
        $products = $products->filter(static fn ($p) => $p->sku === $query->sku)->values();

        if ($products->count() > 1) {
            throw new IdentityConflictException("SKU {$query->sku} belongs to several sCommerce products.");
        }

        if ($products->count() === 1) {
            return new ProductMatch($query->sku, (string) $products[0]->id, ProductMatch::PRODUCT, $query->sku);
        }

        $variants = DB::table('s_product_modifications')->where('sku', $query->sku)->get(['product', 'sku'])
            ->filter(static fn ($m) => $m->sku === $query->sku)->values();

        if ($variants->count() > 1) {
            throw new IdentityConflictException("SKU {$query->sku} belongs to several sCommerce variants.");
        }

        if ($variants->count() === 0) {
            return new ProductMatch($query->sku);
        }

        $parent = DB::table('s_products')->where('id', $variants[0]->product)->value('sku');

        return new ProductMatch($query->sku, (string) $variants[0]->product, ProductMatch::VARIANT, $parent === null ? null : (string) $parent);
    }
}
