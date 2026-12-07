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

    private ?bool $hasMeta = null;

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
        $draft = $this->mapper->snapshot($row);

        return $draft->withRevision($this->ingest->revision($draft->environment, $draft->localId));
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

        foreach (['>=' => $query->createdFrom, '<' => $query->createdBefore] as $operator => $time) {
            if ($time !== null) {
                // Stored in the site's time zone, as the mapper reads it.
                $orders->where('created_at', $operator, Carbon::instance($time)->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s'));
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

    private function page(Builder $orders, OrderQuery $query): OrderPage
    {
        $rows = $orders->orderBy('id')->limit($query->limit + 1)->get();
        $more = $rows->count() > $query->limit;
        $rows = $rows->take($query->limit);

        return new OrderPage($this->snapshots($rows), $more ? self::encodeCursor(['k' => 'list', 'i' => (int) $rows->last()->getKey()]) : null);
    }

    /** As OrderMapper reads it: no `meta.integration.environment` or `live` is live, anything else is test. */
    private function whereEnvironment(Builder $orders, ?string $environment): void
    {
        if ($environment === null) {
            return;
        }

        if (!$this->hasMeta()) {
            // sCommerce before 1.5 has no `meta`: every order is live.
            if ($environment === 'test') {
                $orders->whereRaw('1 = 0');
            }

            return;
        }

        $path = 'meta->integration->environment';

        if ($environment === 'live') {
            $orders->where(static fn ($q) => $q->whereNull('meta')->orWhereNull($path)->orWhere($path, 'live'));
        } else {
            $orders->whereNotNull($path)->where($path, '!=', 'live');
        }
    }

    /** @return list<OrderSnapshot> with their stored revisions, read in one query */
    private function snapshots(Collection $rows): array
    {
        $rows = array_values(array_map(static fn (Model $order) => $order->getAttributes(), $rows->all()));
        $revisions = $this->ingest->revisions(array_map(static fn (array $row) => (string) $row['id'], $rows));

        return array_map(function (array $row) use ($revisions): OrderSnapshot {
            $draft = $this->mapper->snapshot($row);

            return $draft->withRevision($revisions[$draft->environment . ':' . $draft->localId] ?? 0);
        }, $rows);
    }

    private function hasMeta(): bool
    {
        $model = new $this->orderModel();

        return $this->hasMeta ??= $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'meta');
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
