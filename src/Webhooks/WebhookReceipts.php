<?php

namespace Elcreator\aFina\Webhooks;

use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Storage for `afina_webhook_receipts`. */
final class WebhookReceipts
{
    private const TABLE = 'afina_webhook_receipts';

    /** @return array{id: string, state: string, body_hash: string, duplicate: bool} */
    public function record(string $connectionId, string $provider, VerifiedWebhook $webhook, string $rawBody, bool $storeBody): array
    {
        $hash = 'sha256:' . hash('sha256', $rawBody);
        $dedup = $webhook->eventId ?? $hash;
        $id = (string) Str::uuid();
        $now = Carbon::now();

        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'connection_id' => $connectionId, 'provider' => $provider,
                'environment' => $webhook->environment, 'dedup_key' => $dedup, 'event_type' => $webhook->eventType,
                'body_hash' => $hash, 'body_size' => strlen($rawBody), 'body' => $storeBody ? $rawBody : null,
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

    public function find(string $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    public function mark(string $id, string $state, ?string $reason = null): void
    {
        DB::table(self::TABLE)->where('id', $id)->update([
            'state' => $state, 'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'processed_at' => $state === 'received' ? null : Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }
}
