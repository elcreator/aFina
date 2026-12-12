<?php

use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Payments\TransactionJournal;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

function afinaJournalRow(object $payment, string $providerFactId, FactKind $type): void
{
    TransactionJournal::insert($payment, 'conn-1', $type, [
        'uuid' => (string) Illuminate\Support\Str::uuid(),
        'fact_id' => Elcreator\aFina\Events\IntegrationEvent::newId(),
        'amount_minor' => 500,
        'currency' => 'EUR',
        'provider_fact_id' => $providerFactId,
        'parent_fact_id' => null,
        'effect_code' => 'captured',
        'occurred_at' => '2026-12-06 10:00:00.000',
        'recorded_at' => '2026-12-06 10:00:00.000',
        'evidence_hash' => str_repeat('0', 64),
        'metadata' => '{}',
        'correlation_id' => AFINA_FINANCE_CORRELATION,
        'causation_id' => 'test',
        'event_id' => Elcreator\aFina\Events\IntegrationEvent::newId(),
    ]);
}

it('journals a row in the provider account of its payment and finds it by provider fact id and type only there', function () {
    $payment = afinaFinancePayment(afinaFinancePay());
    afinaJournalRow($payment, 'cap_1', FactKind::CAPTURE);
    $row = DB::table('afina_transactions')->first();

    expect([(int) $row->payment_id, $row->connection_id, $row->provider, $row->account_key, $row->environment, $row->type])
        ->toBe([(int) $payment->id, 'conn-1', $payment->provider, $payment->account_key, $payment->environment, 'capture'])
        ->and(TransactionJournal::findFor($payment, 'cap_1', FactKind::CAPTURE)?->uuid)->toBe($row->uuid)
        ->and(TransactionJournal::findFor($payment, 'cap_1', FactKind::REFUND))->toBeNull()
        ->and(TransactionJournal::findFor($payment, 'cap_2', FactKind::CAPTURE))->toBeNull()
        ->and(TransactionJournal::find((string) $payment->provider, 'acct_other', (string) $payment->environment, 'cap_1', FactKind::CAPTURE))->toBeNull()
        ->and(TransactionJournal::find((string) $payment->provider, (string) $payment->account_key, 'live', 'cap_1', FactKind::CAPTURE))->toBeNull();
});
