<?php

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** An issued invoice of order 42 over 123.00, paid in full, and what the tests ask of it. */
function afinaDecisionSetup(object $test): void
{
    $test->invoice = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $test->ledger = new CorrectionLedger();
    $test->decisions = new CorrectionDecisions();
    $test->payment = DB::table('afina_payments')->insertGetId([
        'uuid' => (string) Str::uuid(), 'connection_id' => (string) Str::uuid(), 'provider' => 'mock', 'environment' => 'test',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '42', 'context' => '{}',
        'amount_minor' => 12300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300,
        'create_operation_key' => 'checkout:' . Str::uuid(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $test->duties = fn (): array => array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], (new CorrectionQueries())->position($test->invoice)->duties);
    $test->seen = fn (string $id): string => $test->decisions->options($test->invoice)[$id]['seen'] ?? 'gone';
    $test->find = fn (string $id): CorrectionRecord => (new CorrectionQueries())->find($id);
}

function afinaDecisionRefund(int $paymentId, int $amount, string $status = 'confirmed'): string
{
    $uuid = (string) Str::uuid();
    DB::table('afina_refunds')->insert(['uuid' => $uuid, 'payment_id' => $paymentId, 'parent_fact_id' => (string) Str::uuid(), 'amount_minor' => $amount,
        'currency' => 'EUR', 'status' => $status, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $status === 'confirmed' && DB::table('afina_payments')->where('id', $paymentId)->increment('refunded_minor', $amount);

    return $uuid;
}

function afinaDecisionNote(string $invoiceId, string $externalId, int $base, int $vat, mixed ...$override): string
{
    return afinaDocRegistry()->record(afinaDocInvoice(...$override + [
        'kind' => LegalDocument::CREDIT_NOTE, 'externalId' => $externalId, 'series' => 'DB', 'number' => 'DB-' . $externalId,
        'totals' => new DocumentTotals(new Money($base + $vat, 'EUR'), new Money($base, 'EUR'), new Money($vat, 'EUR'),
            [['rate' => '23', 'base_minor' => $base, 'vat_minor' => $vat, 'category' => 'S']]),
        'links' => [DocumentLink::order('scommerce', '42'), DocumentLink::document($invoiceId, 'corrects')],
    ]))->document->id;
}

function afinaDecisionCredit(object $test, string $key, int $base, int $vat, mixed ...$more): Correction
{
    return new Correction($test->invoice, 'efaktura', $key, 'EUR', [new CorrectionLine('23', -$base, -$vat, 'S')], ...$more);
}

/** The stable code of a refusal, or `accepted`. */
function afinaDecisionRefused(Closure $call): string
{
    try {
        $call();
    } catch (CorrectionException $e) {
        return $e->reason;
    } catch (AdminFailure $e) {
        return $e->extra['refusal'] ?? $e->error;
    }

    return 'accepted';
}

/** A credit of 50.00 settled by the refund, whose credit note was voided: withdrawn, with the refund still on it. */
function afinaDecisionWithdrawn(object $test, string $refund, string $key = 'cn-old'): CorrectionRecord
{
    $note = afinaDecisionNote($test->invoice, $key, 4065, 935);
    $credit = $test->ledger->record(new Correction($test->invoice, 'efaktura', $key, 'EUR', documentId: $note));
    $test->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 5000, 'EUR'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    return $test->ledger->withdraw($credit->id, 'issuer_voided');
}

/** A withdrawn credit of 24.60 settled by money that is no aFina refund. */
function afinaDecisionOutside(object $test, string $kind = Settlement::EXTERNAL_REFUND, ?string $ref = 'bank-1'): CorrectionRecord
{
    $note = afinaDecisionNote($test->invoice, 'cn-out', 2000, 460);
    $credit = $test->ledger->record(new Correction($test->invoice, 'efaktura', 'cn-out', 'EUR', documentId: $note));
    $test->ledger->settle($credit->id, new Settlement($kind, $ref ?? $test->invoice, 2460, 'EUR', '2027-01-14', 'statement 1', 'efaktura'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    return $test->ledger->withdraw($credit->id, 'issuer_voided');
}
