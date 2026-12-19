<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\Subject;

/**
 * The order whose documents one service issues: environment, shop, order type and id, the same parts a document's
 * order link has (DocumentLink::order()), so both name the same order.
 */
final readonly class OrderIdentity
{
    public function __construct(public string $environment, public string $source, public string $localId, public string $localType = 'order')
    {
        if (!in_array($environment, ['live', 'test'], true)) {
            throw new \InvalidArgumentException('The environment of an order is live or test.');
        }

        Subject::of(['source' => $source, 'entity_type' => $localType, 'entity_id' => $localId]);
    }

    public static function of(OrderSnapshot $order, string $localType = 'order'): self
    {
        return new self($order->environment, $order->source, $order->localId, $localType);
    }

    /** The subject of the order's own events. */
    public function subject(): Subject
    {
        return Subject::of(['source' => $this->source, 'entity_type' => $this->localType, 'entity_id' => $this->localId]);
    }

    /** The subject deliveries wait on until it is decided who issues for this order. */
    public function issuerSubject(): Subject
    {
        $id = implode(':', [$this->environment, $this->source, $this->localType, $this->localId]);

        return Subject::of(['source' => 'afina', 'entity_type' => 'document_issuer', 'entity_id' => strlen($id) <= 191 ? $id : hash('sha256', $id)]);
    }

    /** @return array{environment: string, source: string, local_type: string, local_id: string} the unique key of afina_document_issuers */
    public function toArray(): array
    {
        return ['environment' => $this->environment, 'source' => $this->source, 'local_type' => $this->localType, 'local_id' => $this->localId];
    }
}
