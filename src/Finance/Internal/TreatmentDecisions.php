<?php

namespace Elcreator\aFina\Finance\Internal;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Events\PaymentTreatmentDecided;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\TransactionJournal;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Review\TakesProposals;
use Elcreator\aFina\Security\Actor;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Support\Facades\DB;

/**
 * The treatment of internal captures whose source did not know it. Such a capture opens one question per payment
 * (Payments\TreatmentReviews); a person or the source answers it once. The journal row and its PaymentCaptured keep what the
 * source said then; the decision has its own row and its own event (PaymentTreatmentDecided).
 *
 * The first decision stays: a consumer may have booked the payment by it. For the same reason an agent decides none; it may
 * propose one to the person.
 */
final class TreatmentDecisions
{
    public const TABLE = 'afina_payment_treatments';

    public const PERSON = 'person';
    public const SOURCE = 'source';

    /** What can be decided. */
    public const TREATMENTS = ['multi_purpose', 'single_purpose', 'promotional', 'customer_credit'];

    public function __construct(private EventPublisher $publisher)
    {
    }

    public static function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /** The role that goes with a known treatment: nothing was paid for a promotional voucher, so its use lowers the price. */
    public static function role(string $voucherTreatment): string
    {
        return $voucherTreatment === 'promotional' ? CaptureTreatment::DISCOUNT : CaptureTreatment::PAYMENT;
    }

    /** @internal Opens the question about a capture just recorded; before the migration ran its backfill does. */
    public static function ask(int $paymentId, \DateTimeInterface $at): void
    {
        self::installed() && DB::table(self::TABLE)->insert(['payment_id' => $paymentId, 'asked_at' => Carbon::instance($at)->utc()->format('Y-m-d H:i:s.v')]);
    }

    /**
     * Decides the treatment of a capture that waits for one, in the caller's transaction or its own. A repeat returns the
     * first decision.
     *
     * @param string $paymentId the public uuid
     * @param string $voucherTreatment one of TREATMENTS
     * @param string $by PERSON or SOURCE
     * @param string $reason empty when none was given
     * @throws TreatmentNeedsPerson when the actor is an agent, whoever it acts for
     * @throws TreatmentAlreadyDecided when another treatment is in force
     * @throws FinanceException for an unknown payment or one that waits for no treatment
     */
    public function decide(string $paymentId, string $voucherTreatment, string $by, string $actor, string $reason = ''): TreatmentDecisionResult
    {
        return $this->record($paymentId, $voucherTreatment, $by, $actor, $reason, null);
    }

    /**
     * A connector hands over what a person decided earlier in its own mapping, so nobody is asked again. Published like any
     * decision of a person: a connector that has booked the payment by that mapping must not book it again on
     * PaymentTreatmentDecided. The same treatment again returns a duplicate, and the first decision and its origin stay.
     *
     * @param string $paymentId the public uuid
     * @param string $voucherTreatment one of TREATMENTS
     * @param string $actor who decided it then, such as `manager:5`; one that is not known cannot be handed over
     * @param string $from where it was decided, such as `azoho azoho.voucher_treatment:813`; no customer data
     * @throws TreatmentNeedsPerson when an agent decided it, or nobody knows who did
     * @throws TreatmentAlreadyDecided when another treatment is in force; nothing changes
     * @throws FinanceException for an unknown payment or one that waits for no treatment
     */
    public function handOver(string $paymentId, string $voucherTreatment, string $actor, string $from, string $reason = ''): TreatmentDecisionResult
    {
        if (trim($actor) === '') {
            throw new TreatmentNeedsPerson('Only a decision of a known person is handed over; leave the question to the Reviews tab.');
        }

        if (trim($from) === '') {
            throw new FinanceException('A decision is handed over with where it was made.');
        }

        if (!self::upToDate()) {
            throw new FinanceException('The origin of a decision has no column yet; run the aFina migrations.');
        }

        return $this->record($paymentId, $voucherTreatment, self::PERSON, $actor, $reason, self::clean($from, 500));
    }

    /**
     * Keeps a proposal beside the open question, in place of the one before. It decides nothing and publishes nothing.
     *
     * @param string $paymentId the public uuid
     * @param string $voucherTreatment one of TREATMENTS
     * @param string $reason what it rests on, at most TakesProposals::MAX_REASON bytes
     * @throws TreatmentAlreadyDecided when a treatment is in force, the same one too
     * @throws FinanceException for an unknown payment, one that waits for no treatment, or a proposal without a reason
     */
    public function propose(string $paymentId, string $voucherTreatment, string $actor, string $reason): void
    {
        self::known($voucherTreatment);
        $reason = self::clean($reason, null);

        if (trim($actor) === '' || $reason === '' || strlen($reason) > TakesProposals::MAX_REASON) {
            throw new FinanceException('A proposal names who makes it and gives a reason of at most ' . TakesProposals::MAX_REASON . ' bytes.');
        }

        if (!self::upToDate()) {
            throw new FinanceException('A proposal cannot be kept yet; run the aFina migrations.');
        }

        DB::transaction(function () use ($paymentId, $voucherTreatment, $actor, $reason): void {
            [$payment, , $captured] = self::capture($paymentId);
            $question = $captured->role === CaptureTreatment::REVIEW ? self::question($payment) : null;

            if ($question === null || $question->voucher_treatment !== null) {
                throw new TreatmentAlreadyDecided($question === null ? $captured : self::inForce($captured, $question));
            }

            DB::table(self::TABLE)->where('id', $question->id)->update([
                'proposed_treatment' => $voucherTreatment,
                'proposed_by' => self::clean($actor, 191),
                'proposed_reason' => SecretMask::redact($reason, TakesProposals::MAX_REASON),
                'proposed_at' => Carbon::now()->utc()->format('Y-m-d H:i:s.v'),
            ]);
        });
    }

    private function record(string $paymentId, string $voucherTreatment, string $by, string $actor, string $reason, ?string $from): TreatmentDecisionResult
    {
        if (Actor::isAgent($actor)) {
            throw new TreatmentNeedsPerson('Only a person decides a voucher treatment, as it cannot be changed later; an agent may propose one.');
        }

        self::known($voucherTreatment);

        if ($this->publisher instanceof OutboxPublisher && !$this->publisher->joins(DB::connection())) {
            throw new FinanceException('The outbox uses another database connection, so the decision could not commit with its event.');
        }

        return DB::transaction(function () use ($paymentId, $voucherTreatment, $by, $actor, $reason, $from): TreatmentDecisionResult {
            [$payment, $capture, $captured] = self::capture($paymentId);
            $decided = new CaptureTreatment(self::role($voucherTreatment), $voucherTreatment, $captured->movementRef);

            if ($captured->role !== CaptureTreatment::REVIEW) {
                return $captured->voucherTreatment === $voucherTreatment ? new TreatmentDecisionResult(InternalPayments::DUPLICATE, $paymentId, $captured, null)
                    : throw new TreatmentAlreadyDecided($captured);
            }

            $question = self::question($payment);

            if ($question->voucher_treatment !== null) {
                return $question->voucher_treatment === $voucherTreatment
                    ? new TreatmentDecisionResult(InternalPayments::DUPLICATE, $paymentId, $decided, (string) $question->event_id)
                    : throw new TreatmentAlreadyDecided(self::inForce($captured, $question));
            }

            $now = Carbon::now()->utc();
            $event = PaymentTreatmentDecided::event($payment, $capture, $decided, $by, $now);
            DB::table(self::TABLE)->where('id', $question->id)->update([
                'voucher_treatment' => $voucherTreatment,
                'decided_by' => $by,
                'actor' => $actor === '' ? null : mb_substr($actor, 0, 191),
                'reason' => $reason === '' ? null : mb_substr($reason, 0, 500),
                'event_id' => $event->event_id,
                'decided_at' => $now->format('Y-m-d H:i:s.v'),
            ] + ($from === null ? [] : ['handed_over_from' => $from]));
            $this->publisher->publish($event);

            return new TreatmentDecisionResult(InternalPayments::APPLIED, $paymentId, $decided, $event->event_id);
        });
    }

    /** The columns of proposals and handed over decisions came with a later migration than the table. */
    private static function upToDate(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasColumn(self::TABLE, 'handed_over_from');
    }

    private static function known(string $voucherTreatment): void
    {
        if (!in_array($voucherTreatment, self::TREATMENTS, true)) {
            throw new FinanceException('A voucher treatment is decided as one of ' . implode(', ', self::TREATMENTS) . '.');
        }
    }

    /** @return array{object, object, CaptureTreatment} the payment, its locked capture and what the source said */
    private static function capture(string $paymentId): array
    {
        $payment = DB::table('afina_payments')->where('uuid', $paymentId)->first();
        $capture = $payment === null || $payment->connection_id !== '' ? null
            : TransactionJournal::findFor($payment, (string) $payment->remote_payment_id, FactKind::CAPTURE, true);
        $captured = $capture === null ? null : self::captured($capture->metadata);

        return $captured === null ? throw new FinanceException('This payment has no voucher treatment to decide.') : [$payment, $capture, $captured];
    }

    private static function question(object $payment): object
    {
        return (self::installed() ? DB::table(self::TABLE)->where('payment_id', $payment->id)->lockForUpdate()->first() : null)
            ?? throw new FinanceException('The question about this payment is not recorded; run the aFina migrations.');
    }

    /** What every database takes as text: PostgreSQL refuses NUL bytes and broken UTF-8. */
    private static function clean(string $text, ?int $max): string
    {
        return mb_substr(trim(str_replace("\0", '', mb_scrub($text, 'UTF-8'))), 0, $max);
    }

    /**
     * @internal The treatments in force of payments, for Payments\PaymentQueries.
     *
     * @param list<int> $paymentIds afina_payments.id of internal payments
     * @return array<int, array{treatment: CaptureTreatment, decided_at: string|null}> none for a capture without a treatment
     */
    public static function ofPayments(array $paymentIds, ?string $connection = null): array
    {
        if ($paymentIds === []) {
            return [];
        }

        $db = DB::connection($connection);
        $found = [];

        foreach ($db->table('afina_transactions')->whereIn('payment_id', $paymentIds)->where('type', FactKind::CAPTURE->value)->get(['payment_id', 'metadata']) as $row) {
            $treatment = self::captured($row->metadata);

            if ($treatment !== null) {
                $found[(int) $row->payment_id] = ['treatment' => $treatment, 'decided_at' => null];
            }
        }

        $open = array_keys(array_filter($found, static fn (array $of) => $of['treatment']->role === CaptureTreatment::REVIEW));

        if ($open !== [] && $db->getSchemaBuilder()->hasTable(self::TABLE)) {
            foreach ($db->table(self::TABLE)->whereIn('payment_id', $open)->whereNotNull('voucher_treatment')->get() as $row) {
                $found[(int) $row->payment_id] = ['treatment' => self::inForce($found[(int) $row->payment_id]['treatment'], $row), 'decided_at' => (string) $row->decided_at];
            }
        }

        return $found;
    }

    /**
     * @internal Whether the money of a payment lowers the price of its order (role `discount`) by the treatment in force now,
     * for External\ExternalMoneyLedger. Call it with the payment read under the lock of its order's money.
     *
     * @param object $payment an afina_payments row: id, connection_id, provider, account_key, environment, remote_payment_id
     */
    public static function isDiscount(object $payment): bool
    {
        if ($payment->connection_id !== '' || $payment->remote_payment_id === null) {
            return false;
        }

        // A capture never changes, so a plain read is right once it finds the row; an older snapshot (MySQL) may miss it.
        $find = static fn (bool $lock) => TransactionJournal::findFor($payment, (string) $payment->remote_payment_id, FactKind::CAPTURE, $lock);
        $captured = self::captured(($find(false) ?? $find(true))?->metadata);

        if ($captured?->role !== CaptureTreatment::REVIEW || !self::installed()) {
            return $captured?->role === CaptureTreatment::DISCOUNT;
        }

        $decided = DB::table(self::TABLE)->where('payment_id', $payment->id)->sharedLock()->value('voucher_treatment');

        return $decided !== null && self::role((string) $decided) === CaptureTreatment::DISCOUNT;
    }

    /** What the source said when it took the money. */
    public static function captured(mixed $metadata): ?CaptureTreatment
    {
        $metadata = is_string($metadata) ? json_decode($metadata, true) : null;

        return is_array($metadata) ? CaptureTreatment::fromArray($metadata['treatment'] ?? null) : null;
    }

    private static function inForce(CaptureTreatment $captured, object $decision): CaptureTreatment
    {
        $treatment = (string) $decision->voucher_treatment;

        return new CaptureTreatment(self::role($treatment), $treatment, $captured->movementRef);
    }
}
