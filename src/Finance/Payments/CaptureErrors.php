<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Review source `capture_error`: a payment whose capture answer could not be recorded (`afina_payments.capture_error`,
 * such as capture_fact_conflict), so neither the capture sweep nor an approval captures it any more. Each new error
 * (from none, or another code) stamps `capture_error_at` and its seconds, counts `capture_error_seq` and clears the review stamp, so
 * a closed review opens again; the same code written again (a later lookup) changes nothing.
 */
final class CaptureErrors implements ReviewSource
{
    public const KEY = 'capture_error';
    /** Separates the payment uuid from the error counter in a review id: `<uuid>@<seq>`. */
    public const SEEN = '@';

    public function __construct(private ?Translator $translator = null)
    {
    }

    /**
     * Stops the payment(s) $payment selects with $code, as one statement so a review decision cannot fall between the
     * review stamps and the code. Returns the rows changed.
     */
    public static function store(Builder $payment, string $code): int
    {
        $code = substr($code, 0, 64);
        $pdo = $payment->getConnection()->getPdo();
        $now = Carbon::now();
        $new = '(capture_error IS NULL OR capture_error <> ' . $pdo->quote($code) . ')';
        $case = static fn (string $then, string $column) => DB::raw("CASE WHEN $new THEN $then ELSE $column END");

        $stamp = [];

        foreach (RowTimes::at('afina_payments', 'capture_error_at', $now) as $column => $value) {
            $stamp[$column] = $case(is_int($value) ? (string) $value : $pdo->quote($value->format($payment->getGrammar()->getDateFormat())), $column);
        }

        // capture_error comes last: MySQL evaluates SET left to right, so the CASEs must still see the old code.
        return $payment->update($stamp + [
            'capture_error_seq' => $case('capture_error_seq + 1', 'capture_error_seq'),
            'capture_error_reviewed_at' => $case('NULL', 'capture_error_reviewed_at'),
            'capture_due_at' => null,
            'updated_at' => $now,
            'capture_error' => $code,
        ]);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_capture_error';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->query()->when($since !== null, static fn ($q) => RowTimes::since($q, 'afina_payments', 'capture_error_at', $since))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        return RowTimes::oldestFirst($this->query(), 'afina_payments', 'capture_error_at')
            ->when(isset($filters['code']), static fn ($q) => $q->where('capture_error', $filters['code']))
            ->orderBy('id')->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)
            ->get()->map(fn ($p) => $this->item($p))->all();
    }

    /**
     * Retries: clears capture_error and makes the status lookup due at once, and the capture sweep too when an
     * approval was recorded, a capture was started or the provider could not capture at all. A capture answer the
     * operation stored is journaled again, so this helps once the cause (such as another payment's journal) is fixed;
     * otherwise the payment stops anew and the review opens again.
     */
    public function resolve(string $id, string $actor, string $reason): void
    {
        DB::transaction(function () use ($id, $actor, $reason) {
            $code = DB::table('afina_payments')->where('uuid', explode(self::SEEN, $id, 2)[0])->value('capture_error');
            $payment = $this->close('retried', $id, $actor, $reason, ['capture_error' => null] + RowTimes::at('afina_payments', 'capture_error_at', null), $code);

            if (!in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::PARTIALLY_CAPTURED], true)) {
                return;
            }

            $now = Carbon::now();
            // A capture is owed once approved or once one was started (the return route starts one without an approval
            // fact); capture_unsupported is only written by a capture try, which may have stopped before any operation.
            $owed = (int) $payment->capture_approvals > 0 || $code === 'capture_unsupported' || DB::table('afina_operations')
                ->where('scope', ApprovalCaptures::SCOPE)->where('target', 'payment:' . $payment->uuid)->exists();
            // Only while no newer error stopped the payment again since the decision.
            DB::table('afina_payments')->where('id', $payment->id)->whereNull('capture_error')
                ->where('capture_error_seq', $payment->capture_error_seq)->update(['poll_next_at' => $now]
                + ($owed ? ['capture_due_at' => $now, 'capture_attempts' => 0, 'capture_not_approved' => 0] : []));
        }, 3);
    }

    /** Leaves the payment stopped as it is. */
    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close('dismissed', $id, $actor, $reason);
    }

    private function close(string $how, string $id, string $actor, string $reason, array $extra = [], ?string $code = null): object
    {
        if (trim($reason) === '') {
            throw new ReviewException('A capture error decision needs a reason.');
        }

        // The id carries the error counter the operator saw: a decision made before a newer error closes nothing.
        [$uuid, $seen] = str_contains($id, self::SEEN) ? explode(self::SEEN, $id, 2) : [$id, ''];
        $now = Carbon::now();
        // One conditional update: of two operators closing it at once, only one wins.
        $closed = ctype_digit($seen) ? $this->query()->where('uuid', $uuid)->where('capture_error_seq', (int) $seen)
            ->when($code !== null, static fn ($q) => $q->where('capture_error', $code))->update($extra + [
            'capture_error_reviewed_at' => $now,
            'capture_error_reviewed_by' => mb_substr($actor, 0, 191),
            'capture_error_review' => $how,
            'capture_error_review_reason' => mb_substr($reason, 0, 2000),
            'updated_at' => $now,
        ]) : 0;

        if ($closed !== 1) {
            throw new ReviewException('Capture error review ' . mb_substr($id, 0, 64) . ' is unknown, not open or changed by a newer error.');
        }

        return DB::table('afina_payments')->where('uuid', $uuid)->first();
    }

    private function query()
    {
        return DB::table('afina_payments')->whereNotNull('capture_error')->whereNull('capture_error_reviewed_at');
    }

    private function item(object $p): ReviewItem
    {
        $code = (string) $p->capture_error;
        $exponent = CurrencyTable::exponent((string) $p->currency) ?? 2;
        $money = number_format((int) $p->amount_minor / (10 ** $exponent), $exponent, '.', '') . ' ' . $p->currency;
        $why = $this->text('review_capture_error_code_' . $code, [], '')
            ?: $this->text('review_capture_error_code_other', ['code' => $code], 'the provider\'s answer could not be recorded (:code)');

        return new ReviewItem(
            $p->uuid . self::SEEN . (int) $p->capture_error_seq,
            $code,
            $p->order_local_id === '' ? 'payment:' . $p->uuid : 'order:' . $p->order_local_id,
            EventTime::told($p, 'capture_error_at') ?? Carbon::parse((string) $p->updated_at),
            $this->text('review_capture_error_title', ['amount' => $money, 'reason' => $why], 'A capture of :amount was not recorded: :reason'),
            $this->text('review_capture_error_remedy', [],
                'Check the payment at the provider. Resolve retries the capture and the status lookup once the cause is fixed; dismiss leaves the payment stopped.'),
            [
                'payment' => (string) $p->uuid,
                'connection' => (string) $p->connection_id,
                'provider' => (string) $p->provider,
                'environment' => (string) $p->environment,
                'remote_payment_id' => $p->remote_payment_id === null ? null : (string) $p->remote_payment_id,
                'status' => (string) $p->status,
                'amount_minor' => (int) $p->amount_minor,
                'captured_minor' => (int) $p->captured_minor,
                'currency' => (string) $p->currency,
                'capture_error' => $code,
            ],
        );
    }

    private function text(string $key, array $replace, string $fallback): string
    {
        $full = 'aFina::global.' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return strtr($fallback, array_combine(array_map(static fn ($k) => ':' . $k, array_keys($replace)), array_values($replace)) ?: []);
    }
}
