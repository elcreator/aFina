<?php

namespace Elcreator\aFina\Finance\External;

use Carbon\Carbon;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\TreatmentDecisions;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Elcreator\aFina\Support\RowTimes;

/**
 * Adopts money an accountant recorded in an accounting service once, and keeps what happens to it there after.
 *
 * - observe(): a package reports a payment, credit or write-off it read from the service. One that aFina exported
 *   there is its own and is never adopted back. One that fits exactly one order bound to the invoice it was applied
 *   to, in the same organization and currency, for exactly what is open, is adopted: a payment becomes one capture in
 *   Finance (InternalPayments, source = the package), a credit or write-off only counts here. Everything else waits
 *   for a person in the review source `external_money`: unmatched, ambiguous, partial, excess, an open amount nobody
 *   knows, or an export of aFina whose outcome is not known yet. Reported again, it is nothing, or a linked correction.
 * - withdraw(): the service reversed it or took it off the invoice. A credit or write-off stops counting. A payment
 *   stays in Finance and waits for a person; the position counts it as withdrawn. The person takes it out of Finance
 *   (an internal refund of the capture, once) or says the accountant settled it. Taken out, it counts for no order: on
 *   the invoice again, it is classified as new money.
 * - unbound(): the invoice is no longer the order's. A credit or write-off adopted through it is taken off the order, a
 *   payment waits for a person, and so does anything whose invoice is not known. Bound again (bound()), it counts again.
 * - The day works like the amount: another day of an adopted payment waits for a person and never moves the day Finance
 *   has; of anything else it is only recorded.
 * - position(): cash, pending payments, withdrawn cash, credit and write-off of an order, apart.
 *
 * Every change is an event linked to the one before it. Each call is one transaction under the lock of the order's money.
 */
final class ExternalMoneyLedger
{
    public const TABLE = 'afina_finance_external_money';
    public const EVENTS = 'afina_finance_external_money_events';

    public const REVIEW = 'review';
    public const ADOPTED = 'adopted';
    public const DECLINED = 'declined';
    public const OWN_EXPORT = 'own_export';
    /** Kind of the event of a withdrawn credit or write-off the service shows again while its invoice is unlinked. */
    private const PRESENT = 'present';
    public const REVERSED = 'reversed';
    public const DEALLOCATED = 'deallocated';

    public const UNMATCHED = 'EXTERNAL_MONEY_UNMATCHED';
    public const AMBIGUOUS = 'EXTERNAL_MONEY_AMBIGUOUS';
    public const PARTIAL = 'EXTERNAL_MONEY_PARTIAL';
    public const EXCESS = 'EXTERNAL_MONEY_EXCESS';
    public const OPEN_UNKNOWN = 'EXTERNAL_MONEY_OPEN_UNKNOWN';
    public const EXPORT_UNCLEAR = 'EXTERNAL_MONEY_EXPORT_UNCLEAR';
    public const CASH_CHANGED = 'EXTERNAL_MONEY_CASH_CHANGED';
    public const CASH_REVERSED = 'EXTERNAL_MONEY_CASH_REVERSED';
    public const CASH_DEALLOCATED = 'EXTERNAL_MONEY_CASH_DEALLOCATED';
    /**
     * An adopted payment shows another day now, the amount unchanged or settled. A package can tell from this constant
     * (`defined()`) that the ledger watches the day itself.
     */
    public const CASH_REDATED = 'EXTERNAL_MONEY_CASH_REDATED';
    /**
     * Money counted for an order whose invoice was unlinked from it since: a payment, or a credit or write-off whose invoice
     * is not known. unbound() opens it.
     */
    public const UNBOUND = 'EXTERNAL_MONEY_UNBOUND';
    /** The order has a payment a person recorded of this very amount, which the service may show as this one. */
    public const RECORDED = 'EXTERNAL_MONEY_RECORDED';

    /** Codes a person settles by choosing the order or declining the money. */
    public const SELECTION = [self::UNMATCHED, self::AMBIGUOUS, self::PARTIAL, self::EXCESS, self::OPEN_UNKNOWN, self::EXPORT_UNCLEAR, self::RECORDED];
    /** Codes of an adopted payment the service changed afterwards. */
    public const CASH = [self::CASH_CHANGED, self::CASH_REDATED, self::CASH_REVERSED, self::CASH_DEALLOCATED];

    /**
     * Where a stored time comes from (columns `occurred_from` and `reported_from`, and `occurred_from` of the events): the
     * service told it, or the service told only a day and the time stands for it in the movement's zone (SiteDay::at()). NULL is not known, as on
     * rows from before migration 2027_01_17_000003.
     */
    public const FROM_TIME = 'time';
    public const FROM_DAY = 'day';

    /** The time each day of a row was taken from. */
    private const DAY_TIMES = ['occurred' => 'occurred_at', 'reported' => 'reported_occurred_at', 'settled' => 'settled_occurred_at'];

    private const TAKES_OUT = [self::CASH_REVERSED, self::CASH_DEALLOCATED, self::UNBOUND];

    /** adoptExisting(): no Finance payment has this uuid. */
    public const EXISTING_UNKNOWN = 'EXTERNAL_MONEY_EXISTING_UNKNOWN';
    /** adoptExisting(): the payment is not a capture of the movement's source in its environment, currency and amount. */
    public const EXISTING_DIFFERS = 'EXTERNAL_MONEY_EXISTING_DIFFERS';
    /** adoptExisting(): the payment's order is no candidate of the organization and currency bound to the invoice. */
    public const EXISTING_ORDER = 'EXTERNAL_MONEY_EXISTING_ORDER';
    /** adoptExisting(): another movement stands for the payment already, or aFina exported it to the connection. */
    public const EXISTING_LINKED = 'EXTERNAL_MONEY_EXISTING_LINKED';
    /** adoptExisting(): the movement counts for another payment, a person declined it, or it is aFina's own or withdrawn. */
    public const EXISTING_TAKEN = 'EXTERNAL_MONEY_EXISTING_TAKEN';

    /** Count it for the chosen order. */
    public const ADOPT = 'adopt';
    /** It is the payment already recorded for the order: linked to it, no new money. */
    public const SAME = 'same';
    /** It does not count for the shop: a duplicate, aFina's own export, or not a payment of an order. */
    public const DECLINE = 'decline';
    /** The accountant settles the change of an adopted payment outside aFina; Finance stays as recorded. Of UNBOUND: the order keeps the money. */
    public const SETTLED = 'settled';
    /**
     * A reversed, deallocated or unbound adopted payment is refunded in Finance by what it still holds of it. An unbound
     * credit or write-off only stops counting for the order.
     */
    public const TAKE_OUT = 'take_out';
    /**
     * An adopted payment the service lowered is refunded in Finance down to what the service shows now, and still counts for
     * its order. Input `amount`: what the person confirmed, as amountText() writes difference(). For people only.
     */
    public const TAKE_DIFFERENCE = 'take_difference';

    public function __construct(
        private InternalPayments $payments,
        private ProviderRegistry $providers,
        private ExternalOrigins $origins,
        private ExternalReferenceRepository $references,
        private PaymentQueries $queries,
    ) {
    }

    /** @var list<\Closure(string): ?string> */
    private array $recognisers = [];

    /** Whether the movement rows have both counter columns (migration 2027_01_11_000001); only a yes is remembered. */
    private bool $counted = false;

    /** Whether the columns of the days exist (migration 2027_01_13_000001); only a yes is remembered. */
    private bool $dated = false;

    /** Whether the rows keep calendar days and their time zone (migration 2027_01_15_000001); only a yes is remembered. */
    private bool $zoned = false;

    /** Whether the rows and events tell where their times come from (migration 2027_01_17_000003); only a yes is remembered. */
    private bool $sourced = false;

    /** Whether the events name the refund of a take-out (migration 2027_02_07_000001); only a yes is remembered. */
    private bool $traced = false;

    /** Whether the columns of the bindings exist (migration 2027_01_14_000001); only a yes is remembered. */
    private bool $bindings = false;

    /** @var array{0: string, 1: ?string}|null the person and reason of the observe() call running, for its events */
    private ?array $reporter = null;

    /**
     * A package recognises a Finance payment (by its uuid) a person recorded, such as a receipt of the shop, and tells the
     * reference they entered: '' when they entered none, null when the payment is not such a one. A movement with the same
     * reference is that payment; one of the same amount only waits for a person.
     *
     * @param \Closure(string): ?string $reference
     */
    public function recognise(\Closure $reference): void
    {
        $this->recognisers[] = $reference;
    }

    /**
     * @param string|null $actor the person who reported it (the evidence basis), kept with every event the call writes;
     *        a new report of theirs is a `reported` event of its own. Null for a package reading the service.
     * @param string|null $reason why, as the person gave it; null when skipped
     *
     * @throws FinanceException
     */
    public function observe(ExternalMovement $movement, ?string $actor = null, ?string $reason = null): AdoptionResult
    {
        if ($movement->isCash() && !$this->providers->hasInternalSource($movement->source)) {
            throw new FinanceException("Internal payment source {$movement->source} is not registered.");
        }

        $this->reporter = $actor === null ? null : [substr($actor, 0, 64), $reason === null || trim($reason) === '' ? null : $reason];

        try {
            return $this->observed($movement);
        } finally {
            $this->reporter = null;
        }
    }

    private function observed(ExternalMovement $movement): AdoptionResult
    {
        return DB::transaction(function () use ($movement) {
            $key = $movement->identityKey();
            $this->lockOrders($key, array_map(static fn (AdoptionTarget $c) => $c->order, $movement->candidates));
            $row = $this->lock($key);

            if ($row === null) {
                $row = $this->insert($movement);

                if ($row !== null) {
                    if ($this->reporter !== null) {
                        $this->event($row, 'reported', $movement->money->amount_minor, 0, $movement->evidence);
                    }

                    return $this->classify($row, $movement);
                }

                // Another worker recorded it first: wait for it and go on as with a repeat.
                $row = DB::table(self::TABLE)->where('identity_key', $key)->lockForUpdate()->first();
            }

            if ($row->currency !== $movement->money->currency) {
                throw new FinanceException('An external movement keeps its currency; one in another currency is another movement.');
            }

            // Money that waits takes it in refresh(), after noting what its review showed.
            $row = $row->state === self::REVIEW ? $row : $this->firstDay($row, $movement);
            $same = (int) $row->amount_minor === $movement->money->amount_minor && !$this->redated($row, $movement);

            return match ((string) $row->state) {
                self::REVIEW => $this->classify($this->refresh($row, $movement), $movement),
                self::ADOPTED => $this->standing($row, $movement, $same),
                self::REVERSED, self::DEALLOCATED => $this->returned($row, $movement, $same),
                default => $same ? $this->result(AdoptionResult::UNCHANGED, $row) : $this->noted($row, $movement),
            };
        });
    }

    /**
     * Records a payment movement as adopted for a Finance payment the package captured itself before it reported money
     * here, so observe() never captures it again. The payment is a capture of the movement's source in its environment,
     * currency and amount, for one of its candidate orders bound to the invoice; it adds no money and no event of
     * Finance. A repeat is unchanged; a payment that does not fit is refused (AdoptionResult::REFUSED, the reason in
     * $code, one of the EXISTING_* codes) and nothing is written. An open review of the movement is closed by it.
     *
     * @throws FinanceException
     */
    public function adoptExisting(ExternalMovement $movement, string $paymentUuid): AdoptionResult
    {
        if (!$movement->isCash() || !$this->providers->hasInternalSource($movement->source)) {
            throw new FinanceException("Only a payment of a registered internal source adopts an existing Finance payment ({$movement->source}).");
        }

        return DB::transaction(function () use ($movement, $paymentUuid) {
            $key = $movement->identityKey();
            $seen = DB::table('afina_payments')->where('uuid', $paymentUuid)->first(['environment', 'commerce_source', 'order_local_type', 'order_local_id']);
            $orders = array_map(static fn (AdoptionTarget $c) => $c->order, $movement->candidates);

            if ($seen !== null && $seen->order_local_id !== null) {
                $orders[] = new OrderIdentity((string) $seen->environment, (string) $seen->commerce_source, (string) $seen->order_local_id, (string) $seen->order_local_type);
            }

            $this->lockOrders($key, $orders);
            $row = $this->lock($key);

            if ($row !== null && $row->currency !== $movement->money->currency) {
                throw new FinanceException('An external movement keeps its currency; one in another currency is another movement.');
            }

            // A repeat: later changes of the movement go through observe(), also after the invoice was detached.
            if ($row !== null && $row->state === self::ADOPTED && $row->payment_uuid === $paymentUuid) {
                return $this->result(AdoptionResult::UNCHANGED, $row);
            }

            // As observe() would close it; an adopted or decided movement is left as it is.
            if (($row === null || $row->state === self::REVIEW)
                && $this->origins->isOwnExport($movement->environment, $movement->connectionId, $movement->organization, $movement->kind, $movement->remoteId)) {
                return $this->ownExport($row ?? $this->insertOrLock($movement));
            }

            // Read again under the locks: after a wait, MySQL's snapshot would still show the payment as it was before.
            $payment = DB::table('afina_payments')->where('uuid', $paymentUuid)->sharedLock()->first();
            $refused = $this->existingRefusal($movement, $payment, $row);

            if ($row === null) {
                if ($refused !== null) {
                    return new AdoptionResult(AdoptionResult::REFUSED, '', '', $refused);
                }

                $row = $this->insertOrLock($movement);
                $refused = $this->existingRefusal($movement, $payment, $row);
            }

            if ($refused !== null) {
                return $this->result(AdoptionResult::REFUSED, $row, $refused);
            }

            if ($row->state === self::ADOPTED) {
                return $this->result(AdoptionResult::UNCHANGED, $row);
            }

            $row = $this->refresh($row, $movement);
            $order = new OrderIdentity((string) $payment->environment, (string) $payment->commerce_source, (string) $payment->order_local_id, (string) $payment->order_local_type);
            $money = new Money((int) $row->amount_minor, (string) $row->currency);
            $this->origins->adopted((string) $row->environment, (string) $row->connection_id, (string) $row->organization, $paymentUuid, (string) $row->kind, (string) $row->remote_id, $order, $money);
            $this->event($row, 'existing', $money->amount_minor, 0, $movement->evidence);
            $this->update($row, ['state' => self::ADOPTED, 'applied_minor' => $money->amount_minor, 'commerce_source' => $order->source,
                'order_local_type' => $order->localType, 'order_local_id' => $order->localId, 'payment_uuid' => $paymentUuid,
                'ledger_kind' => (string) $payment->ledger_kind] + $this->through($this->boundTarget($movement, $order)?->binding) + $this->closed());

            return $this->result(AdoptionResult::ADOPTED, $this->reload($row));
        });
    }

    /** Why the payment cannot stand for the movement (an EXISTING_* code); null when it can or does already. */
    private function existingRefusal(ExternalMovement $movement, ?object $payment, ?object $row): ?string
    {
        if ($payment === null) {
            return self::EXISTING_UNKNOWN;
        }

        if ($payment->provider !== $movement->source || $payment->connection_id !== '' || $payment->environment !== $movement->environment
            || $payment->currency !== $movement->money->currency || (int) $payment->captured_minor !== $movement->money->amount_minor) {
            return self::EXISTING_DIFFERS;
        }

        $fits = array_filter($movement->candidates, fn (AdoptionTarget $c) => $c->order->environment === $payment->environment
            && $c->order->source === $payment->commerce_source && $c->order->localType === $payment->order_local_type && $c->order->localId === $payment->order_local_id
            && $c->organization === $movement->organization && $c->currency === $movement->money->currency
            && $this->binds($c, $movement->connectionId, $movement->environment));

        if ($fits === []) {
            return self::EXISTING_ORDER;
        }

        // By the payment's order: a row that holds a payment counts for its order, and the order's index keeps the locking read narrow.
        $other = DB::table(self::TABLE)->where('environment', $payment->environment)->where('commerce_source', $payment->commerce_source)
            ->where('order_local_type', $payment->order_local_type)->where('order_local_id', $payment->order_local_id)->where('payment_uuid', $payment->uuid)
            ->when($row !== null, static fn ($q) => $q->where('id', '!=', $row->id))->sharedLock()->exists();

        if ($other || $this->origins->exportedTo($movement->connectionId, (string) $payment->uuid)) {
            return self::EXISTING_LINKED;
        }

        $mine = $row === null || $row->state === self::REVIEW || ($row->state === self::ADOPTED && $row->payment_uuid === $payment->uuid);

        return $mine ? null : self::EXISTING_TAKEN;
    }

    /**
     * What the ledger holds of a movement: its state, open review code, order and payment; null when it never saw it.
     * It reads only and takes no lock, so the answer may be stale by the time the caller acts on it.
     */
    public function find(string $environment, string $connectionId, string $organization, string $kind, string $remoteId, string $allocationId = ''): ?MovementState
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable(self::TABLE)) {
            return null;
        }

        $row = DB::table(self::TABLE)->where('identity_key', ExternalMovement::keyOf($environment, $connectionId, $organization, $kind, $remoteId, $allocationId))->first();

        if ($row === null) {
            return null;
        }

        $order = $row->order_local_id === null ? null
            : new OrderIdentity((string) $row->environment, (string) $row->commerce_source, (string) $row->order_local_id, (string) $row->order_local_type);

        // A withdrawn payment stays in Finance until a person takes it out; a credit or write-off is off its order at once.
        $counts = $order !== null && ($row->kind === ExternalMovement::PAYMENT || $row->state === self::ADOPTED);

        return new MovementState((string) $row->uuid, (string) $row->state, $row->code === null ? null : (string) $row->code, $order,
            $row->payment_uuid === null ? null : (string) $row->payment_uuid, $this->ledgerKindOf($row->payment_uuid), new Money((int) $row->amount_minor, (string) $row->currency),
            ($row->day_zone ?? null) === null ? null : (string) $row->day_zone, $counts ? $this->dayOf($row, 'occurred') : null, $this->shownDay($row),
            $this->takenOut($row), ($row->waiting_code ?? null) === null ? null : (string) $row->waiting_code);
    }

    /**
     * Whether a person took the movement out and it was not counted since. Every take-out has written its event since there
     * are any, so rows of any age can tell; null when the events cannot be read or a withdrawn row has none.
     */
    private function takenOut(object $row): ?bool
    {
        if ($row->order_local_id !== null || $row->payment_uuid !== null) {
            return false;
        }

        if (!DB::getSchemaBuilder()->hasTable(self::EVENTS)) {
            return null;
        }

        $events = static fn () => DB::table(self::EVENTS)->where('money_id', $row->id);
        $last = $events()->whereIn('kind', ['taken_out', 'adopted', 'matched', 'existing'])->orderByDesc('seq')->value('kind');

        return match (true) {
            $last !== null => $last === 'taken_out',
            in_array($row->state, [self::REVERSED, self::DEALLOCATED], true) && !$events()->exists() => null,
            default => false,
        };
    }

    /**
     * The service reversed the movement or took it off the invoice. Call it only on what the service said about this
     * movement (a deleted or voided record, an allocation removed), never on a timeout or a page that came back short.
     *
     * @param string $how self::REVERSED or self::DEALLOCATED
     */
    public function withdraw(string $environment, string $connectionId, string $organization, string $kind, string $remoteId, string $allocationId, string $how,
        ?string $evidence = null): AdoptionResult
    {
        if (!in_array($how, [self::REVERSED, self::DEALLOCATED], true) || ($evidence !== null && ($evidence === '' || strlen($evidence) > 191))) {
            throw new FinanceException('A movement is withdrawn as reversed or deallocated, with evidence of 1 to 191 bytes when given.');
        }

        return DB::transaction(function () use ($environment, $connectionId, $organization, $kind, $remoteId, $allocationId, $how, $evidence) {
            $key = ExternalMovement::keyOf($environment, $connectionId, $organization, $kind, $remoteId, $allocationId);
            $this->lockOrders($key, []);
            $row = $this->lock($key);

            if ($row === null) {
                return new AdoptionResult(AdoptionResult::UNKNOWN, '', '');
            }

            if ($row->state === $how) {
                // Off already with its invoice: kept as an event, or bound() would count what the service took off too.
                if ($this->offWithInvoice($row)) {
                    $this->event($row, $how, (int) $row->amount_minor, 0, $evidence);
                }

                return $this->result(AdoptionResult::UNCHANGED, $row);
            }

            $this->lockOrder($row);
            $cash = $row->kind === ExternalMovement::PAYMENT;
            $adopted = in_array($row->state, [self::ADOPTED, self::REVERSED, self::DEALLOCATED], true) && $row->order_local_id !== null;

            if (!$adopted) {
                // Never counted: nothing to take back, and an open choice is gone with it.
                $this->event($row, $how, (int) $row->amount_minor, 0, $evidence);
                $state = in_array($row->state, [self::DECLINED, self::OWN_EXPORT], true) ? (string) $row->state : $how;
                $this->update($row, ['state' => $state] + $this->closed());

                return $this->result(AdoptionResult::CHANGED, $this->reload($row));
            }

            if ($cash) {
                $this->event($row, $how, (int) $row->amount_minor, 0, $evidence);
                $this->update($row, ['state' => $how] + $this->opened($row, $how === self::REVERSED ? self::CASH_REVERSED : self::CASH_DEALLOCATED));

                return $this->result(AdoptionResult::REVIEW, $this->reload($row));
            }

            $this->event($row, $how, (int) $row->amount_minor, -(int) $row->applied_minor, $evidence);
            $this->update($row, ['state' => $how, 'applied_minor' => 0] + $this->closed());

            return $this->result(AdoptionResult::CHANGED, $this->reload($row));
        });
    }

    /** Whether unbound() and bound() can be called: the ledger keeps the invoice of each movement once migration 2027_01_14_000001 ran. */
    public function tracksBindings(): bool
    {
        return $this->bindings = $this->bindings
            || DB::getSchemaBuilder()->hasColumns(self::TABLE, ['bound_through', 'unbound_from', 'waiting_code']);
    }

    /**
     * The invoice is no longer the order's. Every movement adopted for the order through it is looked at once: a credit or
     * write-off is taken off the order, a payment stays in Finance and waits for a person (UNBOUND). One whose invoice is
     * not known may be of this invoice, so it waits for a person whatever its kind; one adopted while the order was not
     * bound is left alone. A movement the service withdrew before only remembers it, for its return.
     *
     * A repeat changes nothing, also after a person decided. While the invoice stays unlinked, observe() leaves it so;
     * once it is bound again, bound() or the next observe() of the movement closes the review or counts the credit again.
     *
     * Call it in the transaction of ExternalReferenceRepository::detach() and before it: observe() locks the order's money
     * and then reads the reference, so the other way round the two could deadlock.
     *
     * @param ExternalIdentity $invoice the binding that ends, as the AdoptionTarget named it; its role does not matter
     * @param string $reason why, such as the reason code of the detach (at most 64 characters); kept with the events
     *
     * @return list<AdoptionResult> one per movement: REVIEW, CHANGED, or UNCHANGED when it was done before
     *
     * @throws FinanceException
     */
    public function unbound(ExternalIdentity $invoice, OrderIdentity $order, string $reason): array
    {
        self::assertInvoiceOf($invoice, $order);

        if (trim($reason) === '' || mb_strlen($reason) > 64) {
            throw new FinanceException('An unlinked invoice needs a reason of at most 64 characters.');
        }

        if (!DB::getSchemaBuilder()->hasTable(self::TABLE)) {
            return [];
        }

        // Not a quiet nothing: the caller would detach the invoice and the money would stay on the order unseen.
        if (!$this->tracksBindings()) {
            throw new FinanceException('The external money ledger has no columns for unlinked invoices; run the aFina migrations first.');
        }

        return DB::transaction(fn () => array_map(fn (object $row) => $this->unbind($row, $invoice, $reason), $this->lockInvoice($invoice, $order)));
    }

    /**
     * The invoice is the order's again, the counterpart of unbound(). It does for each movement adopted for the order through
     * the invoice what its next unchanged observe() would do, for a package that does not report the money again:
     *
     * - the review of a payment (UNBOUND) closes, or the question that waited behind it opens;
     * - a credit or write-off unbound() took off counts again, with the amount the service showed last. As in observe(), what
     *   the order owes by now is not asked: the money was the order's before;
     * - money a person kept or took out stays as they decided, and what the service withdrew stays withdrawn
     *   unless a report showed it again since.
     *
     * A movement whose invoice is not known is left alone, with its review: only a report tells which invoice it is on. A
     * repeat changes nothing.
     *
     * Call it in the transaction of ExternalReferenceRepository::attach() and before it, as unbound() before detach():
     * observe() locks the order's money and then reads the reference, so the other way round the two could deadlock. It
     * therefore does not see the binding itself and trusts the caller; an attach() that throws has to roll it back.
     * unbound(), bound() and observe() of one order run one after the other under the lock of its money, which this keeps
     * until the caller commits, so the last of unbound() and bound() to commit wins here. The reference may differ: on MySQL
     * attach() can still see, in the snapshot of its transaction, a binding whose detach() this call waited for, and then
     * writes nothing. So read ExternalReferenceRepository::reverse($invoice, true) after attach(), in the transaction, and
     * roll back when it does not name the order: no later observe() would take the money off again.
     *
     * @param ExternalIdentity $invoice the binding that begins, as the AdoptionTarget names it; its role does not matter
     *
     * @return list<AdoptionResult> one per movement: ADOPTED, REVIEW when a question opened, or UNCHANGED
     *
     * @throws FinanceException
     */
    public function bound(ExternalIdentity $invoice, OrderIdentity $order): array
    {
        self::assertInvoiceOf($invoice, $order);

        if (!DB::getSchemaBuilder()->hasTable(self::TABLE)) {
            return [];
        }

        if (!$this->tracksBindings()) {
            throw new FinanceException('The external money ledger has no columns for unlinked invoices; run the aFina migrations first.');
        }

        return DB::transaction(fn () => array_map(fn (object $row) => $this->rebind($row, $invoice), $this->lockInvoice($invoice, $order)));
    }

    private static function assertInvoiceOf(ExternalIdentity $invoice, OrderIdentity $order): void
    {
        if ($invoice->externalId === '' || $invoice->environment !== $order->environment) {
            throw new FinanceException('An invoice names its id and the environment of its order.');
        }
    }

    /** @return list<object> the movements that count or counted for the order through the invoice, or through one not known; locked after the order's money */
    private function lockInvoice(ExternalIdentity $invoice, OrderIdentity $order): array
    {
        OrderMoneyLock::take($order->environment, $order->source, $order->localType, $order->localId);
        // A locking read, as in read(): the caller's snapshot (MySQL) may miss an adoption this call waited for.
        $rows = DB::table(self::TABLE)->where('environment', $order->environment)->where('commerce_source', $order->source)
            ->where('order_local_type', $order->localType)->where('order_local_id', $order->localId)
            ->where('connection_id', $invoice->connectionId)->orderBy('id')->lockForUpdate()->get();
        $through = self::binding($invoice);

        return $rows->filter(static fn (object $row) => $row->bound_through === null || $row->bound_through === $through)->values()->all();
    }

    private function rebind(object $row, ExternalIdentity $invoice): AdoptionResult
    {
        if ($row->bound_through !== null && $this->isUnbound($row)) {
            if ($row->state === self::ADOPTED) {
                return $this->standsAgain($row, $invoice);
            }

            if ($this->offWithInvoice($row)) {
                return $this->countsAgain($row, (int) $row->amount_minor, $this->through($invoice), false, $invoice->externalId);
            }
        }

        return $this->result(AdoptionResult::UNCHANGED, $row);
    }

    /** Whether only its unlinked invoice keeps this credit or write-off off its order: unbound() took it off, or the service did and shows it again. */
    private function offWithInvoice(object $row): bool
    {
        if ($row->state !== self::DEALLOCATED || $row->kind === ExternalMovement::PAYMENT || $row->order_local_id === null || !$this->isUnbound($row)) {
            return false;
        }

        // Back along the events by their ids, each with a lock: a snapshot (MySQL) may miss the last ones, and a locking
        // read of a range would take gap locks, see event().
        $id = $row->last_event_id ?? DB::table(self::EVENTS)->where('money_id', $row->id)->orderByDesc('seq')->lockForUpdate()->value('id');

        do {
            $event = $id === null ? null : DB::table(self::EVENTS)->where('id', $id)->sharedLock()->first(['kind', 'applied_delta_minor', 'follows_id']);
            $id = $event?->follows_id;
        } while ($event !== null && in_array($event->kind, ['corrected', 'redated', 'reported'], true));

        return $event !== null && ($event->kind === self::PRESENT || ($event->kind === 'unbound' && (int) $event->applied_delta_minor < 0));
    }

    private function unbind(object $row, ExternalIdentity $invoice, string $reason): AdoptionResult
    {
        $known = $row->bound_through !== null;
        $from = $row->unbound_from === null ? [] : json_decode((string) $row->unbound_from, true);

        // With an unknown invoice, each one unlinked may be the one: a person is asked once about each.
        if ($from !== [] && ($known || in_array(self::named($invoice), array_map(static fn (array $entry) => array_slice($entry, 0, 3), $from), true))) {
            return $this->result(AdoptionResult::UNCHANGED, $row);
        }

        $off = $row->kind !== ExternalMovement::PAYMENT && $known;
        $this->event($row, 'unbound', (int) $row->amount_minor, $off ? -(int) $row->applied_minor : 0, $invoice->externalId, null, $reason);
        $values = ['unbound_from' => self::json([...$from, self::named($invoice)])];

        if ($row->state === self::ADOPTED && !$off) {
            $waiting = $row->code === self::UNBOUND ? $row->waiting_code : $row->code;
            $this->update($row, $values + ['waiting_code' => $waiting] + $this->opened($row, self::UNBOUND));

            return $this->result(AdoptionResult::REVIEW, $this->reload($row));
        }

        $this->update($row, $values + ($row->state === self::ADOPTED ? ['state' => self::DEALLOCATED, 'applied_minor' => 0] : []));

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
    }

    /**
     * Applies a person's decision on an open review. $revision is the one the person saw: a decision on an older one is
     * refused, and so is an adoption when the order's money changed since (the review is updated instead).
     * Once a decision is committed, SoftEvents::EXTERNAL_MONEY_DECIDED tells the package of the movement's source.
     *
     * @param array<string, string|bool> $inputs `target`: the key of the chosen order for self::ADOPT; `amount`: see self::TAKE_DIFFERENCE
     *
     * @throws ReviewException
     */
    public function decide(int $id, int $revision, string $action, string $actor, string $reason, array $inputs = []): AdoptionResult
    {
        $refused = null;
        $decide = function () use ($id, $revision, $action, $actor, $reason, $inputs, &$refused): ?AdoptionResult {
            $seen = DB::table(self::TABLE)->where('id', $id)->first();
            $this->lockOrders($seen === null ? null : (string) $seen->identity_key, $seen === null ? [] : array_map(static fn (AdoptionTarget $c) => $c->order, $this->candidates($seen)));
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();

            if ($row === null || $row->code === null || (int) $row->revision !== $revision) {
                throw new ReviewException('This review is not open any more or changed since it was shown; read it again.');
            }

            if (!in_array($action, $this->actionsFor($row, true), true)) {
                throw new ReviewException("The review does not offer {$action}.");
            }

            $reason = trim($reason) === '' ? null : $reason;

            if ($action === self::DECLINE) {
                $this->event($row, 'declined', (int) $row->amount_minor, 0, null, $actor, $reason);
                $this->update($row, ['state' => self::DECLINED] + $this->closed());

                return $this->result(AdoptionResult::DECLINED, $this->reload($row));
            }

            if ($action === self::SAME) {
                $target = $this->candidates($row)[0] ?? null;
                $recorded = $target === null ? [] : $this->recorded($row, $target);

                if ($recorded === []) {
                    $refused = 'The order has no payment of this amount to link any more; read the review again.';

                    return null;
                }

                // Equal recorded payments count the same, so the earliest stands for this movement.
                return $this->link($row, $target, $recorded[0], $actor, $reason, $this->chosenThrough($row, $target));
            }

            if ($action === self::TAKE_OUT) {
                return $this->takeOut($row, $actor, $reason);
            }

            if ($action === self::TAKE_DIFFERENCE) {
                $difference = $this->difference($row, true);

                // A refund in Finance does not raise the revision, so the confirmed amount is compared under the locks.
                if ($difference === null || ($inputs['amount'] ?? null) !== self::amountText($difference)) {
                    throw new ReviewException('Confirm the amount the review shows now; it is not the one given.');
                }

                return $this->takeDifference($row, $difference, $actor, $reason);
            }

            if ($action === self::SETTLED) {
                $this->event($row, 'settled', (int) $row->amount_minor, 0, null, $actor, $reason);
                // Both reviews name the two days; one of a withdrawn payment does not ask about them.
                $values = $this->dated() && in_array($row->code, [self::CASH_CHANGED, self::CASH_REDATED], true)
                    ? ['settled_occurred_at' => $this->shownAt($row)] + $this->kept('settled_on', $this->shownDay($row)) : [];
                $next = null;

                // Keeping the money decides only the invoice shown: not the next one, nor the change asked about before.
                if ($row->code === self::UNBOUND) {
                    $from = json_decode((string) $row->unbound_from, true);

                    if (($shown = self::pendingAt($from)) !== null) {
                        $from[$shown][] = 'kept';
                        $values['unbound_from'] = self::json($from);
                    }

                    if (self::pendingAt($from) !== null) {
                        $next = self::UNBOUND;
                        $values['waiting_code'] = $row->waiting_code;
                    } else {
                        $next = $row->waiting_code;
                    }
                }

                $this->update($row, $values + ($next === null ? $this->closed() : $this->opened($row, (string) $next)));

                return $this->result(AdoptionResult::CHANGED, $this->reload($row));
            }

            $target = null;

            foreach ($this->candidates($row) as $candidate) {
                $target = $candidate->key() === ($inputs['target'] ?? null) ? $candidate : $target;
            }

            if ($target === null) {
                throw new ReviewException('Choose one of the orders the review lists.');
            }

            if ($this->ownExport($row) !== null) {
                $refused = 'aFina exported this payment to the service itself; it is never adopted back.';

                return null;
            }

            $fit = $this->fit($row, $target, false);

            // The chosen order owes another amount than the review showed: show the new numbers once, take nothing.
            if ($this->openOf($row, $target) !== ($this->openShown($row)[$target->key()] ?? null) || ($fit !== null && $fit !== $row->code)) {
                $this->update($row, ['candidates' => $this->presented($row, json_decode((string) $row->candidates, true))] + $this->opened($row, $fit ?? (string) $row->code));
                $refused = 'The chosen order does not owe what the review showed; read it again.';

                return null;
            }

            return $this->adopt($row, $target, $actor, $reason, $this->chosenThrough($row, $target));
        };

        $decided = null;
        $result = DB::transaction(function () use ($decide, $id, $action, &$decided) {
            $result = $decide();
            $decided = $result === null ? null : $this->decided($id, $action, $result);

            return $result;
        });

        if ($result === null) {
            throw new ReviewException((string) $refused);
        }

        $this->announce((string) $decided['source'], $decided);

        return $result;
    }

    /**
     * What SoftEvents::EXTERNAL_MONEY_DECIDED says of a decision, read while its row is still locked.
     *
     * @return array<string, string|null>
     */
    private function decided(int $id, string $action, AdoptionResult $result): array
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        $text = static fn (mixed $value): ?string => $value === null ? null : (string) $value;

        return [
            'source' => (string) $row->source,
            'connection_id' => (string) $row->connection_id,
            'environment' => (string) $row->environment,
            'organization' => (string) $row->organization,
            'kind' => (string) $row->kind,
            'remote_id' => (string) $row->remote_id,
            'allocation_id' => (string) $row->allocation_id,
            'movement_id' => $result->movementId,
            'decision' => $action,
            'state' => $result->state,
            'commerce_source' => $text($row->commerce_source),
            'order_local_type' => $text($row->order_local_type),
            'order_local_id' => $text($row->order_local_id),
            'payment_id' => $result->paymentId,
            'ledger_kind' => $result->ledgerKind,
        ];
    }

    /** @param array<string, string|null> $decided */
    private function announce(string $source, array $decided): void
    {
        $fire = static fn () => SoftEvents::externalMoneyDecided($source, $decided);

        if (DB::transactionLevel() === 0) {
            $fire();

            return;
        }

        try {
            DB::afterCommit($fire);
        } catch (\RuntimeException) {
            // No transactions manager tells when the caller commits. The event is a hint: rather none than one of a
            // decision that may still be rolled back.
        }
    }

    /**
     * What counts against an order in one currency; $dueMinor is what it owes in total, null when unknown. It takes the
     * lock of the order's money until the caller's transaction ends (PaymentQueries::onItsWay()).
     */
    public function position(OrderIdentity $order, string $currency, ?int $dueMinor = null): MoneyPosition
    {
        return DB::transaction(fn () => $this->read($order, $currency, $dueMinor));
    }

    private function read(OrderIdentity $order, string $currency, ?int $dueMinor): MoneyPosition
    {
        $pending = $this->queries->onItsWay($order)->submittedMinor($currency);
        $cash = $discount = 0;

        if (DB::connection()->getSchemaBuilder()->hasTable('afina_payments')) {
            // Current rows, not the caller's snapshot (MySQL REPEATABLE READ): the ids noted under the lock, each read with a lock.
            $noted = OrderMoneyLock::take($order->environment, $order->source, $order->localType, $order->localId);
            $ids = DB::table('afina_payments')->where('environment', $order->environment)->where('commerce_source', $order->source)
                ->where('order_local_type', $order->localType)->where('order_local_id', $order->localId)->pluck('id')->map(static fn ($id) => (int) $id)->all();

            foreach (array_unique([...$ids, ...OrderMoneyLock::ids($noted?->payment_ids)]) as $id) {
                $payment = DB::table('afina_payments')->where('id', $id)->sharedLock()->first(['id', 'connection_id', 'provider', 'account_key', 'environment',
                    'remote_payment_id', 'currency', 'captured_minor', 'refunded_minor']);
                $held = $payment !== null && $payment->currency === $currency ? (int) $payment->captured_minor - (int) $payment->refunded_minor : 0;

                // No money came in for a promotional voucher; its use lowers what the order owes.
                if ($held !== 0 && TreatmentDecisions::isDiscount($payment)) {
                    $discount += $held;
                } else {
                    $cash += $held;
                }
            }
        }

        $sums = ['credit' => 0, 'write_off' => 0, 'withdrawn' => 0];

        if (DB::connection()->getSchemaBuilder()->hasTable(self::TABLE)) {
            // A locking read for the same reason; every writer locks the order's money before these rows (lockOrders()).
            $rows = DB::table(self::TABLE)->where('environment', $order->environment)->where('commerce_source', $order->source)
                ->where('order_local_type', $order->localType)->where('order_local_id', $order->localId)->where('currency', $currency)
                ->sharedLock()->get(['kind', 'state', 'applied_minor', 'payment_uuid']);

            foreach ($rows as $row) {
                $applied = (int) $row->applied_minor;
                match (true) {
                    $row->kind === ExternalMovement::CREDIT => $sums['credit'] += $applied,
                    $row->kind === ExternalMovement::WRITE_OFF => $sums['write_off'] += $applied,
                    in_array($row->state, [self::REVERSED, self::DEALLOCATED], true) => $sums['withdrawn'] += $this->stillInCash($row, $applied),
                    default => null,
                };
            }
        }

        $settled = $cash - $sums['withdrawn'] + $sums['credit'] + $sums['write_off'] + $discount;

        return new MoneyPosition($currency, $cash, $pending, $sums['withdrawn'], $sums['credit'], $sums['write_off'],
            $dueMinor === null ? null : $dueMinor - $settled, $discount);
    }

    /** The part of a withdrawn payment that cash still counts: a refund booked in Finance already took the rest out. */
    private function stillInCash(object $row, int $applied): int
    {
        if ($row->payment_uuid === null || !DB::connection()->getSchemaBuilder()->hasTable('afina_payments')) {
            return $applied;
        }

        $payment = DB::table('afina_payments')->where('uuid', $row->payment_uuid)->sharedLock()->first(['captured_minor', 'refunded_minor']);

        return $payment === null ? $applied : max(0, min($applied, (int) $payment->captured_minor - (int) $payment->refunded_minor));
    }

    /**
     * @param bool $takesOut the adopted payment is a capture of the movement's source that Finance still holds (of a
     *        lowered one: more than the service shows), or the credit or write-off still counts
     *
     * @return list<string>
     */
    public static function actionsOf(string $code, bool $hasCandidates, bool $takesOut = false): array
    {
        return match (true) {
            $takesOut && in_array($code, self::TAKES_OUT, true) => [self::TAKE_OUT, self::SETTLED],
            $takesOut && $code === self::CASH_CHANGED => [self::TAKE_DIFFERENCE, self::SETTLED],
            $code === self::UNBOUND || in_array($code, self::CASH, true) => [self::SETTLED],
            $code === self::RECORDED => [self::SAME, self::ADOPT, self::DECLINE],
            default => [...($hasCandidates ? [self::ADOPT] : []), self::DECLINE],
        };
    }

    /**
     * The decisions an open review of $row offers now.
     *
     * @param bool $lock read the payment with a lock, inside the transaction of a decision
     *
     * @return list<string>
     */
    public function actionsFor(object $row, bool $lock = false): array
    {
        return self::actionsOf((string) $row->code, $this->candidates($row) !== [], $this->takeOutMinor($row, $lock) > 0);
    }

    /** What self::TAKE_DIFFERENCE would refund of a lowered payment now; null when there is nothing to take. */
    public function difference(object $row, bool $lock = false): ?Money
    {
        $minor = $row->code === self::CASH_CHANGED ? $this->takeOutMinor($row, $lock) : 0;

        return $minor > 0 ? new Money($minor, (string) $row->currency) : null;
    }

    public static function amountText(Money $money): string
    {
        return $money->toDecimalString() . ' ' . $money->currency;
    }

    /**
     * What taking a withdrawn or unbound payment out of Finance refunds: the part of its capture Finance still holds; for
     * an unbound credit or write-off, what counts for the order; for a lowered payment, what Finance holds above the amount
     * shown now, so a refund booked for the same change is not taken twice. 0 for any other movement, and for a payment that is no
     * capture of the movement's source, such as a linked receipt of the shop.
     */
    private function takeOutMinor(object $row, bool $lock): int
    {
        if ($row->kind !== ExternalMovement::PAYMENT) {
            return $row->code === self::UNBOUND ? (int) $row->applied_minor : 0;
        }

        $lowered = $row->code === self::CASH_CHANGED;

        if ((!$lowered && !in_array($row->code, self::TAKES_OUT, true)) || $row->payment_uuid === null || ($lowered && !$this->traced())
            || !DB::connection()->getSchemaBuilder()->hasTable('afina_payments')) {
            return 0;
        }

        $query = DB::table('afina_payments')->where('uuid', $row->payment_uuid);
        $payment = ($lock ? $query->lockForUpdate() : $query)->first(['provider', 'connection_id', 'captured_minor', 'refunded_minor']);

        if ($payment === null || $payment->provider !== $row->source || $payment->connection_id !== '') {
            return 0;
        }

        $held = min((int) $row->applied_minor, (int) $payment->captured_minor - (int) $payment->refunded_minor);

        return max(0, $lowered ? $held - (int) $row->amount_minor : $held);
    }

    /**
     * Refunds what Finance still holds of a withdrawn or unbound payment through InternalPayments and closes the review; a
     * credit or write-off has nothing in Finance. The movement then counts for no order, so its return to an invoice is
     * new money and its capture is never counted twice.
     */
    private function takeOut(object $row, string $actor, ?string $reason): AdoptionResult
    {
        $unbound = $row->code === self::UNBOUND;

        $refund = $row->kind !== ExternalMovement::PAYMENT ? null : $this->refundOut($row, new Money($this->takeOutMinor($row, true), (string) $row->currency),
            'external:' . $row->identity_key . ':out:' . $row->payment_uuid, $unbound ? 'unbound' : (string) $row->state, $actor);

        $this->event($row, 'taken_out', (int) $row->amount_minor, -(int) $row->applied_minor, null, $actor, $reason, refund: $refund);
        $this->update($row, ['applied_minor' => 0, 'commerce_source' => null, 'order_local_type' => null, 'order_local_id' => null, 'payment_uuid' => null]
            // Still on the invoice that is no order's: it stays off until that one, or another, is bound to an order.
            + ($unbound ? ['state' => self::DEALLOCATED, 'bound_through' => null] : $this->through(null)) + $this->closed());

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
    }

    /**
     * Refunds the part of a lowered payment the service does not show any more. The payment stays adopted for its order at the
     * amount shown, so a later change is compared with that.
     */
    private function takeDifference(object $row, Money $difference, string $actor, ?string $reason): AdoptionResult
    {
        // The revision grows with every review, so each lowering has a refund of its own.
        $refund = $this->refundOut($row, $difference, "external:{$row->identity_key}:less:{$row->payment_uuid}:{$row->revision}", 'changed', $actor);
        $amount = (int) $row->amount_minor;
        // Not `taken_out`: adopt() counts those, and this capture still stands.
        $this->event($row, 'lowered', $amount, $amount - (int) $row->applied_minor, null, $actor, $reason, refund: $refund);
        // Only the amount is decided: another day the review named is asked about on its own.
        $day = $this->dated() ? $this->shownDay($row) : null;
        $asks = $day !== null && $day !== $this->dayOf($row, 'occurred') && $day !== $this->dayOf($row, 'settled');
        $this->update($row, ['applied_minor' => $amount] + ($asks ? $this->opened($row, self::CASH_REDATED) : $this->closed()));

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
    }

    /** Refunds a part of the movement's capture in Finance, for good; returns the refund's id. */
    private function refundOut(object $row, Money $money, string $reference, string $why, string $actor): string
    {
        $payment = DB::table('afina_payments')->where('uuid', $row->payment_uuid)->lockForUpdate()->first();

        try {
            // A fixed reason: the person's own words stay in the ledger's event, not in a payload sent to consumers.
            $refund = $this->payments->refund(new InternalRefund((string) $row->source, $reference, (string) $payment->remote_payment_id, $money,
                'external_money_' . $why, null, null, substr($actor, 0, 64), 'external:' . $row->uuid));
        } catch (FinanceException $e) {
            throw new ReviewException('Finance could not take the payment out: ' . $e->getMessage());
        }

        // Every take-out has a reference of its own, so this refund is somebody else's and took nothing out now.
        return $refund->duplicate() ? throw new ReviewException('Finance has another refund under the reference of this take-out.') : $refund->refundId;
    }

    /** @return list<AdoptionTarget> */
    public function candidates(object $row): array
    {
        $list = $row->candidates === null ? [] : json_decode((string) $row->candidates, true);

        return array_map(static fn (array $c) => AdoptionTarget::fromArray($c), is_array($list) ? $list : []);
    }

    private function classify(object $row, ExternalMovement $movement): AdoptionResult
    {
        // Checked on every pass: an export with an open outcome may have been confirmed since the last one.
        if (($own = $this->ownExport($row)) !== null) {
            return $own;
        }

        $verified = [];
        $bound = [];

        foreach ($movement->candidates as $candidate) {
            if (!self::fits($candidate, $movement)) {
                continue;
            }

            $verified[$candidate->key()] = $candidate;
            $bound[$candidate->key()] = $this->binds($candidate, $movement->connectionId, $movement->environment);
        }

        $orders = array_map(static fn (AdoptionTarget $c) => $c->order, array_values($verified));
        $this->update($row, ['candidates' => $this->presented($row, array_map(static fn (AdoptionTarget $c) => ['bound' => $bound[$c->key()]] + $c->toArray(),
            array_values($verified)))]);
        $shown = $row->shown ?? '';
        $row = $this->reload($row);
        $row->shown = $shown;

        if ($this->origins->openAttempt($movement->environment, $movement->connectionId, $movement->organization, $movement->kind, $orders, $movement->money)) {
            return $this->hold($row, self::EXPORT_UNCLEAR);
        }

        if (count($verified) !== 1) {
            return $this->hold($row, $verified === [] ? self::UNMATCHED : self::AMBIGUOUS);
        }

        $target = array_values($verified)[0];

        if (!$bound[$target->key()]) {
            return $this->hold($row, self::UNMATCHED);
        }

        // Recorded by a person before the accountant, whatever the order still owes: the same reference is the same
        // payment, an equal amount only may be; with two of that amount, either may be this copy.
        if ($row->kind === ExternalMovement::PAYMENT && ($recorded = $this->recorded($row, $target)) !== []) {
            $same = array_values(array_filter($recorded, fn (string $uuid) => $this->sameReference($uuid, $movement->reference)));

            return count($same) === 1 ? $this->link($row, $target, $same[0], null, null, self::binding($target->binding)) : $this->hold($row, self::RECORDED);
        }

        $fit = $this->fit($row, $target, $movement->partialAllowed);

        return $fit === null ? $this->adopt($row, $target, null, null, self::binding($target->binding)) : $this->hold($row, $fit);
    }

    /**
     * Payments of the order in Finance that captured exactly this amount (refunds are movements of their own) that a package recognises as recorded by a person (a
     * receipt of the shop), that no movement of the connection stands for yet and that never crossed to or from it.
     *
     * @return list<string> payment uuids
     */
    private function recorded(object $row, AdoptionTarget $target): array
    {
        $order = $target->order;
        $linked = DB::table(self::TABLE)->where('connection_id', $row->connection_id)->whereNotNull('payment_uuid')->pluck('payment_uuid')->all();

        return DB::table('afina_payments')->where('environment', $order->environment)->where('commerce_source', $order->source)
            ->where('order_local_type', $order->localType)->where('order_local_id', $order->localId)->where('currency', $row->currency)
            ->where('connection_id', '')->where('provider', '!=', $row->source)->where('captured_minor', (int) $row->amount_minor)
            ->orderBy('id')->pluck('uuid')
            ->reject(fn (string $uuid) => in_array($uuid, $linked, true) || $this->origins->crossed((string) $row->connection_id, $uuid)
                || $this->referenceOf($uuid) === null)
            ->values()->all();
    }

    /** The reference a package knows for a payment a person recorded; '' without one, null when no package recognises it. */
    private function referenceOf(string $paymentId): ?string
    {
        foreach ($this->recognisers as $recognise) {
            $reference = $recognise($paymentId);

            if ($reference !== null) {
                return $reference;
            }
        }

        return null;
    }

    private function sameReference(string $paymentId, ?string $reference): bool
    {
        $normal = static fn (?string $ref) => $ref === null ? '' : strtoupper((string) preg_replace('/\s+/u', '', $ref));

        return $normal($reference) !== '' && $normal($this->referenceOf($paymentId)) === $normal($reference);
    }

    /**
     * The movement is a payment Finance has already: it counts once, and that payment is never exported to the connection.
     *
     * @param string|null $through see binding()
     */
    private function link(object $row, AdoptionTarget $target, string $paymentId, ?string $actor, ?string $reason, ?string $through): AdoptionResult
    {
        $order = $target->order;
        $money = new Money((int) $row->amount_minor, (string) $row->currency);
        $this->origins->adopted((string) $row->environment, (string) $row->connection_id, (string) $row->organization, $paymentId, (string) $row->kind, (string) $row->remote_id, $order, $money);
        $this->event($row, 'matched', $money->amount_minor, 0, null, $actor, $reason);
        $this->update($row, ['state' => self::ADOPTED, 'applied_minor' => $money->amount_minor, 'commerce_source' => $order->source,
            'order_local_type' => $order->localType, 'order_local_id' => $order->localId, 'payment_uuid' => $paymentId]
            + $this->bindingColumns($through) + $this->closed());

        return $this->result(AdoptionResult::MATCHED, $this->reload($row));
    }

    /** null when the movement fits what the order has open, else the review code. Takes the order's money lock. */
    private function fit(object $row, AdoptionTarget $target, bool $partialAllowed): ?string
    {
        $open = $this->openOf($row, $target);

        if ($open === null) {
            return self::OPEN_UNKNOWN;
        }

        $amount = (int) $row->amount_minor;

        return match (true) {
            $amount === $open => null,
            $amount < $open => $partialAllowed ? null : self::PARTIAL,
            default => self::EXCESS,
        };
    }

    /**
     * What the order still owes less payments the customer submitted (they count as coming: a bank payment on top of
     * one is an excess); null when unknown. Takes the order's money lock.
     */
    private function openOf(object $row, AdoptionTarget $target): ?int
    {
        if ($target->dueMinor === null) {
            return null;
        }

        $position = $this->read($target->order, (string) $row->currency, $target->dueMinor);

        return $position->pendingMinor === null ? null : (int) $position->openMinor - $position->pendingMinor;
    }

    /**
     * The candidates as the review shows them, each with what its order has open now, so a decision on other numbers is refused.
     *
     * @param mixed $list the stored candidates
     */
    private function presented(object $row, mixed $list): ?string
    {
        if (!is_array($list) || $list === []) {
            return null;
        }

        foreach ($list as $i => $candidate) {
            $list[$i]['open_minor'] = $this->openOf($row, AdoptionTarget::fromArray($candidate));
        }

        return json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * What each candidate had open when the review was shown, by its key; null when unknown.
     *
     * @return array<string, int|null>
     */
    public function openShown(object $row): array
    {
        $list = $row->candidates === null ? [] : json_decode((string) $row->candidates, true);
        $open = [];

        foreach (is_array($list) ? $list : [] as $candidate) {
            $open[(string) ($candidate['key'] ?? '')] = isset($candidate['open_minor']) ? (int) $candidate['open_minor'] : null;
        }

        return $open;
    }

    /** Closes a movement that aFina exported to the service as its own; null when it did not. */
    private function ownExport(object $row): ?AdoptionResult
    {
        if (!$this->origins->isOwnExport((string) $row->environment, (string) $row->connection_id, (string) $row->organization, (string) $row->kind, (string) $row->remote_id)) {
            return null;
        }

        $this->event($row, 'own_export', (int) $row->amount_minor, 0);
        $this->update($row, ['state' => self::OWN_EXPORT] + $this->closed());

        return $this->result(AdoptionResult::OWN_EXPORT, $this->reload($row));
    }

    /**
     * Whether aFina's live references bind the invoice the movement was applied to to this order. The shared lock makes
     * a detach running meanwhile wait for this transaction: it lands after an adoption, which stays, or before the read.
     */
    private function binds(AdoptionTarget $target, string $connectionId, string $environment): bool
    {
        if ($target->binding === null || $target->binding->connectionId !== $connectionId || $target->binding->environment !== $environment) {
            return false;
        }

        foreach ($this->references->reverse($target->binding, true) as $reference) {
            $local = $reference->local;

            // A package may name the order's type with its source (`scommerce.order`): it binds only that source's order.
            if ($local->localId === $target->order->localId && ($local->source === '' || $local->source === $target->order->source)
                && in_array($local->localType, [$target->order->localType, $target->order->source . '.' . $target->order->localType], true)) {
                return true;
            }
        }

        return false;
    }

    private static function fits(AdoptionTarget $candidate, ExternalMovement $movement): bool
    {
        return $candidate->order->environment === $movement->environment && $candidate->organization === $movement->organization
            && $candidate->currency === $movement->money->currency;
    }

    /** The candidate the movement's invoice is bound to now: $order, or with null the first of any order. */
    private function boundTarget(ExternalMovement $movement, ?OrderIdentity $order): ?AdoptionTarget
    {
        foreach ($movement->candidates as $candidate) {
            $asked = $order === null || ($candidate->order->source === $order->source && $candidate->order->localType === $order->localType
                && $candidate->order->localId === $order->localId);

            if ($asked && self::fits($candidate, $movement) && $this->binds($candidate, $movement->connectionId, $movement->environment)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What binds the order a person chose, read now: the reference may have ended or been attached since the review was
     * shown. Null (unknown) for a review from before the ledger kept the invoice with its candidates.
     */
    private function chosenThrough(object $row, AdoptionTarget $target): ?string
    {
        foreach (json_decode((string) $row->candidates, true) ?: [] as $candidate) {
            if (($candidate['key'] ?? null) === $target->key() && !array_key_exists('binding', $candidate)) {
                return null;
            }
        }

        return self::binding($this->binds($target, (string) $row->connection_id, (string) $row->environment) ? $target->binding : null);
    }

    /** `bound_through` of a movement adopted through $invoice; '' for an order that is not bound to it. */
    private static function binding(?ExternalIdentity $invoice): string
    {
        return $invoice === null ? '' : self::json(self::named($invoice));
    }

    /** @return array{0: string, 1: string, 2: string} the connection and environment are the movement's */
    private static function named(ExternalIdentity $invoice): array
    {
        return [$invoice->provider, $invoice->entityType, $invoice->externalId];
    }

    /** @param list<mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string|null> what a movement on $invoice keeps of it; null when it is not known */
    private function through(?ExternalIdentity $invoice): array
    {
        return $this->bindingColumns($invoice === null ? null : self::binding($invoice));
    }

    /** @return array<string, string|null> */
    private function bindingColumns(?string $through): array
    {
        return $this->tracksBindings() ? ['bound_through' => $through, 'unbound_from' => null] : [];
    }

    /** Whether the order's invoice was unlinked and the movement not seen on a bound one since. */
    private function isUnbound(object $row): bool
    {
        return ($row->unbound_from ?? null) !== null;
    }

    /** The unlinked invoice an open UNBOUND review asks about, as `provider type id`; null without one. */
    public function unlinkedInvoice(object $row): ?string
    {
        $from = $this->isUnbound($row) ? json_decode((string) $row->unbound_from, true) : [];

        // With none pending, the question is about the money's return: the last one unlinked names it.
        return $from === [] ? null : implode(' ', array_slice($from[self::pendingAt($from) ?? array_key_last($from)], 0, 3));
    }

    /**
     * Where the oldest unlinked invoice nobody decided on is in `unbound_from`; null when none is left. A decided entry
     * has a fourth element.
     *
     * @param list<list<string>> $from
     */
    private static function pendingAt(array $from): ?int
    {
        foreach ($from as $i => $entry) {
            if (count($entry) === 3) {
                return $i;
            }
        }

        return null;
    }

    /** An adopted movement reported again. */
    private function standing(object $row, ExternalMovement $movement, bool $same): AdoptionResult
    {
        $target = $this->isUnbound($row) ? $this->boundTarget($movement, self::orderOf($row)) : null;

        if ($target === null) {
            return $same ? $this->result(AdoptionResult::UNCHANGED, $row) : $this->corrected($row, $movement);
        }

        $again = $this->standsAgain($row, $target->binding);

        return $same ? $again : $this->corrected($this->reload($row), $movement);
    }

    /** The invoice of an adopted movement is bound again: the question is gone, and one it stood in front of is asked now. */
    private function standsAgain(object $row, ExternalIdentity $invoice): AdoptionResult
    {
        $this->event($row, 'bound', (int) $row->amount_minor, 0, $invoice->externalId);
        $code = $row->code === self::UNBOUND ? $row->waiting_code : $row->code;
        $this->update($row, $this->through($invoice) + match (true) {
            $row->code !== self::UNBOUND => [],
            $code === null => $this->closed(),
            default => $this->opened($row, (string) $code),
        });

        return $this->result($code === null ? AdoptionResult::ADOPTED : AdoptionResult::REVIEW, $this->reload($row));
    }

    private static function orderOf(object $row): ?OrderIdentity
    {
        return $row->order_local_id === null ? null
            : new OrderIdentity((string) $row->environment, (string) $row->commerce_source, (string) $row->order_local_id, (string) $row->order_local_type);
    }

    /** @param string|null $through see binding() */
    private function adopt(object $row, AdoptionTarget $target, ?string $actor, ?string $reason, ?string $through): AdoptionResult
    {
        $order = $target->order;
        $money = new Money((int) $row->amount_minor, (string) $row->currency);
        $paymentId = null;

        if ($row->kind === ExternalMovement::PAYMENT) {
            // After a take-out the first capture is refunded: money back on the invoice is a capture of its own. A plain
            // read: a locking one takes a gap lock that deadlocks two first adoptions on InnoDB.
            $takenOut = DB::table(self::EVENTS)->where('money_id', $row->id)->where('kind', 'taken_out')->count();
            $reference = 'external:' . $row->identity_key . ($takenOut === 0 ? '' : ':' . ($takenOut + 1));
            [$occurredAt, $zone] = self::captureTime($row);
            $capture = $this->payments->capture(new InternalCapture((string) $row->source, $reference, $money, (string) $row->environment,
                (string) $row->ledger_kind, $order->source, $order->localId, (string) $row->method_code, $order->localType,
                $occurredAt === null ? null : Timestamp::format($occurredAt), null, null,
                'external:' . $row->uuid,
                // Without a zone of the movement: the website's, as a guess. The movement's own day stays its UTC day, see zoneOf().
                dayZone: $zone, dayZoneAssumed: $zone === null));

            // Only an older snapshot (MySQL) that missed a take-out this call waited for finds the refunded capture again.
            if ($capture->duplicate()) {
                throw new FinanceException('The movement was taken out of Finance meanwhile; report it again.');
            }
            $paymentId = $capture->paymentId;
            $this->origins->adopted((string) $row->environment, (string) $row->connection_id, (string) $row->organization, $paymentId, (string) $row->kind, (string) $row->remote_id, $order, $money);
        } else {
            OrderMoneyLock::take($order->environment, $order->source, $order->localType, $order->localId);
        }

        $this->event($row, 'adopted', $money->amount_minor, $money->amount_minor, null, $actor, $reason);
        $this->update($row, ['state' => self::ADOPTED, 'applied_minor' => $money->amount_minor, 'commerce_source' => $order->source,
            'order_local_type' => $order->localType, 'order_local_id' => $order->localId, 'payment_uuid' => $paymentId]
            + $this->bindingColumns($through) + $this->closed());

        return $this->result(AdoptionResult::ADOPTED, $this->reload($row));
    }

    /** @return array{0: Carbon|null, 1: string|null} the time a payment is captured with, null for now, and the zone its day is taken in, null for the website's */
    private static function captureTime(object $row): array
    {
        return [$row->occurred_at === null ? null : Carbon::parse((string) $row->occurred_at, 'UTC'), $row->day_zone ?? null];
    }

    /**
     * The day money that waits would be counted with if a person counted it now; null when it never told one (a payment is
     * then captured with the time of the decision) and for a movement that does not wait to be counted. Of a payment it is
     * the day Finance gets, in the zone kept with the movement, else the website's.
     */
    public function dayToCount(object $row): ?string
    {
        if ($row->state !== self::REVIEW || $row->code === null || $row->payment_uuid !== null) {
            return null;
        }

        if ($row->kind !== ExternalMovement::PAYMENT) {
            return $this->dayOf($row, 'occurred');
        }

        [$at, $zone] = self::captureTime($row);

        return $at === null ? null : SiteDay::of($at, $zone);
    }

    /** An adopted movement with another amount or day now. */
    private function corrected(object $row, ExternalMovement $movement): AdoptionResult
    {
        $this->lockOrder($row);
        $amount = $movement->money->amount_minor;

        if ($row->kind === ExternalMovement::PAYMENT) {
            // An amount a person settled is not asked about again when only the day changes.
            $unbound = $row->code === self::UNBOUND;
            $asks = $amount !== (int) $row->amount_minor || ($unbound ? $row->waiting_code : $row->code) === self::CASH_CHANGED;
            $code = $this->differs($row, $movement, $asks);
            $this->event($row, $this->changeOf($row, $movement), $amount, 0, $movement->evidence, of: $movement);
            $this->update($row, ['amount_minor' => $amount] + $this->days($row, $movement) + $this->asking($row, $code, $unbound));

            return $this->result($code === null && !$unbound ? AdoptionResult::ADOPTED : AdoptionResult::REVIEW, $this->reload($row));
        }

        $this->event($row, $this->changeOf($row, $movement), $amount, $amount - (int) $row->applied_minor, $movement->evidence, of: $movement);
        // An open question about its invoice shows the new amount.
        $this->update($row, ['amount_minor' => $amount, 'applied_minor' => $amount] + $this->days($row, $movement)
            + ($row->code === self::UNBOUND ? $this->opened($row, self::UNBOUND) : []));

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
    }

    /**
     * The review of an adopted payment after a report: $code, or the one about its unlinked invoice with $code behind it.
     *
     * @return array<string, mixed>
     */
    private function asking(object $row, ?string $code, bool $unbound): array
    {
        return match (true) {
            $unbound => ['waiting_code' => $code] + $this->opened($row, self::UNBOUND),
            $code === null => $this->closed(),
            default => $this->opened($row, $code),
        };
    }

    /** A reversed or deallocated movement shows up on the invoice again. */
    private function returned(object $row, ExternalMovement $movement, bool $same): AdoptionResult
    {
        $order = self::orderOf($row);
        $target = $order === null ? null : $this->boundTarget($movement, $order);
        $unbound = $this->isUnbound($row) && $target === null;
        $cash = $row->kind === ExternalMovement::PAYMENT;

        // Taken off with the invoice it is still on. On an invoice of another order, it is new money for that one.
        if ($unbound && ($order === null || !$cash)) {
            if ($this->boundTarget($movement, null) !== null) {
                $order = null;
            } elseif ($order === null || $row->bound_through !== null) {
                if ($order !== null && !$this->offWithInvoice($row)) {
                    // The service took it off too and shows it again: only the unlinked invoice keeps it off, so bound() counts it.
                    $this->event($row, self::PRESENT, (int) $row->amount_minor, 0, $movement->evidence);
                    $this->update($row, ['state' => self::DEALLOCATED]);
                    $row = $this->reload($row);
                }

                return $same ? $this->result(AdoptionResult::UNCHANGED, $row) : $this->noted($row, $movement);
            }
        }

        if ($order === null) {
            $this->update($row, ['state' => self::REVIEW, 'commerce_source' => null, 'order_local_type' => null, 'order_local_id' => null] + $this->through(null));

            return $this->classify($this->refresh($this->reload($row), $movement), $movement);
        }

        $this->lockOrder($row);

        $amount = $movement->money->amount_minor;
        $through = $target === null ? [] : $this->through($target->binding);

        if ($cash) {
            // Finance holds the capture: back at any other amount or day, the payment still differs from it.
            $code = $this->differs($row, $movement, true);
            $this->event($row, 'restored', $amount, 0, $movement->evidence, of: $movement);
            $this->update($row, ['state' => self::ADOPTED, 'amount_minor' => $amount] + $through + $this->days($row, $movement)
                + $this->asking($row, $code, $unbound));

            return $this->result($code === null && !$unbound ? AdoptionResult::ADOPTED : AdoptionResult::REVIEW, $this->reload($row));
        }

        return $this->countsAgain($row, $amount, $through + $this->days($row, $movement), $unbound, $movement->evidence, $movement);
    }

    /**
     * A credit or write-off counts for its order again.
     *
     * @param array<string, string|null> $values what else changes in the row
     */
    private function countsAgain(object $row, int $amount, array $values, bool $unbound, ?string $evidence, ?ExternalMovement $of = null): AdoptionResult
    {
        $this->event($row, 'restored', $amount, $amount, $evidence, of: $of);
        $this->update($row, ['state' => self::ADOPTED, 'amount_minor' => $amount, 'applied_minor' => $amount] + $values + $this->asking($row, null, $unbound));

        return $this->result($unbound ? AdoptionResult::REVIEW : AdoptionResult::ADOPTED, $this->reload($row));
    }

    /** A declined or own movement with another amount or day: recorded, it still does not count. */
    private function noted(object $row, ExternalMovement $movement): AdoptionResult
    {
        $this->event($row, $this->changeOf($row, $movement), $movement->money->amount_minor, 0, $movement->evidence, of: $movement);
        $this->update($row, ['amount_minor' => $movement->money->amount_minor] + $this->days($row, $movement));

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
    }

    /**
     * How an adopted payment differs from what Finance captured, as the code of the review that asks; null when it does
     * not, or only in a day a person settled. The amount goes first: its review names both days.
     */
    private function differs(object $row, ExternalMovement $movement, bool $asksAmount): ?string
    {
        if ($asksAmount && $movement->money->amount_minor !== (int) $row->applied_minor) {
            return self::CASH_CHANGED;
        }

        if (!$this->dated()) {
            return null;
        }

        if ($this->redated($row, $movement)) {
            return $this->sameDay($row, 'occurred', $movement) ? null : self::CASH_REDATED;
        }

        $day = $this->shownDay($row);

        return $day === $this->dayOf($row, 'occurred') || $day === $this->dayOf($row, 'settled') ? null : self::CASH_REDATED;
    }

    /** The event of a change: `corrected` for the amount, with or without the day, `redated` for the day alone. */
    private function changeOf(object $row, ExternalMovement $movement): string
    {
        return $movement->money->amount_minor === (int) $row->amount_minor ? 'redated' : 'corrected';
    }

    /** The calendar day of a stored or reported time in a time zone; null when unknown. */
    private static function day(?string $time, string $zone): ?string
    {
        return $time === null ? null : Carbon::parse($time, 'UTC')->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * The calendar day of a movement's row: the one kept with it, else (recorded before the days were kept) that of its
     * time in the row's zone, UTC. It never follows a later change of the website's time zone.
     *
     * @param string $which `occurred` (the day adopted with), `reported` (another one shown since) or `settled`
     */
    private function dayOf(object $row, string $which): ?string
    {
        $time = $row->{self::DAY_TIMES[$which]} ?? null;

        return $time === null ? null : (string) ($row->{$which . '_on'} ?? self::day((string) $time, self::zoneOf($row)));
    }

    /** The day the service showed last; null when it never told one. */
    private function shownDay(object $row): ?string
    {
        return $this->dayOf($row, 'reported') ?? $this->dayOf($row, 'occurred');
    }

    private static function zoneOf(object $row): string
    {
        return (string) ($row->day_zone ?? 'UTC');
    }

    /**
     * Whether the movement shows the day the row has. A reported day is compared as it is, a reported time by its day in the
     * zone kept with the row, never in the website's zone of today.
     *
     * @param string $which `occurred` or `reported`, see dayOf()
     */
    private function sameDay(object $row, string $which, ExternalMovement $movement): bool
    {
        $day = $this->dayOf($row, $which);

        if ($day === null || $movement->occurredOn !== null) {
            return $day === $movement->occurredOn;
        }

        return self::day($movement->occurredAt, self::zoneOf($row)) === $day || $this->sameTime($row, $which, $movement);
    }

    /** Whether the service tells the very time the row has of it. A time aFina made from a day is not the service's. */
    private function sameTime(object $row, string $which, ExternalMovement $movement): bool
    {
        $time = $row->{self::DAY_TIMES[$which]} ?? null;

        return $time !== null && $movement->occurredAt !== null && ($row->{$which . '_from'} ?? null) !== self::FROM_DAY
            && Carbon::parse((string) $time, 'UTC')->format('Y-m-d H:i:s.v') === self::stored($movement->occurredAt);
    }

    /**
     * The time of a movement (RFC 3339, UTC): the one reported, or one that stands for the reported day in the time zone.
     *
     * @param string $zone the one kept with the row, else the time may name another day than the row does
     */
    private function timeOf(ExternalMovement $movement, string $zone): ?string
    {
        return match (true) {
            $movement->occurredOn === null => $movement->occurredAt,
            $this->zoned() => Timestamp::format(SiteDay::at($movement->occurredOn, $zone)),
            // Until the days are kept they are compared in UTC.
            default => $movement->occurredOn . 'T00:00:00.000Z',
        };
    }

    /** @return array<string, string|null> a column of migration 2027_01_15_000001, nothing before it ran */
    private function kept(string $column, ?string $value): array
    {
        return $this->zoned() ? [$column => $value] : [];
    }

    /** @return array<string, string|null> a column of migration 2027_01_17_000003, nothing before it ran */
    private function origin(string $column, ?string $value): array
    {
        return $this->sourced() ? [$column => $value] : [];
    }

    /** Where the time of a movement, as timeOf() gives it, comes from; null when it has none. */
    private static function fromOf(ExternalMovement $movement): ?string
    {
        return match (true) {
            $movement->occurredOn !== null => self::FROM_DAY,
            $movement->occurredAt !== null => self::FROM_TIME,
            default => null,
        };
    }

    /**
     * The day a movement is counted with. A new row takes it in the zone the movement names, else at the website, and keeps
     * that zone, also while it has no day yet; a row that exists takes it in the zone it has. One that never had a day nor
     * a zone, as 0.1.87 left it, is treated like a new one.
     *
     * @return array<string, string|null>
     */
    private function occurred(ExternalMovement $movement, ?object $row = null): array
    {
        $fresh = $row === null || ($row->occurred_at === null && ($row->day_zone ?? null) === null);
        $zone = $fresh ? $movement->dayZone ?? SiteDay::zone() : self::zoneOf($row);
        $time = $this->timeOf($movement, $zone);

        return ['occurred_at' => $time === null ? null : self::stored($time)]
            + $this->kept('occurred_on', $time === null ? null : $movement->occurredOn ?? self::day($time, $zone))
            + ($fresh ? $this->kept('day_zone', $zone) : [])
            + $this->origin('occurred_from', self::fromOf($movement));
    }

    private static function stored(string $occurredAt): string
    {
        return Timestamp::parse($occurredAt)->format('Y-m-d H:i:s.v');
    }

    /** The time the service showed last; null when it never told one. */
    private function shownAt(object $row): ?string
    {
        return $row->reported_occurred_at ?? $row->occurred_at;
    }

    /** Where the time of shownAt() comes from. */
    private function shownFrom(object $row): ?string
    {
        return ($row->reported_occurred_at ?? null) !== null ? $row->reported_from ?? null : $row->occurred_from ?? null;
    }

    /**
     * The day a movement was adopted with and the one the service shows now; null when they are the same or unknown.
     *
     * @return array{0: string, 1: string}|null
     */
    public function daysOf(object $row): ?array
    {
        $adopted = $this->dayOf($row, 'occurred');
        $shown = $this->dayOf($row, 'reported');

        return $adopted === null || $shown === null || $adopted === $shown ? null : [$adopted, $shown];
    }

    /** Whether the service shows another day than last time. A report without a day, or of another hour, says nothing new. */
    private function redated(object $row, ExternalMovement $movement): bool
    {
        return $this->dated() && ($movement->occurredAt !== null || $movement->occurredOn !== null)
            && !$this->sameDay($row, $this->dayOf($row, 'reported') === null ? 'occurred' : 'reported', $movement);
    }

    /**
     * What the row keeps of a newly reported day. What a person settled was the day before it.
     *
     * @return array<string, string|null>
     */
    private function days(object $row, ExternalMovement $movement): array
    {
        if (!$this->redated($row, $movement)) {
            return [];
        }

        // Back at the day it was adopted with: nothing else is shown any more.
        $time = $this->sameDay($row, 'occurred', $movement) ? null : $this->timeOf($movement, self::zoneOf($row));

        return ['reported_occurred_at' => $time === null ? null : self::stored($time), 'settled_occurred_at' => null]
            + $this->kept('reported_on', $time === null ? null : $movement->occurredOn ?? self::day($time, self::zoneOf($row))) + $this->kept('settled_on', null)
            + $this->origin('reported_from', $time === null ? null : self::fromOf($movement));
    }

    /** A movement recorded without a day takes the first one reported as its own, quietly: later days are compared with it. */
    private function firstDay(object $row, ExternalMovement $movement): object
    {
        if ($row->occurred_at !== null || self::fromOf($movement) === null || !$this->dated()) {
            return $row;
        }

        $this->update($row, $this->occurred($movement, $row));

        return $this->reload($row);
    }

    private function hold(object $row, string $code): AdoptionResult
    {
        $this->update($row, ['state' => self::REVIEW] + $this->opened($row, $code));

        return $this->result(AdoptionResult::REVIEW, $this->reload($row));
    }

    /** What a decision rests on: a change of it makes a page shown before stale. */
    private function shownBy(object $row): string
    {
        return implode('|', [$row->code, $row->candidates, $row->amount_minor, $this->dayOf($row, 'occurred')]);
    }

    /**
     * Opens the review or keeps it: a new code, other candidates, another amount or another day to adopt with raise the
     * revision, so a page shown before is refused.
     *
     * @return array<string, mixed>
     */
    private function opened(object $row, string $code): array
    {
        $fresh = DB::table(self::TABLE)->where('id', $row->id)->first();
        $shown = (string) ($row->shown ?? '');
        $same = $shown !== '' && $fresh->code === $code && $shown === $this->shownBy($fresh);

        return $same ? [] : ['code' => $code, 'revision' => (int) $row->revision + 1] + ($fresh->opened_at === null ? RowTimes::at(self::TABLE, 'opened_at', Carbon::now()) : [])
            + $this->nothingWaits();
    }

    /** @return array<string, mixed> */
    private function closed(): array
    {
        return ['code' => null, 'candidates' => null] + RowTimes::at(self::TABLE, 'opened_at', null) + $this->nothingWaits();
    }

    /** @return array<string, null> */
    private function nothingWaits(): array
    {
        return $this->tracksBindings() ? ['waiting_code' => null] : [];
    }

    private function refresh(object $row, ExternalMovement $movement): object
    {
        // What the open review showed, to tell whether the recheck changed it.
        $shown = $row->code === null ? '' : $this->shownBy($row);
        $row = $this->firstDay($row, $movement);
        $redated = $this->redated($row, $movement);

        if ($redated || (int) $row->amount_minor !== $movement->money->amount_minor) {
            $this->event($row, $this->changeOf($row, $movement), $movement->money->amount_minor, 0, $movement->evidence, of: $movement);
        }

        // Finance does not have it yet, or not any more: it is adopted with the day the service shows now.
        $days = $this->dated() ? ($redated ? $this->occurred($movement, $row)
            : ['occurred_at' => $this->shownAt($row)] + $this->kept('occurred_on', $this->shownDay($row)) + $this->origin('occurred_from', $this->shownFrom($row)))
            + ['reported_occurred_at' => null, 'settled_occurred_at' => null] + $this->kept('reported_on', null) + $this->kept('settled_on', null)
            + $this->origin('reported_from', null) : [];
        $this->update($row, $days + ['amount_minor' => $movement->money->amount_minor, 'evidence' => $movement->evidence ?? $row->evidence, 'basis' => $movement->basis]);
        $row = $this->reload($row);
        $row->shown = $shown;

        return $row;
    }

    /** The new row, locked; null when another worker inserted it first. */
    private function insert(ExternalMovement $movement): ?object
    {
        $now = Carbon::now();

        try {
            // A savepoint: a lost race rolls back only this insert.
            $counter = $this->counted() ? ['last_event_seq' => 0] : [];
            $days = $this->occurred($movement);
            DB::transaction(static fn () => DB::table(self::TABLE)->insert($counter + $days + [
                'uuid' => (string) Str::uuid(),
                'identity_key' => $movement->identityKey(),
                'source' => $movement->source,
                'connection_id' => $movement->connectionId,
                'environment' => $movement->environment,
                'organization' => $movement->organization,
                'kind' => $movement->kind,
                'remote_id' => $movement->remoteId,
                'allocation_id' => $movement->allocationId,
                'basis' => $movement->basis,
                'evidence' => $movement->evidence,
                'currency' => $movement->money->currency,
                'amount_minor' => $movement->money->amount_minor,
                'state' => self::REVIEW,
                'method_code' => $movement->methodCode,
                'ledger_kind' => $movement->ledgerKind,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $row = $this->lock($movement->identityKey());
        $row->insertedHere = true;

        return $row;
    }

    /** The movement's row, locked: inserted now, or the one another worker inserted first. */
    private function insertOrLock(ExternalMovement $movement): object
    {
        $row = $this->insert($movement) ?? DB::table(self::TABLE)->where('identity_key', $movement->identityKey())->lockForUpdate()->first();

        // After a lost race the row is another worker's: the currency invariant holds for it too.
        if ($row->currency !== $movement->money->currency) {
            throw new FinanceException('An external movement keeps its currency; one in another currency is another movement.');
        }

        return $row;
    }

    private function lock(string $key): ?object
    {
        // A plain read first: a locking read of a row not there yet takes a gap lock that deadlocks two first inserts on InnoDB.
        return DB::table(self::TABLE)->where('identity_key', $key)->exists()
            ? DB::table(self::TABLE)->where('identity_key', $key)->lockForUpdate()->first() : null;
    }

    /**
     * Takes the money locks of the orders a call may touch before the movement's row, in one order (OrderMoneyLock: the
     * order's money before the rows of its payments), so two calls on one order never wait for each other crosswise.
     *
     * @param list<OrderIdentity> $orders
     */
    private function lockOrders(?string $key, array $orders): void
    {
        $row = $key === null ? null : DB::table(self::TABLE)->where('identity_key', $key)->first(['environment', 'commerce_source', 'order_local_type', 'order_local_id']);

        if ($row !== null && $row->order_local_id !== null) {
            $orders[] = new OrderIdentity((string) $row->environment, (string) $row->commerce_source, (string) $row->order_local_id, (string) $row->order_local_type);
        }

        $keyed = [];

        foreach ($orders as $order) {
            $keyed[OrderMoneyLock::key($order->environment, $order->source, $order->localType, $order->localId)] = $order;
        }

        ksort($keyed);

        foreach ($keyed as $order) {
            OrderMoneyLock::take($order->environment, $order->source, $order->localType, $order->localId);
        }
    }

    /** The order's lock again, taken already by lockOrders() unless another worker adopted the row meanwhile. */
    private function lockOrder(object $row): void
    {
        if ($row->order_local_id !== null) {
            OrderMoneyLock::take((string) $row->environment, (string) $row->commerce_source, (string) $row->order_local_type, (string) $row->order_local_id);
        }
    }

    private function reload(object $row): object
    {
        $fresh = DB::table(self::TABLE)->where('id', $row->id)->first();
        $fresh->insertedHere = $row->insertedHere ?? false;

        return $fresh;
    }

    /** @param array<string, mixed> $values */
    private function update(object $row, array $values): void
    {
        if ($values !== []) {
            DB::table(self::TABLE)->where('id', $row->id)->update($values + ['updated_at' => Carbon::now()]);
        }
    }

    /**
     * @param ExternalMovement|null $of the report the event records, for its time; without one the event has the time shown last
     * @param string|null $refund the Finance refund the ledger made with it, see MirroredRefunds
     */
    private function event(object $row, string $kind, int $amount, int $delta, ?string $evidence = null, ?string $actor = null, ?string $reason = null,
        ?ExternalMovement $of = null, ?string $refund = null): void
    {
        $at = $of === null ? null : $this->timeOf($of, self::zoneOf($row));

        if ($actor === null && $this->reporter !== null) {
            [$actor, $reason] = $this->reporter;
        }

        // The counter on the movement's row, which every caller holds locked, numbers the events: a read of the events
        // themselves would take a gap lock on an empty range that deadlocks two first events on InnoDB. Read again with
        // the lock, as $row may come from a snapshot taken before this call waited for it (MySQL repeatable read).
        $counted = $this->counted();
        $last = $counted ? DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first(['last_event_seq as seq', 'last_event_id as id']) : null;

        if ($last?->seq === null) {
            // Not counted yet (before the migration filled the row): the last event itself. A row this transaction
            // inserted has no events of others, so a plain read sees them all without a gap lock; any other row needs a
            // current read, as a snapshot may miss an event a concurrent call appended.
            $query = DB::table(self::EVENTS)->where('money_id', $row->id)->orderByDesc('seq');
            $last = (($row->insertedHere ?? false) ? $query : $query->lockForUpdate())->first(['seq', 'id']);
        }

        $seq = (int) ($last?->seq ?? 0) + 1;
        $id = DB::table(self::EVENTS)->insertGetId([
            'money_id' => $row->id,
            'seq' => $seq,
            'follows_id' => $last?->id,
            'kind' => $kind,
            'amount_minor' => $amount,
            'applied_delta_minor' => $delta,
            'evidence' => $evidence,
            'actor' => $actor === null ? null : substr($actor, 0, 64),
            'reason' => $reason,
            'created_at' => Carbon::now(),
        ] + ($refund !== null && $this->traced() ? ['refund_uuid' => $refund] : []) + ($this->dated() ? ['occurred_at' => $at === null ? $this->shownAt($row) : self::stored($at)]
            + $this->origin('occurred_from', $at === null ? $this->shownFrom($row) : self::fromOf($of)) : []));

        if ($counted) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['last_event_seq' => $seq, 'last_event_id' => $id]);
            $row->last_event_seq = $seq;
            $row->last_event_id = $id;
        }
    }

    /** Both columns, as a migration stopped halfway may have added only the first. */
    private function counted(): bool
    {
        return $this->counted = $this->counted || DB::getSchemaBuilder()->hasColumns(self::TABLE, ['last_event_seq', 'last_event_id']);
    }

    /** The migration adds the last of these after the column of the events, so they stand for all three. */
    private function dated(): bool
    {
        return $this->dated = $this->dated || DB::getSchemaBuilder()->hasColumns(self::TABLE, ['reported_occurred_at', 'settled_occurred_at']);
    }

    /**
     * Whether the ledger watches the day of an adopted payment and asks a person about another one (CASH_REDATED). False
     * until the migrations ran, also without the table.
     */
    public function tracksDays(): bool
    {
        return $this->dated();
    }

    private function traced(): bool
    {
        return $this->traced = $this->traced || MirroredRefunds::installed(DB::connection());
    }

    private function zoned(): bool
    {
        return $this->zoned = $this->zoned || DB::getSchemaBuilder()->hasColumns(self::TABLE, ['occurred_on', 'reported_on', 'settled_on', 'day_zone']);
    }

    /** The migration adds these after the column of the events, so they stand for all three. */
    private function sourced(): bool
    {
        return $this->sourced = $this->sourced || DB::getSchemaBuilder()->hasColumns(self::TABLE, ['occurred_from', 'reported_from']);
    }

    private function result(string $status, object $row, ?string $code = null): AdoptionResult
    {
        $code ??= $row->code;

        return new AdoptionResult($status, (string) $row->uuid, (string) $row->state, $code === null ? null : (string) $code,
            $row->payment_uuid === null ? null : (string) $row->payment_uuid, $this->ledgerKindOf($row->payment_uuid));
    }

    /** The ledger kind of a Finance payment: a linked one, such as a receipt of the shop, may differ from the movement's. */
    private function ledgerKindOf(?string $paymentId): ?string
    {
        $kind = $paymentId === null ? null : DB::table('afina_payments')->where('uuid', $paymentId)->value('ledger_kind');

        return $kind === null ? null : (string) $kind;
    }
}
