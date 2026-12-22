<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What corrections do to the amounts of an issued document and how each one was settled (Documents\Corrections). A
 * correction holds signed changes per line and tax treatment; a settlement names the refund, payment, document or
 * outside evidence that settled it. Nothing here moves money.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_document_corrections')) {
            Schema::create('afina_document_corrections', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('original_id'); // afina_documents.id of the document corrected
                $table->unsignedBigInteger('document_id')->nullable(); // afina_documents.id of the correcting document, once recorded
                $table->string('source', 64); // the package, or `manager` for the external route
                IdentityCollation::apply($table->string('correction_key', 191), $driver); // the source's stable id of the correction
                $table->string('relation', 16); // corrects|cancels|replaces
                $table->string('direction', 16); // credit|debit|reclassification
                $table->char('currency', 3);
                $table->bigInteger('net_minor'); // signed: below zero lowers what is owed
                $table->string('status', 16); // pending|issued|abandoned|withdrawn
                $table->string('route', 16); // api|external
                $table->string('blocked_code', 64)->nullable(); // why the issuer cannot issue it through the API
                $table->date('issued_on')->nullable(); // legal issue date
                $table->string('evidence', 191)->nullable();
                $table->string('actor', 64)->nullable();
                $table->string('reason_code', 64)->nullable();
                $table->dateTime('status_at', 3);
                $table->timestamps(3);

                $table->unique(['original_id', 'source', 'correction_key'], 'afina_document_corrections_key');
                $table->unique(['original_id', 'document_id'], 'afina_document_corrections_document');
            });
        }

        if (!Schema::hasTable('afina_document_correction_lines')) {
            Schema::create('afina_document_correction_lines', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('correction_id');
                IdentityCollation::apply($table->string('line_key', 191), $driver)->default(''); // '' when the correction names no line
                $table->string('rate', 16);
                $table->string('category', 16)->default('');
                $table->bigInteger('base_delta_minor');
                $table->bigInteger('vat_delta_minor');
                $table->bigInteger('original_base_minor')->nullable(); // of the named line as issued, when the source told
                $table->bigInteger('original_vat_minor')->nullable();

                $table->index(['correction_id'], 'afina_document_correction_lines_correction');
            });
        }

        if (!Schema::hasTable('afina_document_correction_settlements')) {
            Schema::create('afina_document_correction_settlements', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('correction_id');
                $table->string('kind', 16); // refund|external_refund|payment|offset|retained
                IdentityCollation::apply($table->string('ref', 191), $driver);
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->date('settled_on')->nullable();
                $table->string('evidence', 191)->nullable();
                $table->string('actor', 64)->nullable();
                $table->dateTime('created_at', 3);

                $table->unique(['correction_id', 'kind', 'ref'], 'afina_document_correction_settlements_key');
                $table->index(['kind', 'ref'], 'afina_document_correction_settlements_ref');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_document_correction_settlements');
        Schema::dropIfExists('afina_document_correction_lines');
        Schema::dropIfExists('afina_document_corrections');
    }
};
