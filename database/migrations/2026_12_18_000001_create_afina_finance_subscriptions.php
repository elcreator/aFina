<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring payments (K48): the newest known state of each provider subscription, which orders late
 * notifications and numbers SubscriptionChanged revisions, the subscription invoices with the order each
 * paid period is allocated to, the failed attempts of each invoice, and lock rows that serialize invoice captures of
 * one remote payment id. A paid invoice's money stays in afina_payments and afina_transactions.
 *
 * Created only where afina_payments exists. Same conventions as the Finance tables migration: idempotent,
 * no foreign keys, case-sensitive provider identities and a no-op down(). New tables only: data of earlier
 * versions is not touched.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_subscriptions')) {
            Schema::create('afina_subscriptions', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->char('connection_id', 36);
                $table->string('provider', 64);
                $table->string('account_key', 191)->default('');
                $table->string('environment', 32);
                IdentityCollation::apply($table->string('subscription_ref', 128), $driver);
                IdentityCollation::apply($table->string('local_ref', 191), $driver)->nullable();
                IdentityCollation::apply($table->string('customer_ref', 191), $driver)->nullable();
                $table->string('status', 16); // incomplete|active|past_due|canceled
                $table->string('plan_ref', 191)->default('');
                $table->string('price_ref', 191)->default('');
                $table->dateTime('current_period_start', 3)->nullable(); // UTC
                $table->dateTime('current_period_end', 3)->nullable();
                $table->boolean('cancel_at_period_end')->default(false);
                $table->dateTime('canceled_at', 3)->nullable();
                $table->string('pending_price_ref', 191)->nullable();
                $table->dateTime('pending_effective_at', 3)->nullable();
                $table->dateTime('observed_at', 3); // provider time of the stored state
                $table->unsignedInteger('revision')->default(1);
                $table->timestamps(3);

                $table->unique(['connection_id', 'subscription_ref'], 'afina_subscriptions_ref');
                $table->index(['local_ref'], 'afina_subscriptions_local');
            });
        }

        if (!Schema::hasTable('afina_subscription_invoices')) {
            Schema::create('afina_subscription_invoices', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('connection_id', 36);
                IdentityCollation::apply($table->string('invoice_ref', 128), $driver);
                IdentityCollation::apply($table->string('subscription_ref', 128), $driver)->default('');
                $table->unsignedBigInteger('payment_id')->nullable(); // afina_payments.id once paid
                $table->string('commerce_source', 64)->default(''); // the order of the period, once allocated
                $table->string('order_local_type', 64)->default('');
                $table->string('order_local_id', 64)->default('');
                $table->dateTime('allocated_at', 3)->nullable();
                $table->char('paid_fact_id', 36)->nullable(); // afina_transactions.fact_id SubscriptionInvoicePaid was published for
                $table->timestamps(3);

                $table->unique(['connection_id', 'invoice_ref'], 'afina_subscription_invoices_ref');
                $table->index(['payment_id'], 'afina_subscription_invoices_payment');
            });
        }

        // A lock row per connection and remote payment id: invoice captures of one remote id open at most one payment.
        if (!Schema::hasTable('afina_payment_remote_locks')) {
            Schema::create('afina_payment_remote_locks', function (Blueprint $table) use ($driver) {
                $table->char('connection_id', 36);
                IdentityCollation::apply($table->string('remote_payment_id', 191), $driver);
                $table->dateTime('created_at', 3);

                $table->primary(['connection_id', 'remote_payment_id'], 'afina_payment_remote_locks_pk');
            });
        }

        // Each failed attempt of an invoice, published once whatever order the notifications arrive in.
        if (!Schema::hasTable('afina_subscription_invoice_failures')) {
            Schema::create('afina_subscription_invoice_failures', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('invoice_id'); // afina_subscription_invoices.id
                $table->unsignedInteger('attempt');
                $table->dateTime('created_at', 3);

                $table->unique(['invoice_id', 'attempt'], 'afina_subscription_invoice_failures_attempt');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: subscription history is never dropped by a rollback.
    }
};
