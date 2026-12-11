<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * K51d: refund requests a customer, the system or a package makes and a manager decides (Finance\Refunds\RefundRequests).
 * One row per requester key of a source package; an approved one names the afina_refunds row it became.
 *
 * Same conventions as the Finance tables migration: idempotent, only with afina_payments, no foreign keys and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasTable('afina_refund_requests')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        Schema::create('afina_refund_requests', function (Blueprint $table) use ($driver) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('payment_id');
            $table->string('source', 64); // the requesting package
            IdentityCollation::apply($table->string('request_key', 191), $driver);
            $table->string('status', 16); // requested|approved|refunded|failed|rejected|cancelled
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->boolean('full')->default(false);
            $table->string('reason_code', 16);
            $table->string('requested_by', 16);
            $table->string('note', 500)->default('');
            $table->json('evidence')->nullable();
            $table->bigInteger('approved_minor')->nullable();
            $table->char('refund_uuid', 36)->nullable(); // afina_refunds.uuid once approved
            $table->string('decided_by', 64)->nullable();
            $table->timestamp('decided_at', 3)->nullable();
            $table->string('decision_reason', 500)->default('');
            $table->string('error_code', 64)->nullable();
            $table->timestamps(3);

            $table->unique(['source', 'request_key'], 'afina_refund_requests_key');
            $table->index(['status', 'created_at'], 'afina_refund_requests_status');
            $table->index('payment_id', 'afina_refund_requests_payment');
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
