<?php

namespace Elcreator\aFina\Finance\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Support\ReceiptTimes;
use Illuminate\Support\Facades\DB;

/**
 * What an operator does with quarantined webhook receipts (`afina:finance-receipts --list|--replay|--dismiss`):
 *
 * - list them with metadata only: never the notification, the payment or the customer;
 * - replay one: it is processed again at once, as a provider retry would be. Facts are deduplicated by the journal,
 *   so a replay never records money twice; a receipt for another environment or account (`binding_mismatch`) is
 *   never replayed, nor one that waits for its connection's account to be bound (`awaiting_binding`, PrebindReceipts);
 * - dismiss one: closed without processing, with who, when and why. The receipt and its payload are kept.
 *
 * Both act only on a receipt that is quarantined when the change is written, so a repeated or concurrent call
 * changes nothing and is refused.
 */
final class ReceiptQuarantine
{
    /** Codes that are never processed: the notification is verified, but not for this connection. */
    public const NOT_REPLAYABLE = ['binding_mismatch'];

    private const TABLE = ReceiptProcessor::TABLE;

    public function __construct(private ReceiptProcessor $processor)
    {
    }

    /** The most receipts one page lists. */
    public const MAX_LIMIT = 500;

    /**
     * Quarantined receipts by id, oldest first, one page after the receipt id $after (0: from the start); with
     * $withDismissed, dismissed ones too. Keyset paging: pass `next_after` back until it is null, so a receipt that
     * arrives or leaves meanwhile never shifts another one off the pages.
     *
     * @param int $limit 1 to MAX_LIMIT
     * @return array{receipts: list<array{id: int, connection_id: string, provider: string, environment: string, event_type: string,
     *     provider_event_id: string, status: string, code: ?string, attempts: int, replays: int, received_at: ?string,
     *     quarantined_at: ?string, dismissed_at: ?string, dismissed_by: ?string, dismiss_reason: ?string, zone: ?string, zone_from: ?string}>, next_after: ?int} times in UTC
     */
    public function list(int $limit = 100, int $after = 0, bool $withDismissed = false): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $rows = DB::table(self::TABLE)
            ->whereIn('status', $withDismissed ? [ReceiptProcessor::QUARANTINED, ReceiptProcessor::DISMISSED] : [ReceiptProcessor::QUARANTINED])
            ->where('id', '>', max(0, $after))
            ->orderBy('id')->limit($limit + 1)
            ->get(['id', 'connection_id', 'provider', 'environment', 'event_type', 'provider_event_id', 'status', 'last_error_code', 'attempts', 'replays',
                'received_at', 'quarantined_at', 'updated_at', 'dismissed_at', 'dismissed_by', 'dismiss_reason', ...ReceiptTimes::columns()])
            ->map(static fn (object $r) => [
                'id' => (int) $r->id,
                'connection_id' => (string) $r->connection_id,
                'provider' => (string) $r->provider,
                'environment' => (string) $r->environment,
                'event_type' => (string) $r->event_type,
                'provider_event_id' => (string) $r->provider_event_id,
                'status' => (string) $r->status,
                'code' => $r->last_error_code === null ? null : (string) $r->last_error_code,
                'attempts' => (int) $r->attempts,
                'replays' => (int) $r->replays,
                'received_at' => self::time($r, 'received_at'),
                // Receipts quarantined before the time was kept show their last change.
                'quarantined_at' => self::time($r, $r->quarantined_at === null ? 'updated_at' : 'quarantined_at'),
                'dismissed_at' => self::time($r, 'dismissed_at'),
                'dismissed_by' => $r->dismissed_by === null ? null : (string) $r->dismissed_by,
                'dismiss_reason' => $r->dismiss_reason === null ? null : (string) $r->dismiss_reason,
                // The time zone of the receipt, and whether it was recorded or assumed.
                'zone' => $r->day_zone ?? null,
                'zone_from' => $r->day_zone_from ?? null,
            ])->values()->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return ['receipts' => $rows, 'next_after' => $more ? $rows[$limit - 1]['id'] : null];
    }

    /**
     * Processes a quarantined receipt again now, with a fresh set of attempts.
     *
     * @param string $actor who asks, at most 64 bytes, kept on the receipt
     * @return array{status: string, code: ?string} where the receipt is after this run: done, quarantined again with
     *         its code, retry (e.g. its provider package is not installed), or still processing in another worker
     * @throws FinanceException when the receipt does not exist, is not quarantined or is never replayed
     */
    public function replay(int $id, string $actor): array
    {
        $receipt = $this->quarantinedReceipt($id);

        if (in_array($receipt->last_error_code, self::NOT_REPLAYABLE, true)) {
            throw new FinanceException("Receipt {$id} is for another environment or account ({$receipt->last_error_code}): it is never processed, only dismissed.");
        }

        if ($receipt->last_error_code === PrebindReceipts::AWAITING || str_starts_with((string) $receipt->account_key, Connection::PROVISIONAL_ACCOUNT_PREFIX)) {
            throw new FinanceException("Receipt {$id} waits for its connection's account to be bound; it is processed then, or dismissed.");
        }

        $now = Carbon::now();
        $moved = DB::table(self::TABLE)->where('id', $id)->where('status', ReceiptProcessor::QUARANTINED)
            ->where(static fn ($q) => $receipt->last_error_code === null ? $q->whereNull('last_error_code') : $q->where('last_error_code', $receipt->last_error_code))
            ->update(ReceiptProcessor::noLease() + [
                'status' => ReceiptProcessor::RETRY,
                'attempts' => 0,
                'next_at' => $now,
                'replays' => DB::raw('replays + 1'),
                'replayed_by' => self::actor($actor),
                'updated_at' => $now,
            ] + ReceiptTimes::at('replayed_at', $now));

        if ($moved !== 1) {
            throw new FinanceException("Receipt {$id} changed meanwhile; nothing was replayed.");
        }

        try {
            $this->processor->process($id);
        } catch (\Throwable) {
            // Due for retry already: the scheduled run picks it up.
        }

        // Read back: the scheduled run may have claimed it first.
        $after = DB::table(self::TABLE)->where('id', $id)->first(['status', 'last_error_code']);

        return ['status' => (string) $after->status, 'code' => $after->last_error_code === null ? null : (string) $after->last_error_code];
    }

    /**
     * Closes a quarantined receipt without processing it. Nothing is deleted.
     *
     * @param string $actor who decides, at most 64 bytes
     * @param string $reason why, 1 to 500 characters
     * @throws FinanceException when the receipt does not exist or is not quarantined, or the reason is missing
     */
    public function dismiss(int $id, string $actor, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new FinanceException('A reason of 1 to 500 characters is required to dismiss a receipt.');
        }

        $this->quarantinedReceipt($id);
        $now = Carbon::now();
        $moved = DB::table(self::TABLE)->where('id', $id)->where('status', ReceiptProcessor::QUARANTINED)->update(ReceiptProcessor::noLease() + [
            'status' => ReceiptProcessor::DISMISSED,
            'next_at' => null,
            'dismissed_by' => self::actor($actor),
            'dismiss_reason' => $reason,
            'updated_at' => $now,
        ] + ReceiptTimes::at('dismissed_at', $now));

        if ($moved !== 1) {
            throw new FinanceException("Receipt {$id} changed meanwhile; nothing was dismissed.");
        }
    }

    private function quarantinedReceipt(int $id): object
    {
        $receipt = DB::table(self::TABLE)->where('id', $id)->first(['id', 'status', 'last_error_code', 'account_key']);

        if ($receipt === null) {
            throw new FinanceException("No webhook receipt {$id}.");
        }

        if ($receipt->status !== ReceiptProcessor::QUARANTINED) {
            throw new FinanceException("Receipt {$id} is {$receipt->status}, not quarantined; nothing changed.");
        }

        return $receipt;
    }

    private static function actor(string $actor): string
    {
        $actor = trim($actor);

        return $actor === '' ? 'console' : mb_strcut($actor, 0, 64, 'UTF-8');
    }

    private static function time(object $row, string $column): ?string
    {
        return ($at = ReceiptTimes::told($row, $column)) === null ? null : Timestamp::format($at);
    }
}
