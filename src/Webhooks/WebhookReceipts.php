<?php

namespace Elcreator\aFina\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Privacy\Erasures;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Storage for `afina_webhook_receipts`. With `webhooks.store_body` the body is kept only until the receipt settles
 * (`processed` or `quarantined`); purgeBodies() drops the rest `webhooks.body_retention_hours` after it was stored. `body_hash`,
 * `body_size` and `dedup_key` always describe the raw bytes; `stored_body_hash` the stored (possibly sanitised) copy.
 */
final class WebhookReceipts
{
    private const TABLE = 'afina_webhook_receipts';

    public function __construct(private ?Erasures $erasures = null)
    {
        $this->erasures ??= new Erasures();
    }

    /** @return array{id: string, state: string, body_hash: string, duplicate: bool} */
    public function record(string $connectionId, string $provider, VerifiedWebhook $webhook, string $rawBody, bool $storeBody): array
    {
        $hash = 'sha256:' . hash('sha256', $rawBody);
        $stored = $storeBody ? self::storedBody($webhook, $rawBody) : null;
        $dedup = $webhook->eventId ?? $hash;
        $id = (string) Str::uuid();
        $now = Carbon::now();

        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'connection_id' => $connectionId, 'provider' => $provider,
                'environment' => $webhook->environment, 'dedup_key' => $dedup, 'event_type' => $webhook->eventType,
                'body_hash' => $hash, 'body_size' => strlen($rawBody), 'body' => $stored,
                'stored_body_hash' => $stored === null ? null : self::hash($stored), 'body_stored_at' => $stored === null ? null : $now,
                'state' => 'received', 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            return ['id' => $id, 'state' => 'received', 'body_hash' => $hash, 'duplicate' => false];
        } catch (UniqueConstraintViolationException) {
            return $this->existing($connectionId, $webhook, $rawBody);
        }
    }

    /**
     * The receipt this delivery would collide with, without writing one.
     *
     * @return array{id: string, state: string, body_hash: string, duplicate: true}|null
     */
    public function existing(string $connectionId, VerifiedWebhook $webhook, string $rawBody): ?array
    {
        $dedup = $webhook->eventId ?? 'sha256:' . hash('sha256', $rawBody);
        $row = DB::table(self::TABLE)->where('connection_id', $connectionId)->where('dedup_key', $dedup)->first();

        return $row === null ? null : ['id' => $row->id, 'state' => $row->state, 'body_hash' => $row->body_hash, 'duplicate' => true];
    }

    /**
     * Stores the body again on a redelivery of an unsettled receipt whose body expired, so its queued job can still
     * run. A receipt erased for a data subject is left empty.
     */
    public function restoreBody(string $id, VerifiedWebhook $webhook, string $rawBody): void
    {
        $stored = self::storedBody($webhook, $rawBody);

        DB::table(self::TABLE)->where('id', $id)->whereIn('state', ['received', 'failed'])->whereNull('body')
            ->where('body_hash', '!=', self::erasedHash($id))
            ->update(['body' => $stored, 'stored_body_hash' => self::hash($stored), 'body_stored_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    /**
     * Settles an unsettled receipt as `quarantined` (`erased`) and returns true when its redelivery must not be
     * processed: the receipt was erased for a data subject, or the redelivered body names an erased subject in a JSON
     * string, by email or by an external id or dedup key of the same connection (Erasures::namesErased). The latter
     * covers a body purged before the erasure, which SubjectData could then not match.
     */
    public function settleIfErased(string $id, string $connectionId, string $bodyHash, string $rawBody): bool
    {
        if ($bodyHash !== self::erasedHash($id) && !$this->erasures->namesErased(self::quotedStrings($rawBody), $connectionId)) {
            return false;
        }

        DB::table(self::TABLE)->where('id', $id)->update([
            'body' => null, 'body_hash' => self::erasedHash($id), 'stored_body_hash' => null,
            'state' => 'quarantined', 'reason' => 'erased', 'processed_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        return true;
    }

    /**
     * Drops the bodies stored before $before, whatever the receipt's state; hashes and sizes stay. Rows from before
     * `body_stored_at` count from `received_at`. The clearing rechecks the age, so a body restored meanwhile stays.
     */
    public function purgeBodies(\DateTimeInterface $before, int $limit = 1000): int
    {
        $expired = static fn () => DB::table(self::TABLE)->whereNotNull('body')->where(fn ($q) => $q->where('body_stored_at', '<', $before)
            ->orWhere(fn ($q) => $q->whereNull('body_stored_at')->where('received_at', '<', $before)));
        $ids = $expired()->orderBy('received_at')->limit(max(1, $limit))->pluck('id')->all();

        return $ids === [] ? 0 : $expired()->whereIn('id', $ids)->update(['body' => null, 'updated_at' => Carbon::now()]);
    }

    public function find(string $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    public function mark(string $id, string $state, ?string $reason = null): void
    {
        // A settled receipt is never processed again, so its body has no further use.
        $settled = in_array($state, ['processed', 'quarantined'], true) ? ['body' => null] : [];

        DB::table(self::TABLE)->where('id', $id)->update($settled + [
            'state' => $state, 'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'processed_at' => $state === 'received' ? null : Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    /** The body the verifier wants kept (secrets removed), else the raw one. */
    public static function storedBody(VerifiedWebhook $webhook, string $rawBody): string
    {
        return $webhook->storedBody ?? $rawBody;
    }

    /** The `body_hash` a subject erasure leaves on a receipt. */
    public static function erasedHash(string $id): string
    {
        return self::hash('erased:' . $id);
    }

    /** @return list<string> every JSON string literal in $body, decoded */
    private static function quotedStrings(string $body): array
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"/s', $body, $m);

        return array_values(array_unique(array_filter(array_map(static fn (string $q) => json_decode($q), $m[0]), 'is_string')));
    }

    private static function hash(string $body): string
    {
        return 'sha256:' . hash('sha256', $body);
    }
}
