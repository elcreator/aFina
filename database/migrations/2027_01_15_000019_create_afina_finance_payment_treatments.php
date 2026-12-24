<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The internal captures whose voucher treatment their source did not know, and the decision made later
 * (Finance\Internal\TreatmentDecisions): one row per payment. The question about captures recorded before is opened here.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payment_treatments')) {
            Schema::create('afina_payment_treatments', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('payment_id')->unique();
                $table->dateTime('asked_at', 3);
                $table->string('voucher_treatment', 32)->nullable(); // NULL while nobody decided
                $table->string('decided_by', 16)->nullable(); // person|source
                $table->string('actor', 191)->nullable();
                $table->string('reason', 500)->nullable();
                $table->char('event_id', 36)->nullable(); // the PaymentTreatmentDecided published for it
                $table->dateTime('decided_at', 3)->nullable();

                $table->index(['decided_at', 'asked_at', 'id'], 'afina_payment_treatments_open');
            });
        }

        if (!Schema::hasTable('afina_transactions')) {
            return;
        }

        // Only internal captures, which have no connection, carry a treatment. Read in PHP: JSON operators differ per database.
        DB::table('afina_transactions')->where('connection_id', '')->where('type', 'capture')->whereNotNull('payment_id')
            ->select(['id', 'payment_id', 'recorded_at', 'metadata'])->chunkById(500, static function ($rows) {
                $open = [];

                foreach ($rows as $row) {
                    $metadata = json_decode((string) $row->metadata, true);

                    if (is_array($metadata) && ($metadata['treatment']['voucher_treatment'] ?? null) === 'unknown') {
                        $open[] = ['payment_id' => $row->payment_id, 'asked_at' => $row->recorded_at];
                    }
                }

                $open === [] || DB::table('afina_payment_treatments')->insertOrIgnore($open);
            });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
