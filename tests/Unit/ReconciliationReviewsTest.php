<?php

require_once __DIR__ . '/../reconciliation.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\Reconciliation\ReconciliationReviews;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    [$this->store, $this->queries, $this->poller, $this->source] = afinaReconciliation();
    $sources = new ReconciliationSources();
    $sources->add($this->source);
    $this->reviews = new ReconciliationReviews($this->store, $this->queries, $this->poller, $sources);
    $this->id = afinaZohoInvoice('1');
    $this->source->links = ['1' => '42'];
    $this->source->orders = ['42' => afinaInvoice()];
    $this->source->invoices = ['1' => afinaInvoice()];
    $this->poller->recheck($this->id);
    $this->edit = function (array $with): void {
        $this->source->invoices['1'] = afinaInvoice($with);
        $this->poller->recheck($this->id);
    };
});

afterEach(fn () => Carbon::setTestNow());

it('shows a difference with both sides and what was agreed, without personal values', function () {
    ($this->edit)(['total' => '130', 'customer' => 'Jana Nováková']);
    $item = $this->reviews->open(1)[0];
    $row = $item->toArray();

    expect($this->reviews->openCount())->toBe(1)->and($item->code)->toBe(Reconciliation::EXTERNAL_CHANGE)->and($item->subject)->toBe('order:42')
        ->and($item->closableBy)->toBe(ReviewItem::CLOSABLE_ACTIONS_ONLY)->and(array_column($row['actions'], 'key'))->toBe(['recheck', 'accept'])
        ->and($row['details']['total'])->toContain('130')->toContain('120')->and($row['details']['customer'])->toContain('****')
        ->and(json_encode($row, JSON_UNESCAPED_UNICODE))->not->toContain('Jana')
        ->and(fn () => $this->reviews->dismiss($item->id, 'm', ''))->toThrow(ReviewException::class);
});

it('accepts the difference that was shown and no other', function () {
    ($this->edit)(['total' => '130']);
    $shown = $this->reviews->open(1)[0]->id;
    ($this->edit)(['total' => '140']);

    expect(fn () => $this->reviews->resolveWithInputs($shown, 'accept', 'manager:1', 'ok', []))->toThrow(ReviewException::class);

    $now = $this->reviews->open(1)[0]->id;
    $this->reviews->resolveWithInputs($now, 'accept', 'manager:1', 'ok', ['evidence' => 'mail of 2027-01-19']);
    expect($this->reviews->openCount())->toBe(0)->and($this->queries->history($this->queries->find($this->id)->id, 'decided')[0]['data']['evidence'])->toBe('mail of 2027-01-19')
        // sent twice
        ->and(fn () => $this->reviews->resolveWithInputs($now, 'accept', 'manager:1', 'ok', []))->toThrow(ReviewException::class);

    ($this->edit)(['total' => '150']);
    expect($this->reviews->openCount())->toBe(1);
});

it('closes the case when a reading finds the repair, and keeps it when the reading fails', function () {
    ($this->edit)(['total' => '130']);
    $id = $this->reviews->open(1)[0]->id;
    $this->source->unreadable = ['1' => Unavailable::TIMEOUT];
    expect(fn () => $this->reviews->resolveWith($id, 'recheck', 'm', ''))->toThrow(ReviewException::class)->and($this->reviews->openCount())->toBe(1);

    $this->source->unreadable = [];
    $this->source->invoices['1'] = afinaInvoice();
    $this->reviews->resolveWith($id, 'recheck', 'm', '');
    expect($this->reviews->openCount())->toBe(0);
});

it('keeps the case when the entity is linked to another local one now', function () {
    ($this->edit)(['total' => '130']);
    $id = $this->reviews->open(1)[0]->id;
    $this->source->links['1'] = '77';
    $this->source->orders['77'] = afinaInvoice();

    expect(fn () => $this->reviews->resolveWith($id, 'recheck', 'm', ''))->toThrow(ReviewException::class, 'linked to')->and($this->reviews->openCount())->toBe(1);
});

it('offers only another reading for what cannot be read, and nothing without the package', function () {
    ($this->edit)(['total' => new Unavailable()]);
    $item = $this->reviews->open(1)[0];
    expect(array_column($item->toArray()['actions'], 'key'))->toBe(['recheck'])
        ->and(fn () => $this->reviews->resolveWith($item->id, 'accept', 'm', ''))->toThrow(ReviewException::class);

    $without = new ReconciliationReviews($this->store, $this->queries, $this->poller, new ReconciliationSources());
    expect($without->open(1)[0]->actions)->toBe([])->and(fn () => $without->resolveWith($item->id, 'recheck', 'm', ''))->toThrow(ReviewException::class);
});

it('has a text for every code', function () {
    $lang = require afinaPath('lang/en/global.php');

    foreach ((new ReflectionClass(Reconciliation::class))->getConstants() as $code) {
        if (is_string($code) && str_starts_with($code, 'RECONCILE_')) {
            expect($lang)->toHaveKeys(['review_' . strtolower($code), 'review_' . strtolower($code) . '_remedy']);
        }
    }
});

it('is wired by the provider', function () {
    (new Elcreator\aFina\aFinaServiceProvider($this->app))->register();

    expect($this->app->make(ReconciliationPoller::class))->toBeInstanceOf(ReconciliationPoller::class)
        ->and($this->app->make(ReconciliationSources::class))->toBe($this->app->make(ReconciliationSources::class))
        ->and($this->app->make(ReviewSources::class)->get('reconciliation'))->toBeInstanceOf(ReconciliationReviews::class);
});

it('deletes the records of an erased subject itself, keeps those of its documents and records it no more', function () {
    putenv('AFINA_ERASURE_PEPPER=' . bin2hex(random_bytes(32)));
    $buyer = new EntityIdentity('zoho', 'live', 'contact', 'contact-777', 'c1', 'org-1');
    $customer = Subject::of(['source' => 'scommerce', 'entity_type' => 'customer', 'entity_id' => '42']);
    $side = Observation::present(afinaInvoice());

    try {
        $this->store->agree($buyer, afinaInvoiceSchema(), $customer, $side, $side);
        $data = new SubjectData();
        $subject = new SubjectSelector([['type' => 'customer', 'id' => '42']]);

        expect($data->counts($subject)['reconciliations'])->toBe(1)->and($data->erase($subject, 'dpo', 'request')['summary']['reconciliations'])->toBe(1)
            ->and($this->queries->find($buyer))->toBeNull()->and($this->queries->find($this->id))->not->toBeNull()
            ->and(DB::table('afina_reconciliation_log')->distinct()->count('reconciliation_id'))->toBe(1)
            ->and(fn () => $this->store->requestRecheck($buyer))->toThrow(ReconciliationException::class);
    } finally {
        putenv('AFINA_ERASURE_PEPPER');
    }
});

it('records an erased customer with a numeric id no more, and other entities with the same number still', function (bool $recorded) {
    putenv('AFINA_ERASURE_PEPPER=' . bin2hex(random_bytes(32)));
    $contact = static fn (string $type = 'contact', string $connection = 'c1') => new EntityIdentity('zoho', 'live', $type, '4600000777', $connection, 'org-1');
    $side = Observation::present(afinaInvoice());

    try {
        if ($recorded) {
            $this->store->agree($contact(), afinaInvoiceSchema(), Subject::of(['source' => 'scommerce', 'entity_type' => 'customer', 'entity_id' => '42']), $side, $side);
        } else {
            (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'contact', 'customer', '42', connectionId: 'c1'), '4600000777'));
        }

        (new SubjectData())->erase(new SubjectSelector([['type' => 'customer', 'id' => '42']]), 'dpo', 'request');

        // The connector still reports the link.
        $this->source->links['4600000777'] = '42';
        $this->source->invoices['4600000777'] = afinaInvoice();
        $this->source->pages = [['4600000777']];
        $this->poller->poll(new ScanRequest('zoho', 'live', 'contact', 'c1', 'org-1'));
        expect($this->queries->find($contact()))->toBeNull()->and(fn () => $this->store->requestRecheck($contact()))->toThrow(ReconciliationException::class);

        $this->poller->poll(new ScanRequest('zoho', 'live', 'invoice', 'c1', 'org-1'));
        expect($this->queries->find($contact('invoice'))?->classification)->toBe('unchanged')
            ->and($this->store->requestRecheck($contact(connection: 'c2'))->id)->not->toBe('')
            // The rule for webhooks is as before.
            ->and((new Erasures())->namesErased(['4600000777'], 'c1'))->toBeFalse();
    } finally {
        putenv('AFINA_ERASURE_PEPPER');
    }
})->with(['with a record' => true, 'with a reference only' => false]);

it('keeps out the erased entity alone, not the same id in another organization or environment', function (string $id) {
    putenv('AFINA_ERASURE_PEPPER=' . bin2hex(random_bytes(32)));
    $contact = static fn (string $environment = 'live', string $organization = 'org-1', string $type = 'contact') => new EntityIdentity('zoho', $environment, $type, $id, 'c1', $organization);
    $side = Observation::present(afinaInvoice());

    try {
        $this->store->agree($contact(), afinaInvoiceSchema(), Subject::of(['source' => 'scommerce', 'entity_type' => 'customer', 'entity_id' => '42']), $side, $side);
        (new SubjectData())->erase(new SubjectSelector([['type' => 'customer', 'id' => '42']]), 'dpo', 'request');

        expect(fn () => $this->store->requestRecheck($contact()))->toThrow(ReconciliationException::class)
            ->and($this->store->requestRecheck($contact(organization: 'org-2'))->identity->organization)->toBe('org-2')
            ->and($this->store->requestRecheck($contact('test'))->identity->environment)->toBe('test')
            ->and($this->store->requestRecheck($contact(organization: ''))->identity->organization)->toBe('')
            ->and($this->store->requestRecheck($contact(type: 'invoice'))->identity->entityType)->toBe('invoice')
            // A replayed webhook tells no organization.
            ->and((new Erasures())->namesErased([$id], 'c1'))->toBe(!ctype_digit($id));
    } finally {
        putenv('AFINA_ERASURE_PEPPER');
    }
})->with(['digits' => '4600000777', 'letters' => 'contact-777']);

it('keeps an entity erased by its reference out of every organization, and out of the environments it may mean', function (string $id, string $environment, bool $test) {
    putenv('AFINA_ERASURE_PEPPER=' . bin2hex(random_bytes(32)));
    $contact = static fn (string $environment, string $organization) => new EntityIdentity('zoho', $environment, 'contact', $id, 'c1', $organization);

    try {
        (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'contact', 'customer', '42', 'c1', $environment), $id));
        (new SubjectData())->erase(new SubjectSelector([['type' => 'customer', 'id' => '42']]), 'dpo', 'request');

        foreach (['org-1', 'org-2', ''] as $organization) {
            expect(fn () => $this->store->requestRecheck($contact('live', $organization)))->toThrow(ReconciliationException::class);
        }

        $erased = static fn () => (new Erasures())->isEntityErased($contact('test', 'org-1'));
        expect($erased())->toBe($test);
    } finally {
        putenv('AFINA_ERASURE_PEPPER');
    }
})->with(['digits' => '4600000777', 'letters' => 'contact-777'])->with(['an environment' => ['live', false], 'the default environment' => ['', true]]);

it('keeps out an id whose erasure did not know the entity, in the whole connection', function (Closure $erase, string $id) {
    putenv('AFINA_ERASURE_PEPPER=' . bin2hex(random_bytes(32)));
    $contact = static fn (string $connection, string $organization) => new EntityIdentity('zoho', 'live', 'contact', $id, $connection, $organization);

    try {
        $erase($id);

        expect(fn () => $this->store->requestRecheck($contact('c1', 'org-1')))->toThrow(ReconciliationException::class)
            ->and(fn () => $this->store->requestRecheck($contact('c1', 'org-2')))->toThrow(ReconciliationException::class)
            ->and($this->store->requestRecheck($contact('c2', 'org-1'))->identity->connectionId)->toBe('c2');
    } finally {
        putenv('AFINA_ERASURE_PEPPER');
    }
})->with([
    'a version without reconciliation' => [fn (string $id) => (new Erasures())->remember('e-old', ['42', $id], [['c1', $id]])],
    // The second one knows more, which takes nothing from the first.
    'and another erasure of one organization' => [function (string $id) {
        (new Erasures())->remember('e-old', ['42', $id], [['c1', $id]]);
        (new Erasures())->remember('e-new', [Erasures::entity('zoho', 'c1', 'contact', $id, 'live', 'org-1')], [], [['c1', $id]]);
    }],
    'a webhook receipt only' => [function (string $id) {
        DB::table('afina_webhook_receipts')->insert(['id' => 'r1', 'provider' => 'zoho', 'connection_id' => 'c1', 'dedup_key' => $id, 'body' => '{}', 'body_size' => 2,
            'body_hash' => 'sha256:aa', 'state' => 'processed', 'received_at' => now()]);
        (new SubjectData())->erase(new SubjectSelector([], [$id]), 'dpo', 'request');
    }],
])->with(['letters' => 'contact-777', 'digits only' => '4600000777', 'short' => 'c-77']);

it('forgets an erased entity that waited for its link, and does not let it wait again', function (bool $referenced) {
    putenv('AFINA_ERASURE_PEPPER=' . bin2hex(random_bytes(32)));
    $waiting = static fn () => DB::table('afina_reconciliation_unlinked')->orderBy('id')->get()->map(static fn ($row) => "{$row->entity_type} {$row->stable_id}")->all();
    $poll = function () {
        foreach (['contact', 'invoice'] as $type) {
            $this->poller->poll(new ScanRequest('zoho', 'live', $type, 'c1', 'org-1'));
        }
    };

    try {
        $this->source->links = [];
        $this->source->invoices = ['777' => afinaInvoice(), '888' => afinaInvoice()];
        $this->source->pages = [['777', '888']];
        $poll();
        expect($waiting())->toBe(['contact 777', 'contact 888', 'invoice 777', 'invoice 888']);

        if ($referenced) {
            (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'contact', 'customer', '42', connectionId: 'c1'), '777'));
        }

        // An id the person names is one of any type.
        $left = $referenced ? ['contact 888', 'invoice 777', 'invoice 888'] : ['contact 888', 'invoice 888'];
        (new SubjectData())->erase($referenced ? new SubjectSelector([['type' => 'customer', 'id' => '42']]) : new SubjectSelector([], ['777']), 'dpo', 'request');
        expect($waiting())->toBe($left);

        $poll();
        expect($waiting())->toBe($left);

        $this->source->links = ['777' => '42'];
        $poll();
        expect($this->queries->find(new EntityIdentity('zoho', 'live', 'contact', '777', 'c1', 'org-1')))->toBeNull();
    } finally {
        putenv('AFINA_ERASURE_PEPPER');
    }
})->with(['by its reference' => true, 'by its id' => false]);

it('is decided from the manager, by a manager who may, and not dismissed', function () {
    $this->app = afinaManagerBoot();
    $this->app->singleton(ReviewSources::class);
    $sources = new ReconciliationSources();
    $sources->add($this->source);
    $this->app->make(ReviewSources::class)->add(new ReconciliationReviews($this->store, $this->queries, $this->poller, $sources, $this->app->make('translator')));
    $this->poller->recheck($this->id);
    ($this->edit)(['lines' => [afinaLine(['unit_net' => '120', 'tax_rate' => '0', 'tax_code' => 'Z'])]]);
    $base = ['source' => 'reconciliation', 'id' => $this->reviews->open(1)[0]->id, 'reason' => 'As the accountant says', 'confirm' => '1'];
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    // Both versions of the line are there to compare, at an equal total.
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'reconciliation'])->getContent();
    expect($page)->toContain('TEE / 1 / 100 / 20 / S')->toContain('TEE / 1 / 120 / 0 / Z')->toContain('Accept the difference')->not->toContain('Test Buyer');

    afinaManagerPost('reviewDismiss', $base);
    expect($this->reviews->openCount())->toBe(1);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    afinaManagerPost('reviewAct', $base + ['action' => 'accept']);
    expect($this->reviews->openCount())->toBe(1);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    afinaManagerPost('reviewAct', $base + ['action' => 'accept', 'inputs' => ['evidence' => 'mail of 2027-01-19']]);
    $decision = $this->queries->history($this->queries->find($this->id)->id, 'decided')[0];
    expect($this->reviews->openCount())->toBe(0)->and($decision['reason'])->toBe('As the accountant says')->and($decision['data']['evidence'])->toBe('mail of 2027-01-19')
        // The next reading finds it as agreed.
        ->and($this->poller->recheck($this->id)->outcome)->toBe('same');
});
