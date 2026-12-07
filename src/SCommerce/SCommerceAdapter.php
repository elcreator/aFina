<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Commerce\CustomerProviderInterface;
use Elcreator\aFina\Commerce\CustomerSnapshot;
use Elcreator\aFina\Commerce\IdentityConflictException;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\ProductMatch;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Commerce\SkuQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read side of the sCommerce adapter. Orders go through the model class (so soft deletes and the
 * site's connection apply); customers and products are read from their tables, which keeps the
 * adapter free of sCommerce and Evolution CMS user classes.
 */
final class SCommerceAdapter implements OrderProviderInterface, CustomerProviderInterface, ProductProviderInterface
{
    /** Guests are found among this many newest guest orders. */
    private const GUEST_SCAN_LIMIT = 2000;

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

        return in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($this->orderModel), true)
            ? $query->withTrashed()
            : $query;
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
