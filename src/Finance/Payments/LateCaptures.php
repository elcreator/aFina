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
use Illuminate\Support\Facades\DB;

/**
 * Review source `late_capture`: money captured for a payment that had failed (expired, canceled, declined or replaced
 * by a newer attempt), so its order may be paid twice. The journal stamps `afina_payments.late_captured_at` on each
 * such capture and clears its review stamp, so a review closed by resolve or dismiss opens again on a later capture.
 */
final class LateCaptures implements ReviewSource
{
    public const KEY = 'late_capture';
    public const AFTER_REPLACE = 'captured_after_replace';
    public const AFTER_FAILURE = 'captured_after_failure';
    /** Separates the payment uuid from the captured amount in a review id: `<uuid>@<captured_minor>`. */
    public const SEEN = '@';

    public function __construct(private ?Translator $translator = null)
    {
    }

    /** Whether a newer attempt of the payment's intent exists. */
    public static function replaced(object $payment): bool
    {
        $key = (string) $payment->create_operation_key;

        if ($key === '') {
            return false;
        }

        $intent = str_contains($key, PaymentInitiator::ATTEMPT) ? substr($key, 0, (int) strpos($key, PaymentInitiator::ATTEMPT)) : $key;

        return DB::table('afina_payments')->where('id', '>', $payment->id)
            ->where('create_operation_key', 'like', $intent . PaymentInitiator::ATTEMPT . '%')->exists();
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_late_capture';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->query()->when($since !== null, static fn ($q) => RowTimes::since($q, 'afina_payments', 'late_captured_at', $since))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        $code = $filters['code'] ?? null;

        if ($code !== null && $code !== self::AFTER_REPLACE && $code !== self::AFTER_FAILURE) {
            return [];
        }

        $items = [];
        $skip = (max(1, $page) - 1) * self::PAGE_SIZE;

        // The code depends on later attempts, so a code filter is applied while reading in chunks.
        RowTimes::oldestFirst($this->query(), 'afina_payments', 'late_captured_at')->orderBy('id')->chunk(200, function ($rows) use (&$items, &$skip, $code) {
            foreach ($rows as $p) {
                $item = $this->item($p);

                if ($code !== null && $item->code !== $code) {
                    continue;
                }

                if ($skip > 0) {
                    $skip--;
                    continue;
                }

                $items[] = $item;

                if (count($items) >= self::PAGE_SIZE) {
                    return false;
                }
            }

            return true;
        });

        return $items;
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->close('resolved', $id, $actor, $reason);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close('dismissed', $id, $actor, $reason);
    }

    private function close(string $how, string $id, string $actor, string $reason): void
    {
        // The id carries the captured amount the operator saw: a decision made before a later capture closes nothing.
        [$uuid, $seen] = str_contains($id, self::SEEN) ? explode(self::SEEN, $id, 2) : [$id, ''];
        // One conditional update: of two operators closing it at once, only one wins.
        $closed = ctype_digit($seen) ? $this->query()->where('uuid', $uuid)->where('captured_minor', (int) $seen)->update(RowTimes::at('afina_payments', 'late_capture_reviewed_at', Carbon::now()) + [
            'late_capture_reviewed_by' => mb_substr($actor, 0, 191),
            'late_capture_review' => $how,
            'late_capture_review_reason' => mb_substr($reason, 0, 2000),
        ]) : 0;

        if ($closed !== 1) {
            throw new ReviewException('Late capture review ' . mb_substr($id, 0, 64) . ' is unknown, not open or changed by a later capture.');
        }
    }

    private function query()
    {
        return DB::table('afina_payments')->whereNotNull('late_captured_at')->whereNull('late_capture_reviewed_at');
    }

    private function item(object $p): ReviewItem
    {
        $replaced = self::replaced($p);
        $order = $p->order_local_id === '' ? null : trim($p->commerce_source . ' ' . $p->order_local_type . ' ' . $p->order_local_id);
        $exponent = CurrencyTable::exponent((string) $p->currency) ?? 2;
        $money = number_format((int) $p->captured_minor / (10 ** $exponent), $exponent, '.', '') . ' ' . $p->currency;

        return new ReviewItem(
            $p->uuid . self::SEEN . (int) $p->captured_minor,
            $replaced ? self::AFTER_REPLACE : self::AFTER_FAILURE,
            $p->order_local_id === '' ? 'payment:' . $p->uuid : 'order:' . $p->order_local_id,
            EventTime::told($p, 'late_captured_at'),
            $this->text($replaced ? 'review_late_capture_replaced' : 'review_late_capture_failed', ['amount' => $money],
                $replaced ? 'Money arrived for a replaced payment attempt: :amount' : 'Money arrived for a failed payment: :amount'),
            $this->text('review_late_capture_remedy', [],
                'Check the order at the provider. If it is paid twice, refund one payment; then resolve this review with what you did.'),
            [
                'payment' => (string) $p->uuid,
                'order' => $order,
                'provider' => (string) $p->provider,
                'environment' => (string) $p->environment,
                'remote_payment_id' => $p->remote_payment_id === null ? null : (string) $p->remote_payment_id,
                'failure_outcome' => $p->failure_outcome === null ? null : (string) $p->failure_outcome,
                'captured_minor' => (int) $p->captured_minor,
                'refunded_minor' => (int) $p->refunded_minor,
                'currency' => (string) $p->currency,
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
