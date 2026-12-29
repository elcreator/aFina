<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The e-mails aFina sent for other packages (BuyerMail\PackageMails), one row per attempt: a record that decides nothing.
 * The time is whole seconds since 1970 UTC (Support\EventTime). The address is kept masked and as a keyed hash only; no
 * subject, text or link. Idempotent.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_package_mails')) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        Schema::create('afina_package_mails', static function (Blueprint $table) use ($driver) {
            $table->bigIncrements('id');
            $table->string('package', 128);
            $table->string('kind', 64);
            $table->string('audience', 16); // buyer|recipient|member|operator
            $table->string('environment', 32);
            $table->string('source', 64)->nullable(); // the order, when it is about one
            $table->string('local_type', 64)->nullable();
            IdentityCollation::apply($table->string('local_id', 191), $driver)->nullable();
            IdentityCollation::apply($table->string('reference', 191), $driver)->nullable(); // of the package
            $table->string('address_masked', 254)->nullable();
            $table->string('address_hash', 64)->nullable();
            // With the address only, to find an erased order again: as a mark of the erasures, with its source and without.
            $table->string('order_hash', 64)->nullable();
            $table->string('any_order_hash', 64)->nullable();
            $table->string('outcome', 16); // sent|failed|unconfirmed
            $table->string('error_code', 64)->nullable();
            $table->bigInteger('recorded_ts');
            $table->string('day_zone', 64)->nullable();
            $table->string('day_zone_from', 8)->nullable();

            $table->index(['package', 'id'], 'afina_package_mails_package');
            $table->index(['local_id'], 'afina_package_mails_order');
            $table->index(['reference'], 'afina_package_mails_reference');
            $table->index(['address_hash'], 'afina_package_mails_address');
            $table->index(['order_hash'], 'afina_package_mails_order_hash');
            $table->index(['any_order_hash'], 'afina_package_mails_any_order');
        });
    }

    public function down(): void
    {
        // Intentionally empty: it is the only record of what was sent.
    }
};
