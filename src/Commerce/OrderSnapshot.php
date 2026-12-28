<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;

/** Immutable view of an order as the source holds it. Statuses are the source's own codes. */
final readonly class OrderSnapshot
{
    /** Keys added in K40; see priorFingerprints(). */
    public const K40_KEYS = ['customer', 'billing_address', 'delivery_required', 'payment_schedule', 'meta', 'lang', 'domain'];

    /** Keys added in K45; see priorFingerprints(). */
    public const K45_KEYS = ['payment_method'];

    /** Keys added in K51; see priorFingerprints(). */
    public const K51_KEYS = ['shipping_method'];

    /**
     * @param list<OrderLine> $lines
     * @param array<string, mixed> $contact scalar fields only
     * @param array<string, mixed> $shipping scalar fields only
     * @param string|null $reference the shop's business order number, e.g. DEMO-1001
     * @param OrderTotals|null $totals totals the source stored; null when it stored none
     * @param OrderCustomer|null $customer the buyer, personal data
     * @param PostalAddress|null $billingAddress personal data
     * @param bool|null $deliveryRequired whether anything is shipped; null when the source cannot tell
     * @param list<PaymentInstallment>|null $paymentSchedule null when the order is paid in one payment
     * @param array<string, mixed>|null $meta allowlisted, non-personal keys of the source's order metadata
     * @param string|null $lang the source's language code of the order
     * @param string|null $domain the source's site or domain key of the order
     * @param PaymentMethod|null $paymentMethod the method the buyer chose; null when the source stored none
     * @param ShippingMethod|null $shippingMethod the delivery method as a structured value; `shipping` stays the source's free fields. A derived
     *        one (ShippingMethod::$derived) is in toArray()'s `electronic_delivery`, not in its `shipping_method`
     * @param bool $createdAtKnown false when the source has no creation time and $createdAt is only when it was read; not in toArray()
     */
    public function __construct(
        public string $source,
        public string $localId,
        public ?string $publicUuid,
        public int $revision,
        public string $environment,
        public ?string $customerId,
        public ?string $guestIdentity,
        public array $contact,
        public array $shipping,
        public int $status,
        public int $paymentStatus,
        public string $createdAt,
        public string $updatedAt,
        public string $currency,
        public Money $total,
        public array $lines,
        public bool $deleted,
        public ?string $reference = null,
        public ?OrderTotals $totals = null,
        public ?OrderCustomer $customer = null,
        public ?PostalAddress $billingAddress = null,
        public ?bool $deliveryRequired = null,
        public ?array $paymentSchedule = null,
        public ?array $meta = null,
        public ?string $lang = null,
        public ?string $domain = null,
        public ?PaymentMethod $paymentMethod = null,
        public ?ShippingMethod $shippingMethod = null,
        public bool $createdAtKnown = true,
    ) {
        if ($paymentSchedule !== null && (!array_is_list($paymentSchedule)
            || array_filter($paymentSchedule, static fn ($item) => !$item instanceof PaymentInstallment) !== [])) {
            throw new \InvalidArgumentException('A payment schedule is a list of PaymentInstallment.');
        }
    }

    public function withRevision(int $revision): self
    {
        return new self($this->source, $this->localId, $this->publicUuid, $revision, $this->environment, $this->customerId,
            $this->guestIdentity, $this->contact, $this->shipping, $this->status, $this->paymentStatus, $this->createdAt,
            $this->updatedAt, $this->currency, $this->total, $this->lines, $this->deleted, $this->reference, $this->totals,
            $this->customer, $this->billingAddress, $this->deliveryRequired, $this->paymentSchedule, $this->meta, $this->lang,
            $this->domain, $this->paymentMethod, $this->shippingMethod, $this->createdAtKnown);
    }

    /** The same order with the creation time (Events\Timestamp) it was first recorded with. */
    public function withCreatedAt(string $createdAt): self
    {
        return new self(...['createdAt' => $createdAt] + get_object_vars($this));
    }

    /**
     * The delivery country of the electronic lines: the payer's, whatever address the rest is shipped to. Null when
     * no line is electronic or the order has no such country.
     */
    public function electronicCountry(): ?string
    {
        return $this->electronicDelivery() === null ? null : $this->billingAddress?->country;
    }

    /** Whether the order is known to ship nothing. It can get a shipped line after the checkout stored that it needs no delivery. */
    public function shipsNothing(): bool
    {
        return $this->deliveryRequired === false
            && array_filter($this->lines, static fn (OrderLine $line) => $line->requiresShipping) === [];
    }

    /**
     * Where the order goes: the country of the shipping address, or the payer's when nothing is shipped, whatever
     * address such an order still carries. The electronic lines of an order that also ships have electronicCountry().
     */
    public function deliveryCountry(): ?string
    {
        if (!$this->shipsNothing()) {
            $country = $this->shipping['country'] ?? null;

            return is_string($country) ? Countries::code($country) : null;
        }

        $payer = $this->billingAddress;

        return $payer === null ? null : Countries::code($payer->country ?? $payer->countryText);
    }

    /**
     * `lines` and `shipping_method` hold what the order stores. `electronic_delivery`, present only when something is
     * delivered electronically, also holds what aFina worked out for orders that store nothing about it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'local_id' => $this->localId,
            'public_uuid' => $this->publicUuid,
            'revision' => $this->revision,
            'environment' => $this->environment,
            'customer_id' => $this->customerId,
            'guest_identity' => $this->guestIdentity,
            'contact' => $this->contact === [] ? new \stdClass() : $this->contact,
            'shipping' => $this->shipping === [] ? new \stdClass() : $this->shipping,
            'status' => $this->status,
            'payment_status' => $this->paymentStatus,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'currency' => $this->currency,
            'total' => $this->total->toArray(),
            'lines' => array_map(static fn (OrderLine $line) => $line->toArray(), $this->lines),
            'deleted' => $this->deleted,
            'reference' => $this->reference,
            'totals' => $this->totals?->toArray(),
            'customer' => $this->customer?->toArray(),
            'billing_address' => $this->billingAddress?->toArray(),
            'delivery_required' => $this->deliveryRequired,
            'payment_schedule' => $this->paymentSchedule === null ? null
                : array_map(static fn (PaymentInstallment $item) => $item->toArray(), $this->paymentSchedule),
            'meta' => $this->meta,
            'lang' => $this->lang,
            'domain' => $this->domain,
            'payment_method' => $this->paymentMethod?->toArray(),
            'shipping_method' => $this->storedShippingMethod()?->toArray(),
        ] + (($electronic = $this->electronicDelivery()) === null ? [] : ['electronic_delivery' => $electronic]);
    }

    /** @return array<string, mixed> toArray() without what was worked out about the payer's country */
    private function stored(): array
    {
        $data = $this->toArray();

        if ($this->billingAddress?->countryResolved === true) {
            $data['billing_address']['country'] = PostalAddress::codeIn($this->billingAddress->countryText);
        }

        return $data;
    }

    private function storedShippingMethod(): ?ShippingMethod
    {
        return $this->shippingMethod?->derived === true ? null : $this->shippingMethod;
    }

    /** @return array{method: array{code: string, name: ?string}|null, country: ?string, lines: list<array{line_key: string, reason: string}>}|null `method` is null when something else is shipped */
    private function electronicDelivery(): ?array
    {
        $lines = [];

        foreach ($this->lines as $line) {
            if ($line->electronicReason !== null) {
                $lines[] = ['line_key' => $line->lineKey, 'reason' => $line->electronicReason];
            }
        }

        $method = $this->shippingMethod?->code === ShippingMethod::ELECTRONIC && $this->deliveryRequired !== true
            ? ['code' => $this->shippingMethod->code, 'name' => $this->shippingMethod->name] : null;

        return $lines === [] && $method === null ? null : ['method' => $method, 'country' => $this->billingAddress?->country, 'lines' => $lines];
    }

    /**
     * Content identity: ignores the revision and the touch time, so a no-op save is not a change, and
     * `electronic_delivery`, whose derived part follows settings, translations and the catalogue, not the order.
     * A country worked out from its stored text counts as stored, so recognising more of them publishes nothing.
     */
    public function fingerprint(): string
    {
        $data = $this->stored();
        unset($data['revision'], $data['updated_at'], $data['electronic_delivery']);

        return Jcs::hash($data);
    }

    /**
     * Fingerprints earlier versions stored for this content: before K40 (without the K40 keys), before K22,
     * before K45 (without `payment_method`), then before K44 (a customer without `company_id` and `tax_id`).
     * OrderIngest matches them once to move a stored order to fingerprint() without a revision or an event, so a
     * deploy that adds fields publishes nothing for unchanged orders. The one before K44 only while both ids are
     * null: ids an order already held are news for consumers and come as OrderUpdated.
     *
     * For an order with a payment method only the version before K51: no older one had the method, and consumers
     * act on it (a proforma for a bank transfer), so an order stored before K45 gets it once as OrderUpdated on its
     * next ingest. Unchanged orders are not ingested again, so the deploy itself still publishes nothing.
     *
     * K51 added line `gtin`, `totals.discount_net` and `shipping_method`: every earlier fingerprint is computed
     * without them. They are offered only while the snapshot carries none of them: an order whose source fills
     * any of them gets one OrderUpdated after the upgrade (like `payment_method` in K45), so a first change to
     * only a new field is never taken for "unchanged". The tax component and service period keys came later and are in the snapshot
     * only when filled: without them the fingerprint did not change, with them the same rule applies.
     *
     * @return list<string>
     */
    public function priorFingerprints(): array
    {
        return $this->hasK51Fields() || $this->hasComponentKeys() ? [] : $this->olderFingerprints();
    }

    /**
     * Every fingerprint of an earlier version for this content, whether or not the snapshot carries K51 fields.
     * Not for ingest: it exists to pin the stored formats.
     *
     * @return list<string>
     */
    public function olderFingerprints(): array
    {
        $beforeK51 = Jcs::hash($this->withoutKeys([], []));

        // Versions before K45 had no payment_method: an order with one matches only the version just before K51.
        if ($this->paymentMethod !== null) {
            return [$beforeK51];
        }

        $prior = [Jcs::hash($this->withoutKeys([...self::K40_KEYS, ...self::K45_KEYS], OrderLine::K40_KEYS)), $this->legacyFingerprint(),
            Jcs::hash($this->withoutKeys(self::K45_KEYS, []))];

        if ($this->customer !== null && $this->customer->companyId === null && $this->customer->taxId === null) {
            $beforeK44 = $this->withoutKeys(self::K45_KEYS, []);
            $beforeK44['customer'] = array_diff_key($beforeK44['customer'], array_flip(OrderCustomer::K44_KEYS));
            $prior[] = Jcs::hash($beforeK44);
        }

        $prior[] = $beforeK51;

        return $prior;
    }

    private function hasK51Fields(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->gtin !== null) {
                return true;
            }
        }

        return $this->storedShippingMethod() !== null || $this->totals?->discountNet !== null;
    }

    private function hasComponentKeys(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->taxComponents !== null || $line->servicePeriods !== null) {
                return true;
            }
        }

        return array_intersect_key($this->totals?->toArray() ?? [], array_flip(OrderTotals::COMPONENT_KEYS)) !== [];
    }

    /** The fingerprint as stored before K22, without the reference, totals, line tax keys, the K40 and K45 keys. */
    public function legacyFingerprint(): string
    {
        return Jcs::hash($this->withoutKeys([...self::K40_KEYS, ...self::K45_KEYS, 'reference', 'totals'], [...OrderLine::K40_KEYS, ...OrderLine::TAX_KEYS]));
    }

    /**
     * @param list<string> $keys
     * @param list<string> $lineKeys
     * @return array<string, mixed>
     */
    private function withoutKeys(array $keys, array $lineKeys): array
    {
        // Every caller computes a fingerprint of a version before K51.
        $data = array_diff_key($this->stored(), array_flip(['revision', 'updated_at', 'electronic_delivery', ...self::K51_KEYS, ...$keys]));

        if (is_array($data['totals'] ?? null)) {
            $data['totals'] = array_diff_key($data['totals'], array_flip([...OrderTotals::K51_KEYS, ...OrderTotals::COMPONENT_KEYS]));

            // The mapper before K51 gave null totals when nothing but the new keys was set.
            if (array_filter($data['totals'], static fn ($v) => $v !== null) === []) {
                $data['totals'] = null;
            }
        }

        $data['lines'] = array_map(static fn (array $line) => array_diff_key($line, array_flip([...OrderLine::K51_KEYS, ...OrderLine::COMPONENT_KEYS, ...$lineKeys])), $data['lines']);

        return $data;
    }
}
