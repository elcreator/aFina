<?php

require_once __DIR__ . '/manager.php';

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationSource;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\ScanPage;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\Reconciliation\Unavailable;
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

function afinaOrderSubject(string $id = '42'): Subject
{
    return Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $id]);
}

function afinaZohoInvoice(string $id = '9001', string $organization = 'org-1'): EntityIdentity
{
    return new EntityIdentity('zoho', 'live', 'invoice', $id, 'c1', $organization);
}

/** An invoicing service and the shop's orders, as a connector's source reads them. It lists its calls and has nothing to write with. */
class AfinaFakeReconciliationSource implements ReconciliationSource
{
    /** @var array<array-key, array<string, mixed>> invoices by id; one that is not here is deleted */
    public array $invoices = [];
    /** @var array<array-key, array<string, mixed>> by order id */
    public array $orders = [];
    /** @var array<array-key, string> order id by invoice id */
    public array $links = [];
    /** @var array<array-key, string> Unavailable reasons by invoice id, or `throw` */
    public array $unreadable = [];
    /** @var list<list<string>> invoice ids of each page */
    public array $pages = [];
    /** Whether the list has the whole invoice, or its revision and total only. */
    public bool $detailed = true;
    public bool $cutShort = false;
    /** How often links() was asked. */
    public int $asked = 0;
    /** Runs between the reading of the service and the recording of it. */
    public ?Closure $meanwhile = null;
    /** @var list<string> */
    public array $calls = [];

    public function provider(): string
    {
        return 'zoho';
    }

    public function schema(string $entityType): EntitySchema
    {
        return afinaInvoiceSchema();
    }

    public function scan(ScanRequest $request): ScanPage
    {
        $number = (int) ($request->cursor['page'] ?? 0);
        $this->calls[] = "scan {$number}";
        $entities = [];

        foreach ($this->pages[$number] ?? [] as $id) {
            $invoice = $this->invoices[$id];
            $entities[$id] = $this->observation($this->detailed ? $invoice : ['total' => $invoice['total'], 'rev' => $invoice['rev'] ?? null]);
        }

        $more = isset($this->pages[$number + 1]);

        return new ScanPage($entities, ['page' => $more ? $number + 1 : 0], $more, !$this->cutShort);
    }

    public function links(array $identities): array
    {
        $this->asked++;
        $out = [];

        foreach ($identities as $identity) {
            if (isset($this->links[$identity->stableId])) {
                $out[$identity->stableId] = afinaOrderSubject($this->links[$identity->stableId]);
            }
        }

        return $out;
    }

    public function readExternal(EntityIdentity $identity): Observation
    {
        $this->calls[] = "read {$identity->stableId}";
        $unreadable = $this->unreadable[$identity->stableId] ?? null;
        $observation = match (true) {
            $unreadable === 'throw' => throw new RuntimeException('cURL error 28'),
            $unreadable !== null => Observation::unavailable($unreadable),
            !isset($this->invoices[$identity->stableId]) => Observation::deleted(DeletionEvidence::notFoundById('GET /organizations/org-1')),
            default => $this->observation($this->invoices[$identity->stableId]),
        };
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        $meanwhile !== null && $meanwhile();

        return $observation;
    }

    public function readLocal(Subject $local, EntityIdentity $identity): Observation
    {
        return Observation::present($this->orders[$local->entityId]);
    }

    /** @param array<string, mixed> $invoice */
    private function observation(array $invoice): Observation
    {
        $revision = $invoice['rev'] ?? null;
        unset($invoice['rev']);

        return Observation::present($invoice, $revision);
    }
}

/** @return array{0: Reconciliation, 1: ReconciliationQueries, 2: ReconciliationPoller, 3: AfinaFakeReconciliationSource} */
function afinaReconciliation(): array
{
    $source = new AfinaFakeReconciliationSource();
    $sources = new ReconciliationSources();
    $sources->add($source);
    $queries = new ReconciliationQueries();
    $reconciliation = new Reconciliation(afinaValues(), $queries);

    return [$reconciliation, $queries, new ReconciliationPoller($reconciliation, $queries, new CheckpointRepository(), $sources), $source];
}
