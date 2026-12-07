<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finance tables (Finance spec section 7): payments, the append-only money
 * journal and Finance webhook receipts. Shared connections, events and
 * operations stay in the kernel tables and are not duplicated here.
 *
 * Same conventions as the kernel migration: idempotent, no foreign keys (nothing
 * may cascade into the journal), non-null sentinels in unique keys, signed
 * BIGINT money in minor units, case-sensitive provider identities, and a no-op
 * down(). Rows carry a local bigint id plus a public uuid where referenced
 * outside Finance.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $identity = static fn (Blueprint $table, string $name, int $length) => IdentityCollation::apply($table->string($name, $length), $driver);

        if (!Schema::hasTable('afina_payments')) {
            Schema::create('afina_payments', function (Blueprint $table) use ($identity) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->char('connection_id', 36);
                $table->string('provider', 64); // immutable
                $table->string('account_key', 191)->default('');
                $table->string('environment', 32); // test|live, frozen at creation
                $table->string('collection_owner', 16)->default('afina');
                $table->string('commerce_source', 64)->default('');
                $table->string('order_local_type', 64)->default('');
                $table->string('order_local_id', 64)->default('');
                $table->json('context'); // immutable ExecutionContext
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->string('ledger_kind', 16); // deposit|final|manual
                $table->string('method_code', 64)->default('');
                $table->string('status', 32); // created|unknown|failed|pending|partially_captured|captured
                $table->bigInteger('authorized_minor')->default(0);
                $table->bigInteger('captured_minor')->default(0);
                $table->bigInteger('refunded_minor')->default(0);
                $table->bigInteger('disputed_minor')->default(0);
                $identity($table, 'remote_payment_id', 191)->nullable();
                $identity($table, 'create_operation_key', 191)->unique(); // one payment per initiation intent
                $table->char('create_operation_id', 36)->nullable();
                $table->unsignedBigInteger('version')->default(1);
                $table->timestamps(3);

                $table->index(['commerce_source', 'order_local_type', 'order_local_id'], 'afina_payments_order');
                $table->index(['status', 'environment'], 'afina_payments_status');
                $table->index(['connection_id', 'remote_payment_id'], 'afina_payments_remote');
            });
        }

        // Append-only journal of confirmed money facts; never updated or deleted.
        if (!Schema::hasTable('afina_transactions')) {
            Schema::create('afina_transactions', function (Blueprint $table) use ($identity) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->char('fact_id', 36)->unique();
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->char('connection_id', 36);
                $table->string('provider', 64);
                $table->string('account_key', 191)->default('');
                $table->string('environment', 32);
                $table->string('type', 32); // capture
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $identity($table, 'provider_fact_id', 191);
                $table->char('parent_fact_id', 36)->nullable();
                $table->string('effect_code', 32);
                $table->dateTime('occurred_at', 3); // UTC, provider time
                $table->dateTime('recorded_at', 3); // UTC
                $table->char('evidence_hash', 71); // sha256:<hex> of JCS(evidence)
                $table->json('metadata')->nullable(); // sanitized
                $table->char('correlation_id', 36);
                $table->string('causation_id', 64)->nullable();
                $table->char('event_id', 36)->nullable(); // the canonical event published for this fact

                $table->unique(['provider', 'account_key', 'environment', 'provider_fact_id', 'type'], 'afina_transactions_fact_unique');
                $table->index(['payment_id', 'type', 'occurred_at'], 'afina_transactions_payment');
                $table->index(['connection_id', 'environment', 'occurred_at'], 'afina_transactions_connection');
            });
        }

        if (!Schema::hasTable('afina_finance_webhook_receipts')) {
            Schema::create('afina_finance_webhook_receipts', function (Blueprint $table) use ($identity) {
                $table->bigIncrements('id');
                $table->char('connection_id', 36);
                $table->string('provider', 64);
                $table->string('account_key', 191)->default('');
                $table->string('environment', 32)->default('');
                $identity($table, 'provider_event_id', 191);
                $table->string('event_type', 128)->default('');
                $table->char('body_hash', 71); // sha256:<hex> of the verified raw body
                $table->longText('payload')->nullable(); // encrypted verified notification, bounded
                $table->timestamp('received_at', 3)->nullable();
                $table->timestamp('verified_at', 3)->nullable();
                $table->string('status', 16); // received|processing|done|retry|quarantined
                $table->string('lease_token', 64)->nullable();
                $table->timestamp('lease_until', 3)->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('next_at', 3)->nullable();
                $table->string('last_error_code', 64)->nullable();
                $table->string('task_id', 64)->nullable();
                $table->timestamps(3);

                $table->unique(['provider', 'account_key', 'environment', 'provider_event_id'], 'afina_finance_webhook_receipts_event_unique');
                $table->index(['status', 'next_at', 'lease_until'], 'afina_finance_webhook_receipts_claim');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: the journal is never dropped by a rollback.
    }
};
