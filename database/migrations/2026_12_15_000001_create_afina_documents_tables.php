<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legal documents that packages record (Documents\DocumentRegistry): one row per document, unique by the
 * issuing system's id and, once numbered, by issuer, series and number; its status history per dimension;
 * its files on aFina's disk; and its links to orders, payments and other documents.
 *
 * Re-runnable: each table is created only when missing. No foreign keys, signed BIGINT minor units, and a
 * no-op down(): legal documents are kept for the period the law sets.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_documents')) {
            Schema::create('afina_documents', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->string('provider', 64);
                $table->string('connection_id', 64)->default('');
                $table->string('environment', 16);
                IdentityCollation::apply($table->string('external_id', 191), $driver);
                $table->string('kind', 32);
                $table->string('direction', 16)->default('outbound');
                // Issuer identity and legal numbering; NULL issuer or number: no legal-number uniqueness.
                IdentityCollation::apply($table->string('issuer_id', 64), $driver)->nullable();
                $table->char('jurisdiction', 2)->nullable();
                IdentityCollation::apply($table->string('series', 64), $driver)->default('');
                IdentityCollation::apply($table->string('number', 191), $driver)->nullable();
                $table->string('format', 32)->default('other');
                $table->date('issue_date')->nullable(); // legal calendar date in `dates.time_zone`, never from UTC
                $table->json('dates')->nullable();
                $table->bigInteger('total_minor')->nullable();
                $table->char('currency', 3)->nullable();
                $table->json('totals')->nullable();
                $table->json('recipient')->nullable();
                $table->string('content_hash', 80)->nullable(); // Jcs hash of the content frozen at issue
                $table->dateTime('issued_at', 3)->nullable(); // UTC
                $table->string('lifecycle', 16);
                $table->string('submission', 16)->nullable();
                $table->string('delivery', 16)->nullable();
                $table->string('response', 16)->nullable();
                $table->string('reporting', 16)->nullable();
                $table->json('status_times')->nullable();
                $table->json('identifiers')->nullable();
                $table->json('deadlines')->nullable();
                $table->json('checks')->nullable();
                $table->string('retention_basis', 191)->nullable();
                $table->date('retain_until')->nullable();
                $table->dateTime('restricted_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['provider', 'connection_id', 'environment', 'external_id'], 'afina_documents_external');
                $table->unique(['environment', 'jurisdiction', 'issuer_id', 'series', 'number'], 'afina_documents_legal_number');
                $table->index(['number'], 'afina_documents_number');
                $table->index(['lifecycle', 'updated_at'], 'afina_documents_lifecycle');
                $table->index(['delivery', 'updated_at'], 'afina_documents_delivery');
            });
        }

        if (!Schema::hasTable('afina_document_statuses')) {
            Schema::create('afina_document_statuses', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('document_id');
                $table->string('dimension', 16);
                $table->string('status', 16);
                $table->string('previous_status', 16)->nullable();
                $table->string('reason', 500)->nullable();
                $table->string('source', 64)->nullable();
                $table->string('actor', 64)->nullable();
                $table->string('evidence', 191)->nullable();
                $table->dateTime('status_at', 3); // UTC, as the reporting system said
                $table->boolean('applied')->default(true); // false: older than the current one, history only
                $table->char('event_id', 36)->nullable();
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['document_id', 'dimension', 'id'], 'afina_document_statuses_document');
            });
        }

        if (!Schema::hasTable('afina_document_files')) {
            Schema::create('afina_document_files', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('document_id');
                $table->string('role', 32);
                $table->string('mime', 100);
                $table->string('name', 191)->nullable();
                $table->string('profile', 191)->nullable();
                $table->char('sha256', 64);
                $table->unsignedBigInteger('size');
                $table->string('disk', 64);
                $table->string('path', 255);
                $table->string('source_url', 2048)->nullable();
                $table->dateTime('erased_at', 3)->nullable();
                $table->dateTime('created_at', 3)->nullable();

                $table->unique(['document_id', 'role', 'sha256'], 'afina_document_files_content');
                $table->index(['path'], 'afina_document_files_path');
            });
        }

        if (!Schema::hasTable('afina_document_links')) {
            Schema::create('afina_document_links', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('document_id');
                $table->string('type', 16); // order|payment|document
                $table->string('relation', 16);
                $table->string('source', 64)->default('');
                $table->string('local_type', 64)->default('');
                IdentityCollation::apply($table->string('target_id', 191), $driver);
                $table->dateTime('created_at', 3)->nullable();

                $table->unique(['document_id', 'type', 'relation', 'source', 'local_type', 'target_id'], 'afina_document_links_unique');
                $table->index(['type', 'target_id'], 'afina_document_links_target');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: legal documents are never dropped by a rollback.
    }
};
