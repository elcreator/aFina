<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How much of a released amount was handed over to external settlement: money that is no aFina refund, which aFina
 * follows no further and never confirms as returned. NULL for every other decision, and for a release whose part is not
 * known. Releases made before get it only where what was stored with them proves it: how a part that was an aFina refund
 * was treated depended on that refund's status then, which was not stored. A reason they did not record is not invented.
 * Idempotent and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    private const TABLE = 'afina_document_correction_decisions';
    private const NEEDED = [self::TABLE, 'afina_document_correction_settlements', 'afina_document_correction_moves'];

    public function up(): void
    {
        foreach (self::NEEDED as $table) {
            if (!Schema::hasTable($table)) {
                return;
            }
        }

        if (!Schema::hasColumn(self::TABLE, 'handed_over_minor')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->bigInteger('handed_over_minor')->nullable());
        }

        $settlements = DB::table(self::TABLE)->where('action', 'release')->whereNull('handed_over_minor')->whereNotNull('settlement_id')->distinct()->pluck('settlement_id');

        foreach ($settlements as $id) {
            $this->fill((int) $id);
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }

    private function fill(int $settlementId): void
    {
        $settlement = DB::table('afina_document_correction_settlements')->where('id', $settlementId)->first();

        if ($settlement === null) {
            return;
        }

        $none = in_array($settlement->kind, ['refund', 'applied'], true); // an aFina refund, or a credit that was never money
        // A release wrote one decision and one move to nothing in one transaction, so they pair up in order.
        $moves = DB::table('afina_document_correction_moves')->where('from_settlement_id', $settlementId)->whereNull('to_settlement_id')->orderBy('id')->get()->all();
        $decisions = DB::table(self::TABLE)->where('settlement_id', $settlementId)->where('action', 'release')->orderBy('id')->get()->all();

        foreach ($decisions as $i => $decision) {
            $move = $moves[$i] ?? null;

            $paired = $move !== null && (int) $move->amount_minor === (int) $decision->amount_minor;

            // With a part of a refund in it, today's status of that refund says nothing about the one at the release.
            if ($decision->handed_over_minor !== null || (!$none && (!$paired || (int) $move->refund_minor > 0))) {
                continue;
            }

            DB::table(self::TABLE)->where('id', $decision->id)->update(['handed_over_minor' => $none ? 0 : (int) $decision->amount_minor]);
        }
    }
};
