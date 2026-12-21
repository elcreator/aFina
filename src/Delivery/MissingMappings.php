<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Illuminate\Support\Facades\DB;

/** The mappings that failed and retrying deliveries of a connection name in their errors. */
final class MissingMappings
{
    /** `[domain:key]` that subscribers append when a mapping is missing. */
    private const MAPPING_KEY = '/\[([a-z][a-z0-9_]{0,63}):([^\]\s]{1,191})\]/';

    public function __construct(private SubscriptionRegistry $registry)
    {
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: ?string}> delivery id, domain, key, error code; of the newest 500 deliveries */
    public function of(Connection $connection): array
    {
        $consumers = $this->consumersOf($connection);

        if ($consumers === []) {
            return [];
        }

        $out = [];

        foreach (DB::connection()->table('afina_deliveries')->whereIn('consumer_id', $consumers)->whereIn('status', [DeliveryStatus::DEAD, DeliveryStatus::RETRY])
            ->where('last_error', 'like', '%[%:%]%')->orderByDesc('updated_at')->limit(500)->get(['id', 'last_error', 'error_code']) as $row) {
            $error = Remedy::fromRow($row->last_error, null)['error'];

            if (preg_match_all(self::MAPPING_KEY, $error, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $match) {
                    $out[] = [(string) $row->id, $match[1], $match[2], self::code($row)];
                }
            }
        }

        return $out;
    }

    /** @return list<string> the consumers registered for exactly this connection */
    public function consumersOf(Connection $connection): array
    {
        return array_values(array_filter($this->registry->consumers(), fn (string $id) => ($this->registry->get($id)['connection_id'] ?? '') === $connection->id()));
    }

    /** The stored error code of a delivery row; rows from before that column are parsed. */
    public static function code(object $row): ?string
    {
        $code = (string) ($row->error_code ?? '');

        return $code !== '' ? $code : ErrorCode::of(Remedy::fromRow($row->last_error, null)['error']);
    }
}
