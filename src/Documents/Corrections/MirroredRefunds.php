<?php

namespace Elcreator\aFina\Documents\Corrections;

use Elcreator\aFina\Events\IntegrationEvent;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Refunds in Finance that only follow money an accounting service took away: a person took a reversed, deallocated,
 * unbound or lowered payment out of Finance. Nothing was sold back, so no correcting document is due for them.
 *
 * They are told by the event of the external money ledger, which names the refund it made, never by the reason of a refund: a package or
 * a person can write any reason.
 */
final class MirroredRefunds
{
    // Tables of Finance, which may not be there: the kernel only reads them by name.
    private const EVENTS = 'afina_finance_external_money_events';
    private const MONEY = 'afina_finance_external_money';

    /** Whether the events name their refunds (migration 2027_02_07_000001); before it no refund is told as such. */
    public static function installed(DbConnection $db): bool
    {
        return $db->getSchemaBuilder()->hasColumns(self::EVENTS, ['refund_uuid', 'refund_linked_ts']);
    }

    /** Whether the refund, such as the `refund_id` of a PaymentRefunded, needs no correcting document. */
    public function has(string $refundId): bool
    {
        return $this->of(DB::connection(), [$refundId]) !== [];
    }

    /**
     * Whether a `PaymentRefunded`, as a consumer gets it, needs no correcting document. A minimisation policy may have taken `refund_id`
     * away; the refund is then found by the event's own id. The event of another source is never such, whatever id it names.
     */
    public function follows(IntegrationEvent $event): bool
    {
        if ($event->source !== 'afina' || $event->source_entity_type !== 'payment' || !self::installed($db = DB::connection())) {
            return false;
        }

        $refund = $event->payload['refund_id'] ?? $db->table('afina_payments as p')->join('afina_transactions as t', 't.payment_id', '=', 'p.id')
            ->join('afina_refunds as r', 'r.fact_id', '=', 't.fact_id')
            ->where('p.uuid', $event->source_entity_id)->where('t.event_id', $event->event_id)->value('r.uuid');

        return is_string($refund) && $this->has($refund);
    }

    /**
     * Those of the refunds that are such, by id: the service, and when the update of aFina recognised one made before it
     * (seconds since 1970 UTC; null for one known from the start).
     *
     * @param list<string> $refundIds
     * @return array<string, array{service: string, linked_ts: ?int}>
     */
    public function of(DbConnection $db, array $refundIds): array
    {
        $out = [];

        foreach ($refundIds === [] || !self::installed($db) ? [] : array_chunk($refundIds, 500) as $chunk) {
            foreach ($db->table(self::EVENTS . ' as e')->join(self::MONEY . ' as m', 'm.id', '=', 'e.money_id')
                ->whereIn('e.refund_uuid', $chunk)->get(['e.refund_uuid', 'e.refund_linked_ts', 'm.source']) as $row) {
                $out[(string) $row->refund_uuid] = ['service' => (string) $row->source, 'linked_ts' => $row->refund_linked_ts === null ? null : (int) $row->refund_linked_ts];
            }
        }

        return $out;
    }
}
