<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When each connection was tested last, when it last worked and when the automatic test is due. Times are seconds since 1970 UTC. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_connection_checks')) {
            return;
        }

        Schema::create('afina_connection_checks', function (Blueprint $table) {
            $table->string('connection_id', 64)->primary();
            $table->bigInteger('next_ts')->index('afina_connection_checks_next'); // while claimed: when the claim ends
            $table->integer('interval_days'); // next_ts was planned with
            $table->string('claim_token', 36)->nullable();
            $table->bigInteger('not_before_ts')->nullable(); // end of a rate limit only a test was told of

            $table->bigInteger('checked_ts')->nullable();
            $table->string('checked_by', 16)->nullable(); // automatic, hand
            $table->string('result', 16)->nullable(); // ok, no_answer, refused, untestable, unclear
            $table->text('message')->nullable();
            $table->integer('config_revision')->nullable(); // the result is about
            $table->integer('credentials_revision')->nullable();

            $table->bigInteger('ok_ts')->nullable();
            $table->integer('ok_config_revision')->nullable();
            $table->integer('ok_credentials_revision')->nullable();

            // Since the last success.
            $table->integer('failures')->default(0);
            $table->bigInteger('first_failed_ts')->nullable();
            $table->bigInteger('failed_ts')->nullable(); // the last one counted
            $table->integer('refusals')->default(0);
            $table->bigInteger('refused_ts')->nullable(); // the first one
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_connection_checks');
    }
};
