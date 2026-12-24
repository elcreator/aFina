<?php

namespace Elcreator\aFina\Finance\Internal;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Events\PaymentTreatmentDecided;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\TransactionJournal;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;

/**
 * The treatment of internal captures whose source did not know it. Such a capture opens one question per payment
 * (Payments\TreatmentReviews); a person or the source answers it once. The journal row and its PaymentCaptured keep what the
 * source said then; the decision has its own row and its own event (PaymentTreatmentDecided).
 *
 * The first decision stays: a consumer may have booked the payment by it.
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
     * @throws TreatmentAlreadyDecided when another treatment is in force
     * @throws FinanceException for an unknown payment or one that waits for no treatment
     */
    public function decide(string $paymentId, string $voucherTreatment, string $by, string $actor, string $reason = ''): TreatmentDecisionResult
    {
        if (!in_array($voucherTreatment, self::TREATMENTS, true)) {
            throw new FinanceException('A voucher treatment is decided as one of ' . implode(', ', self::TREATMENTS) . '.');
        }

        if ($this->publisher instanceof OutboxPublisher && !$this->publisher->joins(DB::connection())) {
            throw new FinanceException('The outbox uses another database connection, so the decision could not commit with its event.');
        }

        return DB::transaction(function () use ($paymentId, $voucherTreatment, $by, $actor, $reason): TreatmentDecisionResult {
            $payment = DB::table('afina_payments')->where('uuid', $paymentId)->first();
            $capture = $payment === null || $payment->connection_id !== '' ? null
                : TransactionJournal::findFor($payment, (string) $payment->remote_payment_id, FactKind::CAPTURE, true);
            $captured = $capture === null ? null : self::captured($capture->metadata);

            if ($captured === null) {
                throw new FinanceException('This payment has no voucher treatment to decide.');
            }

            $decided = new CaptureTreatment(self::role($voucherTreatment), $voucherTreatment, $captured->movementRef);

            if ($captured->role !== CaptureTreatment::REVIEW) {
                return $captured->voucherTreatment === $voucherTreatment ? new TreatmentDecisionResult(InternalPayments::DUPLICATE, $paymentId, $captured, null)
                    : throw new TreatmentAlreadyDecided($captured);
            }

            $question = self::installed() ? DB::table(self::TABLE)->where('payment_id', $payment->id)->lockForUpdate()->first() : null;

            if ($question === null) {
                throw new FinanceException('The question about this payment is not recorded; run the aFina migrations.');
            }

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
            ]);
            $this->publisher->publish($event);

            return new TreatmentDecisionResult(InternalPayments::APPLIED, $paymentId, $decided, $event->event_id);
        });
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
