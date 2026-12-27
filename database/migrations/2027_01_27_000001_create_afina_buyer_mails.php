<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The e-mails to buyers about documents and payments (BuyerMail\BuyerMails): one row per environment, order, purpose and
 * occasion, so each is sent once by one sender. Times are whole seconds since 1970 UTC (Support\EventTime). The address
 * is kept masked and as a keyed hash only. Idempotent; a no-op down(), as a lost row could send an e-mail again.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_buyer_mails')) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        Schema::create('afina_buyer_mails', static function (Blueprint $table) use ($driver) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->string('environment', 32);
            $table->string('source', 64);
            $table->string('local_type', 64);
            IdentityCollation::apply($table->string('local_id', 191), $driver);
            $table->string('purpose', 32); // invoice|proforma|correction|payment_thanks
            IdentityCollation::apply($table->string('occasion', 191), $driver); // the aFina document, or the payment for payment_thanks
            $table->string('provider', 64); // the service of the document or payment
            $table->string('connection_id', 64)->default(''); // as in afina_documents
            $table->string('sender', 16)->nullable(); // afina|service; null when nobody sends
            $table->string('status', 16); // waiting|sending|sent|skipped|failed|unconfirmed
            $table->string('reason', 64)->nullable();
            $table->string('error_code', 64)->nullable(); // of the sender
            $table->unsignedBigInteger('setting_version')->default(0); // of the settings that decided
            $table->char('token', 36)->nullable(); // of the last claim: who may report how it ended
            $table->unsignedInteger('attempts')->default(0);
            $table->bigInteger('happened_ts'); // the issue or the capture
            $table->string('day_zone', 64)->nullable();
            $table->string('day_zone_from', 8)->nullable();
            $table->bigInteger('decided_ts');
            $table->bigInteger('due_ts')->nullable(); // not to be sent before
            $table->bigInteger('give_up_ts')->nullable();
            $table->bigInteger('claimed_ts')->nullable();
            $table->bigInteger('lease_until_ts')->nullable();
            $table->bigInteger('settled_ts')->nullable(); // when it was sent, refused, skipped or became unconfirmed
            $table->string('address_masked', 254)->nullable();
            $table->string('address_hash', 64)->nullable();

            $table->unique(['environment', 'source', 'local_type', 'local_id', 'purpose', 'occasion'], 'afina_buyer_mails_once');
            $table->index(['status', 'due_ts'], 'afina_buyer_mails_open');
            $table->index(['occasion'], 'afina_buyer_mails_occasion');
            $table->index(['address_hash'], 'afina_buyer_mails_address');
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
