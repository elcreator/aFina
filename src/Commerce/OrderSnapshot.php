<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;

/** Immutable view of an order as the source holds it. Statuses are the source's own codes. */
final readonly class OrderSnapshot
{
    /**
     * @param list<OrderLine> $lines
     * @param array<string, mixed> $contact scalar fields only
     * @param array<string, mixed> $shipping scalar fields only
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
    ) {
    }

    public function withRevision(int $revision): self
    {
        return new self($this->source, $this->localId, $this->publicUuid, $revision, $this->environment, $this->customerId,
            $this->guestIdentity, $this->contact, $this->shipping, $this->status, $this->paymentStatus, $this->createdAt,
            $this->updatedAt, $this->currency, $this->total, $this->lines, $this->deleted);
    }

    /** @return array<string, mixed> */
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
        ];
    }

    /** Content identity: ignores the revision and the touch time, so a no-op save is not a change. */
    public function fingerprint(): string
    {
        $data = $this->toArray();
        unset($data['revision'], $data['updated_at']);

        return Jcs::hash($data);
    }
}
