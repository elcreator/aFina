<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Events\EventValidator;

/**
 * What a document belongs to: orders, payments (including advances and refunds) and other documents
 * (the one a credit note corrects or a document cancels). A document may have many; links are added,
 * never removed.
 */
final readonly class DocumentLink
{
    public const ORDER = 'order';
    public const PAYMENT = 'payment';
    public const DOCUMENT = 'document';

    /** Relations per type. */
    public const RELATIONS = [
        self::ORDER => ['order'],
        self::PAYMENT => ['payment', 'advance', 'refund'],
        self::DOCUMENT => ['corrects', 'cancels', 'replaces', 'advance'],
    ];

    /**
     * @param string $source the shop of an order, such as `scommerce`; '' for the other types
     * @param string $localType the order's type within that shop; '' for the other types
     * @param string $id the order id, the payment id (Finance payment uuid or the package's id) or the aFina document id
     */
    private function __construct(public string $type, public string $relation, public string $id, public string $source = '', public string $localType = '')
    {
        if (!in_array($relation, self::RELATIONS[$type] ?? [], true) || !EventValidator::boundedString($id, 1, 191)) {
            throw new \InvalidArgumentException("A {$type} link is one of " . implode(', ', self::RELATIONS[$type] ?? []) . ' with an id of 1 to 191 characters.');
        }

        if ($type === self::ORDER && (preg_match(DocumentChange::PROVIDER, $source) !== 1 || preg_match('/^(x_)?[a-z][a-z0-9_]{1,63}$/D', $localType) !== 1)) {
            throw new \InvalidArgumentException('An order link names the shop (a lowercase id such as scommerce) and the order type (such as order).');
        }
    }

    public static function order(string $commerceSource, string $orderLocalId, string $orderLocalType = 'order'): self
    {
        return new self(self::ORDER, 'order', $orderLocalId, $commerceSource, $orderLocalType);
    }

    /** @param string $relation payment, advance or refund */
    public static function payment(string $paymentId, string $relation = 'payment'): self
    {
        return new self(self::PAYMENT, $relation, $paymentId);
    }

    /** @param string $relation corrects, cancels, replaces, or advance (a final invoice that settles an advance invoice) */
    public static function document(string $documentId, string $relation): self
    {
        return new self(self::DOCUMENT, $relation, $documentId);
    }

    /** @internal for the kernel's storage */
    public static function fromRow(string $type, string $relation, string $id, string $source, string $localType): self
    {
        return new self($type, $relation, $id, $source, $localType);
    }

    public function key(): string
    {
        return implode("\n", [$this->type, $this->relation, $this->source, $this->localType, $this->id]);
    }
}
