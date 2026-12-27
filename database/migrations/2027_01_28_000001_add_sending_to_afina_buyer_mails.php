<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What sending e-mails to buyers needs besides the ledger: when the package told that the invoice is paid, and how a
 * person closed the review of an e-mail nobody knows the end of. Idempotent; a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        $columns = [
            'reviewed_ts' => static fn (Blueprint $t) => $t->bigInteger('reviewed_ts')->nullable(),
            'reviewed_by' => static fn (Blueprint $t) => $t->string('reviewed_by', 64)->nullable(),
            'review_reason' => static fn (Blueprint $t) => $t->text('review_reason')->nullable(),
            // Last: BuyerMails::installed() looks for it.
            'paid_ts' => static fn (Blueprint $t) => $t->bigInteger('paid_ts')->nullable(),
        ];

        foreach ($columns as $name => $add) {
            if (!Schema::hasColumn('afina_buyer_mails', $name)) {
                Schema::table('afina_buyer_mails', $add);
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: a lost answer of a person would open the review again.
    }
};
