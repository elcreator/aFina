<?php

require_once __DIR__ . '/manager.php';

use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Values;
use Elcreator\aFina\Security\Crypt;

/** Reconciliation fixtures, required by the reconciliation test files. Demo values only. */

function afinaInvoiceSchema(): EntitySchema
{
    return new EntitySchema([
        FieldSpec::text('currency', clear: true),
        FieldSpec::decimal('total'),
        FieldSpec::date('issue_date'),
        FieldSpec::text('customer'),
        FieldSpec::rows('lines', [
            FieldSpec::text('sku', clear: true),
            FieldSpec::decimal('qty'),
            FieldSpec::decimal('unit_net'),
            FieldSpec::decimal('tax_rate'),
            FieldSpec::text('tax_code', clear: true),
            FieldSpec::text('account', required: false, clear: true),
        ]),
        FieldSpec::text('note', required: false),
        FieldSpec::text('status', FieldSpec::STATUS, FieldSpec::EXTERNAL, clear: true),
        FieldSpec::bool('voided', FieldSpec::STATUS, FieldSpec::LOCAL),
        FieldSpec::decimal('balance', FieldSpec::BALANCE, FieldSpec::EXTERNAL),
    ]);
}

/** @param array<string, mixed> $with */
function afinaLine(array $with = []): array
{
    return $with + ['sku' => 'TEE', 'qty' => '1', 'unit_net' => '100', 'tax_rate' => '20', 'tax_code' => 'S', 'account' => '604'];
}

/** €100 and €20 VAT. @param array<string, mixed> $with */
function afinaInvoice(array $with = []): array
{
    return $with + ['currency' => 'EUR', 'total' => '120.00', 'issue_date' => '2026-12-01', 'customer' => 'Test Buyer', 'lines' => [afinaLine()], 'note' => null,
        'status' => 'draft', 'voided' => false, 'balance' => '120'];
}

function afinaValues(): Values
{
    static $crypt = null;
    $crypt ??= new Crypt(Crypt::generateKey());

    return new Values(static fn () => $crypt);
}
