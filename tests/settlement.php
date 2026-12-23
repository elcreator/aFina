<?php

require_once __DIR__ . '/manager.php';

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Settlement\SettlementBalance;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementLedger;
use Elcreator\aFina\Settlement\SettlementPage;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Settlement\SettlementReviews;
use Elcreator\aFina\Settlement\SettlementScope;
use Elcreator\aFina\Settlement\SettlementSource;
use Elcreator\aFina\Settlement\SettlementSources;
use Elcreator\aFina\Settlement\SettlementStatement;

/** Settlement fixtures, required by the settlement tests. Demo values only, no real provider. */

/** A provider's report: it answers with the movements of a period, a few per page. */
final class AfinaFakeSettlements implements SettlementSource
{
    /** @var array<string, SettlementEntry> by id, in the order reported */
    public array $entries = [];
    /** @var array<string, array<string, array{0: string|null, 1: string|null}>> start of the period => "balance currency" => opening, closing */
    public array $balances = [];
    public string $asOf = '2027-03-10T08:00:00.000Z';
    public int $perPage = 100;
    /** @var list<SettlementEntry> movements every reading lists, whatever period it is of */
    public array $stray = [];
    /** The page that comes twice, as when entries are added while a list is read. */
    public ?int $repeatPage = null;
    public ?int $failAt = null;
    public ?int $cutAt = null;
    /** What the page at cutAt says of itself. */
    public ?string $cutReason = null;
    public ?string $cutNote = null;
    /** @var array{0: string, 1: string}|null opening and closing in EUR the page at cutAt tells besides the first page's balances */
    public ?array $cutBalance = null;
    /** @var list<int> the pages asked for, in order */
    public array $asked = [];
    public bool $loop = false;
    /** The page the last one leads back to, a circle that takes more than one page. */
    public ?int $backTo = null;
    public int $calls = 0;

    public function __construct(private string $name = 'fakepay')
    {
    }

    public function provider(): string
    {
        return $this->name;
    }

    public function add(SettlementEntry ...$entries): self
    {
        foreach ($entries as $entry) {
            $this->entries[$entry->sourceId] = $entry;
        }

        return $this;
    }

    public function balance(string $month, ?string $opening, ?string $closing, string $currency = 'EUR', string $balance = SettlementEntry::MAIN): self
    {
        $this->balances["{$month}-01T00:00:00.000Z"]["{$balance} {$currency}"] = [$opening, $closing];

        return $this;
    }

    public function movements(SettlementRequest $request): SettlementPage
    {
        $this->calls++;
        $page = $request->cursor['page'] ?? 1;
        $again = $request->cursor['again'] ?? false;
        $this->asked[] = $page;

        if ($page === $this->failAt) {
            throw new RuntimeException('503 from the provider');
        }

        $all = array_values(array_filter($this->entries, static fn (SettlementEntry $e) => $e->postedAt >= $request->from && $e->postedAt < $request->to));
        $all = [...$all, ...$this->stray];
        $balances = [];

        foreach ($page === 1 ? $this->balances[$request->from] ?? [] : [] as $key => [$opening, $closing]) {
            [$balance, $currency] = explode(' ', $key);
            $money = static fn (?string $amount) => $amount === null ? new Unavailable(Unavailable::NOT_EXPOSED) : Money::fromDecimalString($amount, $currency);
            $balances[] = new SettlementBalance($money($opening), $money($closing), $currency, $balance);
        }

        if ($page === $this->cutAt && $this->cutBalance !== null) {
            $balances[] = new SettlementBalance(afinaSettleMoney($this->cutBalance[0]), afinaSettleMoney($this->cutBalance[1]), 'EUR', SettlementEntry::MAIN);
        }

        $next = match (true) {
            $this->loop => ['page' => 1],
            $page === $this->repeatPage && !$again => ['page' => $page, 'again' => true],
            $page * $this->perPage < count($all) => ['page' => $page + 1],
            $this->backTo !== null => ['page' => $this->backTo],
            default => null,
        };

        $cut = $page === $this->cutAt;

        return new SettlementPage(array_slice($all, ($page - 1) * $this->perPage, $this->perPage), $this->asOf, $balances, $next, !$cut,
            $cut ? $this->cutReason : null, $cut ? $this->cutNote : null);
    }
}

function afinaSettleMoney(string $amount, string $currency = 'EUR'): Money
{
    return Money::fromDecimalString($amount, $currency);
}

/** @param array<string, mixed> $with a `fee` in the entry's currency, '' for one nobody told */
function afinaMovement(string $id, string $kind, string $amount, string $day, array $with = []): SettlementEntry
{
    $currency = $with['currency'] ?? 'EUR';
    $fee = $with['fee'] ?? '0';
    unset($with['currency'], $with['fee']);

    return new SettlementEntry(...$with + ['sourceId' => $id, 'kind' => $kind, 'amount' => afinaSettleMoney($amount, $currency), 'postedAt' => "{$day}T12:00:00.000Z",
        'fees' => match ($fee) {
            '' => new Unavailable(Unavailable::NOT_REPORTED),
            '0' => [],
            default => [new PaymentFee(afinaSettleMoney($fee, $currency))],
        }]);
}

function afinaSettleScope(string $environment = 'live', string $account = 'acct_1', string $connection = 'c1'): SettlementScope
{
    return new SettlementScope('fakepay', $environment, $connection, $account);
}

/** @return array{0: AfinaFakeSettlements, 1: SettlementImporter, 2: SettlementQueries, 3: SettlementReviews, 4: SettlementLedger} */
function afinaSettlements(): array
{
    $source = new AfinaFakeSettlements();
    $sources = new SettlementSources();
    $sources->add($source);
    $ledger = new SettlementLedger();
    $queries = new SettlementQueries();

    return [$source, new SettlementImporter($sources, $ledger, $queries), $queries, new SettlementReviews($ledger), $ledger];
}

/** A month such as 2027-01. */
function afinaMonth(string $month, ?SettlementScope $scope = null): SettlementRequest
{
    $from = new DateTimeImmutable("{$month}-01T00:00:00Z");

    return new SettlementRequest($scope ?? afinaSettleScope(), $from, $from->modify('+1 month'));
}

function afinaReadMonth(SettlementImporter $importer, string $month, ?SettlementScope $scope = null): SettlementStatement
{
    $request = afinaMonth($month, $scope);

    return $importer->import($request->scope, $request->from, $request->to);
}
