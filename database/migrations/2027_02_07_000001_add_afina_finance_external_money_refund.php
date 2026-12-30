<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The refund in Finance an event of the external money ledger made (Documents\Corrections\MirroredRefunds): no correcting
 * document is due for it.
 *
 * - `refund_uuid`: afina_refunds.uuid, null for an event without a refund.
 * - `refund_linked_ts`: when this migration found the refund of an older take-out (seconds since 1970 UTC); null when the
 *   ledger wrote it with the event. The duty such a refund had open closes with it.
 *
 * An older take-out is matched by the reference only the ledger gave it, and only when the movement has as many of such
 * refunds as events; any other keeps its duty. Every step is checked on its own, so a run that stopped halfway continues
 * and a second one changes nothing.
 */
return new class extends Migration {
    private const EVENTS = 'afina_finance_external_money_events';
    private const MONEY = 'afina_finance_external_money';
    private const INDEX = 'afina_finance_external_money_events_refund';

    public function up(): void
    {
        if (!Schema::hasTable(self::EVENTS)) {
            return;
        }

        $columns = [
            'refund_uuid' => static fn (Blueprint $t) => $t->string('refund_uuid', 36)->nullable(),
            'refund_linked_ts' => static fn (Blueprint $t) => $t->bigInteger('refund_linked_ts')->nullable(),
        ];

        foreach ($columns as $column => $add) {
            if (!Schema::hasColumn(self::EVENTS, $column)) {
                Schema::table(self::EVENTS, $add);
            }
        }

        if (!Schema::hasIndex(self::EVENTS, self::INDEX)) {
            Schema::table(self::EVENTS, static fn (Blueprint $t) => $t->index('refund_uuid', self::INDEX));
        }

        if (Schema::hasTable(self::MONEY) && Schema::hasTable('afina_refunds') && Schema::hasTable('afina_payments')) {
            $this->link();
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::EVENTS)) {
            return;
        }

        if (Schema::hasIndex(self::EVENTS, self::INDEX)) {
            Schema::table(self::EVENTS, static fn (Blueprint $t) => $t->dropIndex(self::INDEX));
        }

        foreach (['refund_linked_ts', 'refund_uuid'] as $column) {
            if (Schema::hasColumn(self::EVENTS, $column)) {
                Schema::table(self::EVENTS, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }

    private function link(): void
    {
        $open = static fn () => DB::table(self::EVENTS)->where('kind', 'taken_out')->whereNull('refund_uuid');
        // A credit or write-off taken off its order has no refund.
        $movements = DB::table(self::MONEY)->where('kind', 'payment')->whereIn('id', $open()->select('money_id'))->orderBy('id')->get(['id', 'identity_key', 'source']);

        foreach ($movements as $movement) {
            $prefix = "external:{$movement->identity_key}:out:";
            $events = $open()->where('money_id', $movement->id)->orderBy('seq')->pluck('id')->all();
            $linked = DB::table(self::EVENTS)->where('money_id', $movement->id)->whereNotNull('refund_uuid')->pluck('refund_uuid')->all();
            $refunds = DB::table('afina_refunds as r')->join('afina_payments as p', 'p.id', '=', 'r.payment_id')->where('p.provider', $movement->source)
                ->where('r.provider_refund_id', 'like', $prefix . '%')->whereNotIn('r.uuid', $linked)->orderBy('r.id')->get(['r.uuid', 'r.provider_refund_id', 'p.uuid as payment'])
                ->filter(static fn (object $r) => $r->provider_refund_id === $prefix . $r->payment)->pluck('uuid')->all();

            if (count($events) !== count($refunds)) {
                continue;
            }

            DB::transaction(static function () use ($events, $refunds) {
                foreach ($events as $i => $event) {
                    DB::table(self::EVENTS)->where('id', $event)->whereNull('refund_uuid')->update(['refund_uuid' => $refunds[$i], 'refund_linked_ts' => time()]);
                }
            });
        }
    }
};
