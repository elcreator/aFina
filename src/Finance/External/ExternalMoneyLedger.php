<?php

namespace Elcreator\aFina\Finance\External;

use Carbon\Carbon;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Review\ReviewException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    /** The order has a payment a person recorded of this very amount, which the service may show as this one. */
    public const RECORDED = 'EXTERNAL_MONEY_RECORDED';

    /** Codes a person settles by choosing the order or declining the money. */
    public const SELECTION = [self::UNMATCHED, self::AMBIGUOUS, self::PARTIAL, self::EXCESS, self::OPEN_UNKNOWN, self::EXPORT_UNCLEAR, self::RECORDED];
    /** Codes of an adopted payment the service changed afterwards. */
    public const CASH = [self::CASH_CHANGED, self::CASH_REDATED, self::CASH_REVERSED, self::CASH_DEALLOCATED];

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
    /** The accountant settles the change of an adopted payment outside aFina; Finance stays as recorded. */
    public const SETTLED = 'settled';
    /** A reversed or deallocated adopted payment is refunded in Finance by what it still holds of it. */
    public const TAKE_OUT = 'take_out';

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
                self::ADOPTED => $same ? $this->result(AdoptionResult::UNCHANGED, $row) : $this->corrected($row, $movement),
                self::REVERSED, self::DEALLOCATED => $this->returned($row, $movement),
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
                'ledger_kind' => (string) $payment->ledger_kind] + $this->closed());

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
            && $c->organization === $movement->organization && $c->currency === $movement->money->currency && $this->bound($c, $movement));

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

        return new MovementState((string) $row->uuid, (string) $row->state, $row->code === null ? null : (string) $row->code, $order,
            $row->payment_uuid === null ? null : (string) $row->payment_uuid, $this->ledgerKindOf($row->payment_uuid), new Money((int) $row->amount_minor, (string) $row->currency));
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
            $this->update($row, ['state' => $how, 'applied_minor' => 0]);

            return $this->result(AdoptionResult::CHANGED, $this->reload($row));
        });
    }

    /**
     * Applies a person's decision on an open review. $revision is the one the person saw: a decision on an older one is
     * refused, and so is an adoption when the order's money changed since (the review is updated instead).
     * Once a decision is committed, SoftEvents::EXTERNAL_MONEY_DECIDED tells the package of the movement's source.
     *
     * @param array<string, string|bool> $inputs `target`: the key of the chosen order for self::ADOPT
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
                return $this->link($row, $target, $recorded[0], $actor, $reason);
            }

            if ($action === self::TAKE_OUT) {
                return $this->takeOut($row, $actor, $reason);
            }

            if ($action === self::SETTLED) {
                $this->event($row, 'settled', (int) $row->amount_minor, 0, null, $actor, $reason);
                // Both reviews name the two days; one of a withdrawn payment does not ask about them.
                $days = $this->dated() && in_array($row->code, [self::CASH_CHANGED, self::CASH_REDATED], true)
                    ? ['settled_occurred_at' => $this->shownAt($row)] : [];
                $this->update($row, $days + $this->closed());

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

            return $this->adopt($row, $target, $actor, $reason);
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
        $cash = 0;

        if (DB::connection()->getSchemaBuilder()->hasTable('afina_payments')) {
            // Current rows, not the caller's snapshot (MySQL REPEATABLE READ): the ids noted under the lock, each read with a lock.
            $noted = OrderMoneyLock::take($order->environment, $order->source, $order->localType, $order->localId);
            $ids = DB::table('afina_payments')->where('environment', $order->environment)->where('commerce_source', $order->source)
                ->where('order_local_type', $order->localType)->where('order_local_id', $order->localId)->pluck('id')->map(static fn ($id) => (int) $id)->all();

            foreach (array_unique([...$ids, ...OrderMoneyLock::ids($noted?->payment_ids)]) as $id) {
                $payment = DB::table('afina_payments')->where('id', $id)->sharedLock()->first(['currency', 'captured_minor', 'refunded_minor']);
                $cash += $payment !== null && $payment->currency === $currency ? (int) $payment->captured_minor - (int) $payment->refunded_minor : 0;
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

        $settled = $cash - $sums['withdrawn'] + $sums['credit'] + $sums['write_off'];

        return new MoneyPosition($currency, $cash, $pending, $sums['withdrawn'], $sums['credit'], $sums['write_off'],
            $dueMinor === null ? null : $dueMinor - $settled);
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
     * @param bool $takesOut the adopted payment is a capture of the movement's source that Finance still holds
     *
     * @return list<string>
     */
    public static function actionsOf(string $code, bool $hasCandidates, bool $takesOut = false): array
    {
        return match (true) {
            in_array($code, self::CASH, true) => $takesOut && in_array($code, [self::CASH_REVERSED, self::CASH_DEALLOCATED], true) ? [self::TAKE_OUT, self::SETTLED] : [self::SETTLED],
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

    /**
     * What taking a withdrawn payment out of Finance refunds: the part of its capture Finance still holds. 0 for any other
     * movement, and for a payment that is no capture of the movement's source, such as a linked receipt of the shop.
     */
    private function takeOutMinor(object $row, bool $lock): int
    {
        if (!in_array($row->code, [self::CASH_REVERSED, self::CASH_DEALLOCATED], true) || $row->payment_uuid === null
            || !DB::connection()->getSchemaBuilder()->hasTable('afina_payments')) {
            return 0;
        }

        $query = DB::table('afina_payments')->where('uuid', $row->payment_uuid);
        $payment = ($lock ? $query->lockForUpdate() : $query)->first(['provider', 'connection_id', 'captured_minor', 'refunded_minor']);

        if ($payment === null || $payment->provider !== $row->source || $payment->connection_id !== '') {
            return 0;
        }

        return max(0, min((int) $row->applied_minor, (int) $payment->captured_minor - (int) $payment->refunded_minor));
    }

    /**
     * Refunds what Finance still holds of a withdrawn payment through InternalPayments and closes the review. The movement
     * then counts for no order, so its return to an invoice is new money and its capture is never counted twice.
     */
    private function takeOut(object $row, string $actor, ?string $reason): AdoptionResult
    {
        $payment = DB::table('afina_payments')->where('uuid', $row->payment_uuid)->lockForUpdate()->first();
        $amount = $this->takeOutMinor($row, true);

        try {
            // A fixed reason: the person's own words stay in the ledger's event, not in a payload sent to consumers.
            $this->payments->refund(new InternalRefund((string) $row->source, 'external:' . $row->identity_key . ':out:' . $row->payment_uuid,
                (string) $payment->remote_payment_id, new Money($amount, (string) $row->currency), 'external_money_' . $row->state, null, null,
                substr($actor, 0, 64), 'external:' . $row->uuid));
        } catch (FinanceException $e) {
            throw new ReviewException('Finance could not take the payment out: ' . $e->getMessage());
        }

        $this->event($row, 'taken_out', (int) $row->amount_minor, -(int) $row->applied_minor, null, $actor, $reason);
        $this->update($row, ['applied_minor' => 0, 'commerce_source' => null, 'order_local_type' => null, 'order_local_id' => null, 'payment_uuid' => null]
            + $this->closed());

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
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
            if ($candidate->order->environment !== $movement->environment || $candidate->organization !== $movement->organization
                || $candidate->currency !== $movement->money->currency) {
                continue;
            }

            $verified[$candidate->key()] = $candidate;
            $bound[$candidate->key()] = $this->bound($candidate, $movement);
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

            return count($same) === 1 ? $this->link($row, $target, $same[0], null, null) : $this->hold($row, self::RECORDED);
        }

        $fit = $this->fit($row, $target, $movement->partialAllowed);

        return $fit === null ? $this->adopt($row, $target, null, null) : $this->hold($row, $fit);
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

    /** The movement is a payment Finance has already: it counts once, and that payment is never exported to the connection. */
    private function link(object $row, AdoptionTarget $target, string $paymentId, ?string $actor, ?string $reason): AdoptionResult
    {
        $order = $target->order;
        $money = new Money((int) $row->amount_minor, (string) $row->currency);
        $this->origins->adopted((string) $row->environment, (string) $row->connection_id, (string) $row->organization, $paymentId, (string) $row->kind, (string) $row->remote_id, $order, $money);
        $this->event($row, 'matched', $money->amount_minor, 0, null, $actor, $reason);
        $this->update($row, ['state' => self::ADOPTED, 'applied_minor' => $money->amount_minor, 'commerce_source' => $order->source,
            'order_local_type' => $order->localType, 'order_local_id' => $order->localId, 'payment_uuid' => $paymentId] + $this->closed());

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
    private function bound(AdoptionTarget $target, ExternalMovement $movement): bool
    {
        if ($target->binding === null || $target->binding->connectionId !== $movement->connectionId || $target->binding->environment !== $movement->environment) {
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

    private function adopt(object $row, AdoptionTarget $target, ?string $actor, ?string $reason): AdoptionResult
    {
        $order = $target->order;
        $money = new Money((int) $row->amount_minor, (string) $row->currency);
        $paymentId = null;

        if ($row->kind === ExternalMovement::PAYMENT) {
            // After a take-out the first capture is refunded: money back on the invoice is a capture of its own. A plain
            // read: a locking one takes a gap lock that deadlocks two first adoptions on InnoDB.
            $takenOut = DB::table(self::EVENTS)->where('money_id', $row->id)->where('kind', 'taken_out')->count();
            $reference = 'external:' . $row->identity_key . ($takenOut === 0 ? '' : ':' . ($takenOut + 1));
            $capture = $this->payments->capture(new InternalCapture((string) $row->source, $reference, $money, (string) $row->environment,
                (string) $row->ledger_kind, $order->source, $order->localId, (string) $row->method_code, $order->localType,
                $row->occurred_at === null ? null : Timestamp::format(Carbon::parse((string) $row->occurred_at, 'UTC')), null, null,
                'external:' . $row->uuid));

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
            'order_local_type' => $order->localType, 'order_local_id' => $order->localId, 'payment_uuid' => $paymentId] + $this->closed());

        return $this->result(AdoptionResult::ADOPTED, $this->reload($row));
    }

    /** An adopted movement with another amount or day now. */
    private function corrected(object $row, ExternalMovement $movement): AdoptionResult
    {
        $this->lockOrder($row);
        $amount = $movement->money->amount_minor;

        if ($row->kind === ExternalMovement::PAYMENT) {
            // An amount a person settled is not asked about again when only the day changes.
            $asks = $amount !== (int) $row->amount_minor || $row->code === self::CASH_CHANGED;
            $code = $this->differs($row, $movement, $asks);
            $this->event($row, $this->changeOf($row, $movement), $amount, 0, $movement->evidence, at: $movement->occurredAt);
            $this->update($row, ['amount_minor' => $amount] + $this->days($row, $movement) + ($code === null ? $this->closed() : $this->opened($row, $code)));

            return $this->result($code === null ? AdoptionResult::ADOPTED : AdoptionResult::REVIEW, $this->reload($row));
        }

        $this->event($row, $this->changeOf($row, $movement), $amount, $amount - (int) $row->applied_minor, $movement->evidence, at: $movement->occurredAt);
        $this->update($row, ['amount_minor' => $amount, 'applied_minor' => $amount] + $this->days($row, $movement));

        return $this->result(AdoptionResult::CHANGED, $this->reload($row));
    }

    /** A reversed or deallocated movement shows up on the invoice again. */
    private function returned(object $row, ExternalMovement $movement): AdoptionResult
    {
        if ($row->order_local_id === null) {
            $this->update($row, ['state' => self::REVIEW]);

            return $this->classify($this->refresh($this->reload($row), $movement), $movement);
        }

        $this->lockOrder($row);

        $amount = $movement->money->amount_minor;

        if ($row->kind === ExternalMovement::PAYMENT) {
            // Finance holds the capture: back at any other amount or day, the payment still differs from it.
            $code = $this->differs($row, $movement, true);
            $this->event($row, 'restored', $amount, 0, $movement->evidence, at: $movement->occurredAt);
            $this->update($row, ['state' => self::ADOPTED, 'amount_minor' => $amount] + $this->days($row, $movement)
                + ($code === null ? $this->closed() : $this->opened($row, $code)));

            return $this->result($code === null ? AdoptionResult::ADOPTED : AdoptionResult::REVIEW, $this->reload($row));
        }

        $this->event($row, 'restored', $amount, $amount, $movement->evidence, at: $movement->occurredAt);
        $this->update($row, ['state' => self::ADOPTED, 'amount_minor' => $amount, 'applied_minor' => $amount] + $this->days($row, $movement));

        return $this->result(AdoptionResult::ADOPTED, $this->reload($row));
    }

    /** A declined or own movement with another amount or day: recorded, it still does not count. */
    private function noted(object $row, ExternalMovement $movement): AdoptionResult
    {
        $this->event($row, $this->changeOf($row, $movement), $movement->money->amount_minor, 0, $movement->evidence, at: $movement->occurredAt);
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

        $day = self::day($movement->occurredAt) ?? self::day($this->shownAt($row));

        return $day === self::day($row->occurred_at) || $day === self::day($row->settled_occurred_at) ? null : self::CASH_REDATED;
    }

    /** The event of a change: `corrected` for the amount, with or without the day, `redated` for the day alone. */
    private function changeOf(object $row, ExternalMovement $movement): string
    {
        return $movement->money->amount_minor === (int) $row->amount_minor ? 'redated' : 'corrected';
    }

    /** The calendar day (UTC) of a stored or reported time; null when unknown. */
    private static function day(?string $time): ?string
    {
        return $time === null ? null : Carbon::parse($time, 'UTC')->format('Y-m-d');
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

    /**
     * The day a movement was adopted with and the one the service shows now; null when they are the same or unknown.
     *
     * @return array{0: string, 1: string}|null
     */
    public function daysOf(object $row): ?array
    {
        $adopted = self::day($row->occurred_at);
        $shown = self::day($row->reported_occurred_at ?? null);

        return $adopted === null || $shown === null || $adopted === $shown ? null : [$adopted, $shown];
    }

    /** Whether the service shows another day than last time. A report without a day, or of another hour, says nothing new. */
    private function redated(object $row, ExternalMovement $movement): bool
    {
        return $this->dated() && $movement->occurredAt !== null && self::day($movement->occurredAt) !== self::day($this->shownAt($row));
    }

    /**
     * What the row keeps of a newly reported day. What a person settled was the day before it.
     *
     * @return array<string, string|null>
     */
    private function days(object $row, ExternalMovement $movement): array
    {
        return $this->redated($row, $movement) ? ['reported_occurred_at' => self::stored((string) $movement->occurredAt), 'settled_occurred_at' => null] : [];
    }

    /** A movement recorded without a day takes the first one reported as its own, quietly: later days are compared with it. */
    private function firstDay(object $row, ExternalMovement $movement): object
    {
        if ($row->occurred_at !== null || $movement->occurredAt === null || !$this->dated()) {
            return $row;
        }

        $this->update($row, ['occurred_at' => self::stored($movement->occurredAt)]);

        return $this->reload($row);
    }

    private function hold(object $row, string $code): AdoptionResult
    {
        $this->update($row, ['state' => self::REVIEW] + $this->opened($row, $code));

        return $this->result(AdoptionResult::REVIEW, $this->reload($row));
    }

    /** What a decision rests on: a change of it makes a page shown before stale. */
    private static function shownBy(object $row): string
    {
        return implode('|', [$row->code, $row->candidates, $row->amount_minor, self::day($row->occurred_at)]);
    }

    /**
     * Opens the review or keeps it: a new code, other candidates, another amount or another day to adopt with raise the
     * revision, so a page shown before is refused.
     *
     * @return array<string, mixed>
     */
    private function opened(object $row, string $code): array
    {
        $fresh = DB::table(self::TABLE)->where('id', $row->id)->first(['code', 'candidates', 'amount_minor', 'occurred_at', 'opened_at']);
        $shown = (string) ($row->shown ?? '');
        $same = $shown !== '' && $fresh->code === $code && $shown === self::shownBy($fresh);

        return $same ? [] : ['code' => $code, 'revision' => (int) $row->revision + 1, 'opened_at' => $fresh->opened_at ?? Carbon::now()];
    }

    /** @return array<string, mixed> */
    private function closed(): array
    {
        return ['code' => null, 'opened_at' => null, 'candidates' => null];
    }

    private function refresh(object $row, ExternalMovement $movement): object
    {
        // What the open review showed, to tell whether the recheck changed it.
        $shown = $row->code === null ? '' : self::shownBy($row);
        $row = $this->firstDay($row, $movement);
        $redated = $this->redated($row, $movement);

        if ($redated || (int) $row->amount_minor !== $movement->money->amount_minor) {
            $this->event($row, $this->changeOf($row, $movement), $movement->money->amount_minor, 0, $movement->evidence, at: $movement->occurredAt);
        }

        // Finance does not have it yet, or not any more: it is adopted with the day the service shows now.
        $days = $this->dated() ? ['occurred_at' => $redated ? self::stored((string) $movement->occurredAt) : $this->shownAt($row),
            'reported_occurred_at' => null, 'settled_occurred_at' => null] : [];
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
            DB::transaction(static fn () => DB::table(self::TABLE)->insert($counter + [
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
                'occurred_at' => $movement->occurredAt === null ? null : self::stored($movement->occurredAt),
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

    private function event(object $row, string $kind, int $amount, int $delta, ?string $evidence = null, ?string $actor = null, ?string $reason = null,
        ?string $at = null): void
    {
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
        ] + ($this->dated() ? ['occurred_at' => $at === null ? $this->shownAt($row) : self::stored($at)] : []));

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
