<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * A package that issues the invoices of shop orders. It registers one in {@see IssuerRegistry} and asks
 * {@see DocumentIssuers::claim()} before it issues, so an order gets its documents from one service only.
 *
 * Every method answers from local data (connections, settings, the package's own tables): no request to the service,
 * no write. A method that throws leaves the order undecided (ISSUER_CHECK_FAILED) until it answers.
 */
interface DocumentIssuer
{
    /** The provider id, the same as in the package's documents (DocumentChange) and connections, such as `fakturoid`. */
    public function provider(): string;

    /** The name shown to the operator: a translation key of the package or plain text. */
    public function label(): string;

    /**
     * Whether the environment has a connection that issues documents, by itself or only by hand. A service that is
     * down, a connection that is paused, failing, out of quota or waits for a new login is still true: its orders wait
     * for it. Only no connection, a disabled one or one set not to issue is false.
     */
    public function issuesIn(string $environment): bool;

    /**
     * Whether the service can issue for this order, and whether it has to by law. Asked of every service that issues in
     * the environment while the order has no owner and no document, before the rules and also when there are none.
     */
    public function accepts(OrderSnapshot $order): IssuerAnswer;

    /**
     * What the package already has for the order, in any connection, also a disabled one: a document that is not
     * cancelled, including one it never recorded in the document register, or a creation that was started and is not
     * finished for certain (a lost answer, an operation still running). Null when there is neither.
     */
    public function holds(OrderIdentity $order): ?IssuerHolding;
}
