<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per operator review digest sent (Review\ReviewDigest): when, and the counts it reported. The newest row
 * is the "since" of the next digest. Re-runnable, no foreign keys and a no-op down(), as the other kernel tables.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_review_digests')) {
            return;
        }

        Schema::create('afina_review_digests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('sent_at', 3)->index();
            $table->text('counts'); // JSON: source key => {open, new, overdue}
        });
    }

    public function down(): void
    {
    }
};
