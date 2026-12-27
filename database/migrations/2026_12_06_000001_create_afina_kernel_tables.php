<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Neutral kernel tables for the first slice (kernel spec section 10).
 *
 * Table names are the literal `afina_` suffix; the configured EVO prefix is
 * added by the schema builder. Idempotent (`hasTable` guards) because the CMS
 * re-runs package migrations on update.
 *
 * Deliberate choices:
 *  - no foreign keys: invariants are enforced by the package, so the migration
 *    cannot be refused by engine or collation differences between installs.
 *  - default scopes use non-null sentinels, never SQL NULL: connection_id,
 *    environment, source and similar scope columns are NOT NULL with default ''
 *    (meaning "no connection" / "default environment"), because a UNIQUE index
 *    treats NULLs as distinct and would allow duplicate default-scope rows.
 *    afina_events is the exception: it mirrors the envelope, whose connection_id
 *    is nullable, and that column is in no unique key.
 *  - the only nullable unique columns (config_key, active_key) are intentionally
 *    "unique when present".
 *  - indexed strings stay short so composite keys fit the 3072-byte InnoDB limit
 *    under utf8mb4.
 *  - identity columns (source_entity_id, aggregate_key, external_id, mapping source_key,
 *    idempotency_key) are case-sensitive: binary collation on MySQL/MariaDB only, see IdentityCollation.
 *  - down() is a no-op: production rollback never drops event or operation
 *    records; destructive removal is an explicit, backed-up operational step.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $identity = static fn (Blueprint $table, string $name, int $length) => IdentityCollation::apply($table->string($name, $length), $driver);

        if (!Schema::hasTable('afina_connections')) {
            Schema::create('afina_connections', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('public_id', 36)->unique(); // random uuid for webhook URLs, never the internal id
                $table->string('provider', 64);
                $table->string('type', 64);
                $table->string('environment', 32)->default('');
                $table->string('account_key', 191)->default('');
                $table->longText('credentials')->nullable(); // encrypted
                $table->string('status', 32); // pending_auth|active|degraded|needs_reauth|paused|disabled|error
                $table->string('managed_by', 16)->default('ui'); // ui|config
                $table->json('config')->nullable();
                $table->unsignedBigInteger('config_revision')->default(0);
                $table->string('config_key', 191)->nullable()->unique();
                $table->unsignedBigInteger('credentials_revision')->default(0);
                $table->timestamp('throttled_until', 3)->nullable();
                $table->string('sync_mode', 16)->default('direct'); // direct|hosted
                $table->string('polling_owner', 16)->default('instance'); // instance|service
                $table->string('signing_key_ref', 128)->nullable();
                $table->json('health')->nullable();
                $table->timestamp('disabled_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['provider', 'account_key', 'environment'], 'afina_connections_binding_unique');
            });
        }

        if (!Schema::hasTable('afina_events')) {
            Schema::create('afina_events', function (Blueprint $table) use ($identity) {
                // Envelope (IntegrationEvent). The columns serve queries; canonical_bytes is the source of truth.
                $table->char('event_id', 36)->primary();
                $table->string('event_type', 64);
                $table->unsignedInteger('schema_version');
                $table->string('source', 64);
                $table->string('source_entity_type', 66);
                $identity($table, 'source_entity_id', 191);
                $table->string('connection_id', 191)->nullable(); // mirrors the envelope: null is "no connection"
                $table->dateTime('occurred_at', 3); // UTC
                $table->dateTime('recorded_at', 3); // UTC
                $table->char('correlation_id', 36);
                $table->string('causation_id', 64)->nullable();
                $table->json('payload');
                // Record (EventRecord) metadata, outside the envelope.
                $table->unsignedBigInteger('stream_seq')->unique();
                $identity($table, 'aggregate_key', 323); // source/source_entity_type/source_entity_id
                $table->unsignedBigInteger('aggregate_seq');
                $table->char('payload_hash', 71); // sha256:<hex> of JCS(payload)
                $table->string('residency', 32);
                $table->json('redactions')->nullable();
                // JCS of the envelope, text so a 256 KiB payload fits (a MySQL BLOB holds 64 KiB).
                $table->mediumText('canonical_bytes');
                $table->char('canonical_hash', 71);
                $table->timestamp('published_at', 3)->nullable();
                $table->timestamp('created_at', 3)->nullable(); // append-only: no updated_at

                $table->unique(
                    ['source', 'source_entity_type', 'source_entity_id', 'aggregate_seq'],
                    'afina_events_aggregate_unique'
                );
                $table->index('recorded_at');
                $table->index('event_type');
                $table->index('connection_id');
            });
        }

        // One row per counter; publishers increment it under a row lock (see OutboxPublisher).
        if (!Schema::hasTable('afina_sequences')) {
            Schema::create('afina_sequences', function (Blueprint $table) {
                $table->string('name', 64)->primary();
                $table->unsignedBigInteger('value')->default(0);
            });
        }

        DB::table('afina_sequences')->insertOrIgnore(['name' => 'stream', 'value' => 0]);

        if (!Schema::hasTable('afina_deliveries')) {
            Schema::create('afina_deliveries', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('event_id', 36);
                $table->string('consumer_id', 128);
                $table->string('status', 16); // queued|running|retry|succeeded|dead|ignored|cancelled
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('next_at', 3)->nullable();
                $table->string('lease_token', 64)->nullable();
                $table->timestamp('lease_until', 3)->nullable();
                $table->text('last_error')->nullable(); // redacted
                $table->timestamp('completed_at', 3)->nullable();
                $table->json('remote_receipt')->nullable();
                $table->unsignedBigInteger('ledger_index')->nullable();
                $table->char('entry_hash', 71)->nullable(); // `sha256:` + 64 hex
                $table->timestamps(3);

                $table->unique(['event_id', 'consumer_id'], 'afina_deliveries_event_consumer_unique');
                $table->index(['status', 'next_at', 'lease_until'], 'afina_deliveries_claim');
            });
        }

        if (!Schema::hasTable('afina_external_refs')) {
            Schema::create('afina_external_refs', function (Blueprint $table) use ($identity) {
                $table->char('id', 36)->primary();
                $table->string('provider', 64);
                $table->char('connection_id', 36)->default('');
                $table->string('environment', 32)->default('');
                $table->string('source', 64)->default('');
                $table->string('entity_type', 64);
                $table->string('local_type', 64);
                $table->string('local_id', 64);
                $identity($table, 'external_id', 191);
                $table->string('role', 64)->default('');
                $table->json('metadata')->nullable();
                $table->unsignedBigInteger('revision')->default(1);
                $table->timestamps(3);

                $table->unique(
                    ['provider', 'connection_id', 'environment', 'source', 'entity_type', 'local_type', 'local_id', 'role'],
                    'afina_external_refs_local_unique'
                );
                // Not unique: several local entities may alias one external id.
                $table->index(
                    ['connection_id', 'environment', 'entity_type', 'external_id', 'role'],
                    'afina_external_refs_lookup'
                );
            });
        }

        if (!Schema::hasTable('afina_mappings')) {
            Schema::create('afina_mappings', function (Blueprint $table) use ($identity) {
                $table->char('id', 36)->primary();
                $table->string('domain', 64);
                $identity($table, 'source_key', 191);
                $table->json('target_value')->nullable();
                $table->char('connection_id', 36)->default('');
                $table->string('environment', 32)->default('');
                $table->string('source', 64)->default('');
                $table->unsignedBigInteger('revision')->default(1);
                $table->string('origin', 16)->default('local'); // local|remote
                $table->unsignedBigInteger('remote_version')->nullable();
                $table->string('managed_by', 16)->default('local'); // local|config|hosted
                $table->boolean('tombstone')->default(false);
                $table->timestamp('deleted_at', 3)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps(3);

                $table->unique(
                    ['domain', 'source_key', 'connection_id', 'environment', 'source'],
                    'afina_mappings_scope_unique'
                );
            });
        }

        if (!Schema::hasTable('afina_operations')) {
            Schema::create('afina_operations', function (Blueprint $table) use ($identity) {
                $table->char('id', 36)->primary();
                $identity($table, 'idempotency_key', 191)->unique();
                $table->string('class', 64);
                $table->string('scope', 64)->default('');
                $table->char('connection_id', 36)->default('');
                $table->string('environment', 32)->default('');
                $table->string('account_key', 191)->default('');
                $table->string('target', 191)->default('');
                $table->char('request_hash', 64)->default(''); // sha256 hex, no prefix
                $table->text('request')->nullable(); // redacted body or encrypted pointer
                $table->string('state', 32);
                $table->json('result')->nullable();
                $table->string('correlation_id', 64)->nullable();
                $table->string('causation_id', 64)->nullable();
                $table->string('actor_id', 64)->nullable();
                $table->string('recovery_strategy', 32)->default('');
                $table->string('lease_token', 64)->nullable();
                $table->timestamp('lease_until', 3)->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('finished_at', 3)->nullable();
                $table->timestamps(3);

                $table->index(['state', 'lease_until'], 'afina_operations_recovery');
                $table->index('connection_id');
            });
        }

        if (!Schema::hasTable('afina_checkpoints')) {
            Schema::create('afina_checkpoints', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('connection_id', 36)->default('');
                $table->string('source', 64)->default(''); // scope when there is no connection
                $table->string('environment', 32)->default('');
                $table->string('consumer_id', 128);
                $table->string('cursor_type', 64);
                $table->json('cursor')->nullable();
                $table->unsignedBigInteger('revision')->default(0);
                $table->string('lease_token', 64)->nullable();
                $table->timestamp('lease_until', 3)->nullable();
                $table->timestamp('last_success_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(
                    ['connection_id', 'source', 'environment', 'consumer_id', 'cursor_type'],
                    'afina_checkpoints_scope_unique'
                );
            });
        }

        // Source-side change log of an adapter: mutation_key is the normalized mutation identity that
        // makes dual capture paths (observer, hook, scan) publish once. Holds no credentials.
        if (!Schema::hasTable('afina_source_journal')) {
            Schema::create('afina_source_journal', function (Blueprint $table) use ($identity) {
                $table->id();
                $table->string('source', 64);
                $table->string('environment', 32)->default('');
                $identity($table, 'aggregate_key', 191);
                $table->unsignedBigInteger('revision');
                $identity($table, 'mutation_key', 191)->unique();
                $table->char('event_id', 36)->nullable();
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->char('fingerprint', 71);
                $table->unsignedBigInteger('committed_sequence')->nullable();
                $table->timestamp('relayed_at', 3)->nullable();
                $table->timestamp('created_at', 3)->nullable();

                $table->unique(['source', 'environment', 'aggregate_key', 'revision'], 'afina_source_journal_revision_unique');
                $table->index('relayed_at');
            });
        }

        // Last seen state per source entity; a retained tombstone (deleted_at) prevents silent recreation.
        if (!Schema::hasTable('afina_source_state')) {
            Schema::create('afina_source_state', function (Blueprint $table) use ($identity) {
                $table->id();
                $table->string('source', 64);
                $table->string('environment', 32)->default('');
                $table->string('local_type', 32);
                $identity($table, 'local_id', 191);
                $table->unsignedBigInteger('revision');
                $table->char('last_fingerprint', 71);
                $table->json('last_snapshot')->nullable();
                $table->timestamp('deleted_at', 3)->nullable();
                $table->unsignedBigInteger('scan_generation')->default(0);
                $table->timestamps(3);

                $table->unique(['source', 'environment', 'local_type', 'local_id'], 'afina_source_state_identity_unique');
            });
        }

        if (!Schema::hasTable('afina_jobs')) {
            Schema::create('afina_jobs', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->string('job_type', 128);
                $table->unsignedInteger('schema_version')->default(1);
                $table->json('payload')->nullable();
                $table->json('context')->nullable(); // source, connection_id, environment, correlation_id
                $table->string('principal', 191)->default(''); // type:id
                $table->json('retry_policy')->nullable(); // backoff base and max seconds; attempts in max_attempts
                $table->string('deduplication_key', 191)->default('');
                $table->string('active_key', 191)->nullable()->unique(); // set only while active
                $table->unsignedBigInteger('generation')->default(0);
                $table->unsignedBigInteger('pending_generation')->default(0);
                $table->json('pending_payload')->nullable();
                $table->string('backend', 16)->default('core'); // core|fallback
                $table->string('backend_task_id', 64)->nullable();
                $table->string('status', 16); // queued|running|retry|succeeded|dead|cancelled
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('max_attempts')->default(5);
                $table->timestamp('available_at', 3)->nullable();
                $table->string('lease_token', 64)->nullable();
                $table->timestamp('lease_until', 3)->nullable();
                $table->timestamp('cancel_requested_at', 3)->nullable();
                $table->json('result')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps(3);

                $table->index(['backend', 'status', 'available_at', 'lease_until'], 'afina_jobs_claim');
            });
        }
        // Canonical financial facts (kernel section 6). Identity scope: provider + account + environment + kind + receipt.
        if (!Schema::hasTable('afina_facts')) {
            Schema::create('afina_facts', function (Blueprint $table) use ($identity) {
                $table->char('fact_id', 36)->primary();
                $table->string('kind', 64);
                $table->string('producer', 64);
                $table->string('provider', 64);
                $table->string('account_key', 191)->default('');
                $table->string('environment', 32)->default('');
                $identity($table, 'receipt_id', 191);
                $table->json('money'); // {amount_minor, currency}
                $table->timestamp('occurred_at', 3)->useCurrent();
                $table->string('evidence_hash', 80)->default('');
                $table->string('evidence_ref', 255)->default('');
                $table->char('canonical_event_id', 36)->nullable(); // null while quarantined
                $table->string('state', 16); // verified|quarantined
                // '' for the accepted row; a content digest for a quarantined conflicting replay, so it
                // gets its own row without breaking the natural-scope uniqueness of the accepted one.
                $table->char('quarantine_key', 64)->default('');
                $table->json('conflict')->nullable();
                $table->json('context')->nullable();
                $table->timestamps(3);

                $table->unique(
                    ['provider', 'account_key', 'environment', 'kind', 'receipt_id', 'quarantine_key'],
                    'afina_facts_scope_unique'
                );
                $table->index('state');
            });
        }

        if (!Schema::hasTable('afina_event_aliases')) {
            Schema::create('afina_event_aliases', function (Blueprint $table) use ($identity) {
                $table->char('id', 36)->primary();
                $table->char('fact_id', 36);
                $table->string('provider', 64);
                $table->string('account_key', 191)->default('');
                $table->string('environment', 32)->default('');
                $table->string('kind', 64);
                $table->string('alias_type', 64);
                $identity($table, 'alias_value', 191);
                $table->timestamps(3);

                $table->unique(
                    ['provider', 'account_key', 'environment', 'kind', 'alias_type', 'alias_value'],
                    'afina_event_aliases_unique'
                );
                $table->index('fact_id');
            });
        }

        // Durable receipt of a verified connector webhook, written before the 2xx answer.
        if (!Schema::hasTable('afina_webhook_receipts')) {
            Schema::create('afina_webhook_receipts', function (Blueprint $table) use ($identity) {
                $table->char('id', 36)->primary();
                $table->char('connection_id', 36);
                $table->string('provider', 64);
                $table->string('environment', 32)->default('');
                $identity($table, 'dedup_key', 191); // provider event id, else the body hash
                $table->string('event_type', 128)->default('');
                $table->string('body_hash', 80);
                $table->unsignedInteger('body_size');
                $table->longText('body')->nullable(); // stored only when explicitly enabled
                $table->string('state', 16); // received|processed|quarantined|failed
                $table->string('reason', 255)->nullable();
                $table->timestamp('received_at', 3)->useCurrent();
                $table->timestamp('processed_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['connection_id', 'dedup_key'], 'afina_webhook_receipts_dedup');
                $table->index(['state', 'received_at']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
