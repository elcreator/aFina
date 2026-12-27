<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An e-mail to a buyer that a person has sent again (BuyerMail\BuyerMails::resend()) is a row of its own that names the
 * one before it, so the unique key gets `resend_of`. Also what an agent proposed, and that an erasure took place.
 * Idempotent; a no-op down(), as rows sent again would break the old key.
 */
return new class extends Migration {
    private const TABLE = 'afina_buyer_mails';

    public function up(): void
    {
        $this->add([
            // '' for the first one, never NULL: a unique key lets any number of NULLs in.
            'resend_of' => static fn (Blueprint $t) => $t->string('resend_of', 36)->default(''),
            'resend_by' => static fn (Blueprint $t) => $t->string('resend_by', 64)->nullable(),
            'resend_reason' => static fn (Blueprint $t) => $t->text('resend_reason')->nullable(),
            'proposed_ts' => static fn (Blueprint $t) => $t->bigInteger('proposed_ts')->nullable(),
            'proposed_by' => static fn (Blueprint $t) => $t->string('proposed_by', 64)->nullable(),
            'proposed_reason' => static fn (Blueprint $t) => $t->text('proposed_reason')->nullable(),
            'erased_ts' => static fn (Blueprint $t) => $t->bigInteger('erased_ts')->nullable(),
        ]);

        // The new key first: the old one is stricter, so no row breaks it.
        if (!Schema::hasIndex(self::TABLE, 'afina_buyer_mails_each')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->unique(['environment', 'source', 'local_type', 'local_id', 'purpose', 'occasion', 'resend_of'], 'afina_buyer_mails_each'));
        }

        if (Schema::hasIndex(self::TABLE, 'afina_buyer_mails_once')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropUnique('afina_buyer_mails_once'));
        }

        // When a person had it sent again. Last: BuyerMails::installed() looks for it.
        $this->add(['resent_ts' => static fn (Blueprint $t) => $t->bigInteger('resent_ts')->nullable()]);
    }

    /** @param array<string, \Closure(Blueprint): mixed> $columns */
    private function add(array $columns): void
    {
        foreach ($columns as $name => $add) {
            Schema::hasColumn(self::TABLE, $name) || Schema::table(self::TABLE, $add);
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
