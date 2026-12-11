<?php

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../finance.php';

/** SQLite DDL drops lengths, so read the blueprint the migration builds instead. */
function afinaWidenedColumns(string $file): array
{
    $recorder = new class {
        public array $columns = [];

        public function table(string $table, Closure $callback): void
        {
            $blueprint = new Blueprint(DB::connection(), $table);
            $callback($blueprint);
            foreach ($blueprint->getColumns() as $column) {
                $this->columns[$table . '.' . $column->name] = [$column->type, $column->length, (bool) $column->change];
            }
        }
    };
    Schema::swap($recorder);
    (require afinaPath('database/migrations/' . $file))->up();

    return $recorder->columns;
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

it('widens the event correlation id column to varchar(64)', function () {
    expect(afinaWidenedColumns('2026_12_25_000001_widen_afina_event_correlation_id.php'))
        ->toBe(['afina_events.correlation_id' => ['string', 64, true]]);
});

it('widens the transaction correlation id column to varchar(64)', function () {
    expect(afinaWidenedColumns('2026_12_25_000002_widen_afina_finance_transaction_correlation_id.php'))
        ->toBe(['afina_transactions.correlation_id' => ['string', 64, true]]);
});

it('round-trips a 64-byte correlation id on events and transactions', function () {
    $this->app->instance('app', $this->app);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    DB::transaction(static fn () => app(InternalPayments::class)->capture(new InternalCapture(
        source: 'giftcard', reference: '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51', money: new Money(2500, 'EUR'),
        environment: 'test', ledgerKind: 'final', commerceSource: 'scommerce', orderLocalId: '813',
    )));
    $id = str_repeat('a1', 32);
    DB::table('afina_events')->update(['correlation_id' => $id]);
    DB::table('afina_transactions')->update(['correlation_id' => $id]);

    expect(DB::table('afina_events')->value('correlation_id'))->toBe($id)
        ->and(DB::table('afina_transactions')->value('correlation_id'))->toBe($id);
});
