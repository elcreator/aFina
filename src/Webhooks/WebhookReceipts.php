<?php

namespace Elcreator\aFina\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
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
    public const RECEIVED = 'received';
    public const PROCESSING = 'processing';
    public const PROCESSED = 'processed';
    public const QUARANTINED = 'quarantined';
    public const FAILED = 'failed';
    /** States a delivery may still be processed from. */
    public const UNSETTLED = [self::RECEIVED, self::FAILED];
    /** A `processing` claim older than this is taken as abandoned by a dead process and may be claimed again. */
    public const CLAIM_LEASE_SECONDS = 600;

    private const TABLE = 'afina_webhook_receipts';

    public function __construct(private ?Erasures $erasures = null)
    {
        $this->erasures ??= new Erasures();
    }

    /** @return array{id: string, state: string, body_hash: string, duplicate: bool} */
    public function record(string $connectionId, string $provider, VerifiedWebhook $webhook, string $rawBody, bool $storeBody): array
    {
        $hash = 'sha256:' . hash('sha256', $rawBody);
        $stored = $storeBody ? self::storableBody($webhook, $rawBody) : null;
        $dedup = $webhook->eventId ?? $hash;
        $id = (string) Str::uuid();
        $now = Carbon::now();

        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'connection_id' => $connectionId, 'provider' => $provider,
                'environment' => $webhook->environment, 'dedup_key' => $dedup, 'event_type' => $webhook->eventType,
                'body_hash' => $hash, 'body_size' => strlen($rawBody), 'body' => $stored,
                'stored_body_hash' => $stored === null ? null : self::hash($stored), 'body_stored_at' => $stored === null ? null : $now,
                'state' => self::RECEIVED, 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            return ['id' => $id, 'state' => self::RECEIVED, 'body_hash' => $hash, 'duplicate' => false];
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
     * Stores the body again on a redelivery of an unsettled or `processing` receipt whose body expired, so its queued job can still
     * run. A receipt erased for a data subject is left empty.
     */
    public function restoreBody(string $id, VerifiedWebhook $webhook, string $rawBody): void
    {
        $stored = self::storableBody($webhook, $rawBody);

        if ($stored === null) {
            return;
        }

        $restore = static fn (array $states) => DB::table(self::TABLE)->where('id', $id)->whereIn('state', $states)->whereNull('body')
            ->where('body_hash', '!=', self::erasedHash($id));
        $body = ['body' => $stored, 'stored_body_hash' => self::hash($stored), 'body_stored_at' => Carbon::now()];

        $restore(self::UNSETTLED)->update($body + ['updated_at' => Carbon::now()]);
        // A `processing` claim's lease runs from updated_at, so it and the claim token stay as they are.
        $restore([self::PROCESSING])->update($body);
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
            'state' => self::QUARANTINED, 'reason' => 'erased', 'processed_at' => Carbon::now(), 'updated_at' => Carbon::now(),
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

        if ($ids === []) {
            return 0;
        }

        // A `processing` claim's lease runs from updated_at, so purging must not extend it.
        return $expired()->whereIn('id', $ids)->where('state', '!=', self::PROCESSING)->update(['body' => null, 'updated_at' => Carbon::now()])
            + $expired()->whereIn('id', $ids)->where('state', self::PROCESSING)->update(['body' => null]);
    }

    public function find(string $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /**
     * Takes an unsettled receipt (or one whose `processing` claim outlived CLAIM_LEASE_SECONDS) for processing.
     * Returns the claim token that settling it requires; null when another delivery or worker holds it, or it is settled.
     */
    public function claim(string $id): ?string
    {
        $now = Carbon::now();
        $token = Str::random(40);

        $claimed = DB::table(self::TABLE)->where('id', $id)
            ->where(fn ($q) => $q->whereIn('state', self::UNSETTLED)
                ->orWhere(fn ($q) => $q->where('state', self::PROCESSING)->where('updated_at', '<', $now->copy()->subSeconds(self::CLAIM_LEASE_SECONDS))))
            ->update(['state' => self::PROCESSING, 'claim_token' => $token, 'updated_at' => $now]) === 1;

        return $claimed ? $token : null;
    }

    /**
     * Moves the receipt to $state: with $claim only from `processing` held by that claim, so an owner whose claim was
     * taken over cannot settle it; without, only from an unsettled state, so a late outcome never overwrites a settled one.
     */
    public function mark(string $id, string $state, ?string $reason = null, ?string $claim = null): bool
    {
        // A settled receipt is never processed again, so its body has no further use.
        $settled = in_array($state, [self::PROCESSED, self::QUARANTINED], true) ? ['body' => null] : [];
        $query = DB::table(self::TABLE)->where('id', $id);
        $query = $claim === null ? $query->whereIn('state', self::UNSETTLED) : $query->where('state', self::PROCESSING)->where('claim_token', $claim);

        return $query->update($settled + [
            'state' => $state, 'reason' => $reason === null ? null : mb_substr($reason, 0, 255), 'claim_token' => null,
            'processed_at' => $state === self::RECEIVED ? null : Carbon::now(), 'updated_at' => Carbon::now(),
        ]) === 1;
    }

    /**
     * Runs a receipt this caller has claimed and settles it: no processor or an unprocessable event quarantines it,
     * a crash leaves it `failed`. Shared by the synchronous handoff and the queued job. When the claim was taken over
     * meanwhile, nothing is written and the state is the one the new owner left.
     *
     * @return array{0: string, 1: ?\Throwable} the state left and, for `failed`, the crash
     */
    public function processClaimed(string $id, string $claim, ?ConnectorWebhookProcessorInterface $processor, Connection $connection, VerifiedWebhook $webhook, string $body): array
    {
        if ($processor === null) {
            return [$this->settle($id, $claim, self::QUARANTINED, 'no_processor'), null];
        }

        try {
            $processor->process($connection, $webhook, $body);

            return [$this->settle($id, $claim, self::PROCESSED), null];
        } catch (UnprocessableWebhookException $e) {
            return [$this->settle($id, $claim, self::QUARANTINED, $e->getMessage()), null];
        } catch (\Throwable $e) {
            $state = $this->settle($id, $claim, self::FAILED, $e::class);

            return [$state, $state === self::FAILED ? $e : null];
        }
    }

    /** Marks a claimed receipt and returns the state it is in afterwards. */
    public function settle(string $id, string $claim, string $state, ?string $reason = null): string
    {
        return $this->mark($id, $state, $reason, $claim) ? $state : ($this->state($id) ?? $state);
    }

    public function state(string $id): ?string
    {
        $state = DB::table(self::TABLE)->where('id', $id)->value('state');

        return $state === null ? null : (string) $state;
    }

    /** Seconds until the `processing` claim on $receipt (a row) may be taken over; at least 1. */
    public static function claimExpiresIn(object $receipt): int
    {
        $expires = Carbon::parse($receipt->updated_at)->addSeconds(self::CLAIM_LEASE_SECONDS);

        return max(1, (int) ceil(Carbon::now()->diffInSeconds($expires, false)) + 1);
    }

    /** The body the verifier wants kept (secrets removed), else the raw one. */
    public static function storedBody(VerifiedWebhook $webhook, string $rawBody): string
    {
        return $webhook->storedBody ?? $rawBody;
    }

    /** The body to keep in the text column, or null when it is not valid UTF-8 (PostgreSQL and MySQL reject it, and the sender would retry forever). */
    public static function storableBody(VerifiedWebhook $webhook, string $rawBody): ?string
    {
        $body = self::storedBody($webhook, $rawBody);

        return mb_check_encoding($body, 'UTF-8') ? $body : null;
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
