<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * Review source `capture_error`: a payment whose capture answer could not be recorded (`afina_payments.capture_error`,
 * such as capture_fact_conflict), so neither the capture sweep nor an approval captures it any more. Each new error
 * (from none, or another code) stamps `capture_error_at`, counts `capture_error_seq` and clears the review stamp, so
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

    /** Called right before a writer stores $code as the payment's capture_error. */
    public static function opened(int|string $paymentId, string $code): void
    {
        $code = substr($code, 0, 64);
        DB::table('afina_payments')->where('id', $paymentId)
            ->where(static fn ($q) => $q->whereNull('capture_error')->orWhere('capture_error', '<>', $code))
            ->update(['capture_error_at' => Carbon::now(), 'capture_error_seq' => DB::raw('capture_error_seq + 1'), 'capture_error_reviewed_at' => null]);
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
        return $this->query()->when($since !== null, static fn ($q) => $q->where('capture_error_at', '>=', Carbon::instance($since)))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        return $this->query()->when(isset($filters['code']), static fn ($q) => $q->where('capture_error', $filters['code']))
            ->orderBy('capture_error_at')->orderBy('id')->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)
            ->get()->map(fn ($p) => $this->item($p))->all();
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('Not supported yet.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('Not supported yet.');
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
            Carbon::parse((string) ($p->capture_error_at ?? $p->updated_at)),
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
