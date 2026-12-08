<?php

namespace Elcreator\aFina\Finance\Subscriptions;

/** What SubscriptionInvoices::allocate() did with a subscription invoice. */
final readonly class InvoiceAllocation
{
    /** The paid invoice is now allocated to the order; its PaymentCaptured is published. */
    public const APPLIED = 'applied';
    /** The invoice is not paid yet: the order is kept, and its capture publishes PaymentCaptured on arrival. */
    public const RESERVED = 'reserved';
    /** The invoice was already allocated to this order: nothing changed. */
    public const DUPLICATE = 'duplicate';

    /**
     * @param string|null $paymentId the aFina payment uuid of the paid invoice; null while it is not paid
     * @param list<string> $eventIds the PaymentCaptured events this call published
     */
    public function __construct(
        public string $status,
        public string $invoiceRef,
        public ?string $paymentId = null,
        public array $eventIds = [],
    ) {
    }
}
