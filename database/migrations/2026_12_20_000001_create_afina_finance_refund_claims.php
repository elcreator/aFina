<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * K50: one provider refund, one aFina refund. A row per provider refund id of a connection names the afina_refunds row
 * that holds it; writers insert it first (insert or ignore) and then lock it, so of two writers only one links the
 * provider refund to its refund row.
 *
 * A provider refund reported failed before aFina had a refund row for it keeps a tombstone: a claim without a holder
 * (refund_uuid empty) with failed_at and error_code, so a pending notice arriving after it reserves nothing.
 *
 * Existing claims are filled in from what 0.1.9 recorded: first the refund named in the metadata of each journal row
 * in afina_transactions, then every other refund with a provider refund id, oldest first. A provider refund that 0.1.9
 * confirmed under two refund rows stays claimed by the one the journal names; the other keeps its row and status for
 * the operator, and the journal no longer links anything to it.
 *
 * Same conventions as the Finance tables migration: idempotent, no foreign keys and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_refunds')) {
            return;
        }

        if (!Schema::hasTable('afina_refund_claims')) {
            $driver = Schema::getConnection()->getDriverName();

            Schema::create('afina_refund_claims', function (Blueprint $table) use ($driver) {
                $table->char('connection_id', 36);
                IdentityCollation::apply($table->string('provider_refund_id', 191), $driver);
                $table->char('refund_uuid', 36); // afina_refunds.uuid of the holder; empty: failed before any refund row held it
                $table->unsignedBigInteger('payment_id');
                $table->timestamp('created_at', 3)->nullable();
                $table->timestamp('failed_at', 3)->nullable(); // when the provider first reported the refund failed
                $table->string('error_code', 64)->nullable();

                $table->primary(['connection_id', 'provider_refund_id'], 'afina_refund_claims_pk');
                $table->index('refund_uuid', 'afina_refund_claims_refund');
            });
        }

        if (!Schema::hasColumn('afina_refund_claims', 'failed_at')) {
            Schema::table('afina_refund_claims', function (Blueprint $table) {
                $table->timestamp('failed_at', 3)->nullable();
                $table->string('error_code', 64)->nullable();
            });
        }

        $this->backfill();
    }

    /** Insert or ignore: a claim already there, from an earlier run or a writer, stays as it is. */
    private function backfill(): void
    {
        $now = date('Y-m-d H:i:s');

        DB::table('afina_transactions as t')
            ->join('afina_payments as p', 'p.id', '=', 't.payment_id')
            ->where('t.type', 'refund')
            ->orderBy('t.id')
            ->select(['t.id', 't.provider_fact_id', 't.metadata', 'p.connection_id', 'p.id as payment_id'])
            ->chunk(500, function ($rows) use ($now) {
                $uuids = [];

                foreach ($rows as $row) {
                    $refund = json_decode((string) $row->metadata, true)['refund_id'] ?? null;

                    if (is_string($refund) && $refund !== '') {
                        $uuids[$row->id] = $refund;
                    }
                }

                $known = DB::table('afina_refunds')->whereIn('uuid', array_values($uuids))->pluck('payment_id', 'uuid');
                $claims = [];

                foreach ($rows as $row) {
                    $uuid = $uuids[$row->id] ?? null;

                    if ($uuid !== null && (int) ($known[$uuid] ?? 0) === (int) $row->payment_id) {
                        $claims[] = ['connection_id' => $row->connection_id, 'provider_refund_id' => $row->provider_fact_id,
                            'refund_uuid' => $uuid, 'payment_id' => $row->payment_id, 'created_at' => $now];
                    }
                }

                foreach ($claims as $claim) {
                    DB::table('afina_refund_claims')->insertOrIgnore($claim);
                }
            });

        DB::table('afina_refunds as r')
            ->join('afina_payments as p', 'p.id', '=', 'r.payment_id')
            ->whereNotNull('r.provider_refund_id')
            ->orderBy('r.id')
            ->select(['r.id', 'r.uuid', 'r.provider_refund_id', 'r.status', 'r.error_code', 'r.updated_at', 'p.connection_id', 'p.id as payment_id'])
            ->chunk(500, function ($rows) use ($now) {
                foreach ($rows as $row) {
                    $failed = $row->status === 'failed';
                    DB::table('afina_refund_claims')->insertOrIgnore(['connection_id' => $row->connection_id,
                        'provider_refund_id' => $row->provider_refund_id, 'refund_uuid' => $row->uuid, 'payment_id' => $row->payment_id,
                        'created_at' => $now, 'failed_at' => $failed ? $row->updated_at : null, 'error_code' => $failed ? $row->error_code : null]);
                }
            });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
