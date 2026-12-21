<?php

require_once __DIR__ . '/../settings.php';

use AfinaTests\Settings\FakeRoutingKind;
use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\SettingsActivateCommand;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Settings\SettingReviews;
use Elcreator\aFina\Settings\SettingSubject;
use Elcreator\aFina\Settings\SettingUse;
use Elcreator\aFina\Settings\SettingUses;
use Illuminate\Support\Facades\DB;

/** Changes for a later business date, and the version each transaction keeps. The clock starts at 2026-12-06 10:00 UTC. */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->mappings = $this->app->make(MappingRepository::class);
    $this->uses = $this->app->make(SettingUses::class);
    $this->tax = MappingSettingKind::key('tax', 'SK', '', 'live');
    $this->rules = FakeRoutingKind::key();
    $this->mappings->put(new MappingChange('tax', 'SK', 'S20', environment: 'live'));
    $this->newYear = EffectiveDate::on('2027-01-01', 'Europe/Bratislava');
    $this->taxCode = fn () => $this->mappings->getExact(new MappingQuery('tax', 'SK', '', 'live'))?->value;
    $this->order = static fn (string $id, string $purpose = 'invoice') => new SettingSubject('scommerce', 'order', $id, 'live', $purpose);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('starts a business day at its first moment in the named time zone', function () {
    expect($this->newYear->at->format('Y-m-d H:i:s e'))->toBe('2026-12-31 23:00:00 UTC')
        ->and(EffectiveDate::on('2027-07-01', 'Europe/Bratislava')->at->format('Y-m-d H:i'))->toBe('2027-06-30 22:00')
        // The clocks skipped midnight there that day.
        ->and(EffectiveDate::on('2018-11-04', 'America/Sao_Paulo')->at->format('Y-m-d H:i'))->toBe('2018-11-04 03:00')
        ->and(afinaSettingRefusal(fn () => EffectiveDate::on('2027-02-30', 'Europe/Bratislava')))->toBe('invalid')
        ->and(afinaSettingRefusal(fn () => EffectiveDate::on('2027-01-01', '')))->toBe('invalid')
        ->and(afinaSettingRefusal(fn () => EffectiveDate::on('2027-01-01', '+01:00')))->toBe('invalid');
});

it('applies a planned change across midnight, not before', function () {
    $change = afinaDecide([new SettingProposal($this->tax, 'S23'), new SettingProposal($this->rules, [['provider' => 'books']])], $this->newYear);
    Carbon::setTestNow('2026-12-31 22:59:59');
    $early = afinaSettings()->activateDue();
    $before = ($this->taxCode)();
    Carbon::setTestNow('2026-12-31 23:00:40');
    $due = afinaSettings()->activateDue();
    $again = afinaSettings()->activateDue();
    $latest = afinaSettingHistory()->latest($this->tax);
    $done = afinaSettingHistory()->change($change->id);

    expect([$change->status, $change->effectiveOn, $change->timeZone])->toBe(['scheduled', '2027-01-01', 'Europe/Bratislava'])
        ->and($early)->toBe(['applied' => [], 'review' => []])->and($before)->toBe('S20')
        ->and($due)->toBe(['applied' => [$change->id], 'review' => []])->and($again)->toBe(['applied' => [], 'review' => []])
        ->and(($this->taxCode)())->toBe('S23')
        // In force since midnight, though the run came later.
        ->and($latest->inForceAt->format('Y-m-d H:i:s'))->toBe('2026-12-31 23:00:00')
        ->and($done->appliedAt->format('H:i:s'))->toBe('23:00:40')
        ->and($done->actor)->toBe('manager:5')
        ->and($latest->changeId)->toBe($change->id);
});

it('refuses a date that has begun, a second plan for a setting and a hidden value', function () {
    $c = afinaFakeConnection();
    afinaDecide([new SettingProposal($this->tax, 'S23')], $this->newYear);
    $secret = new SettingProposal(ConnectionSettingKind::key($c), ['base_url' => 'https://shop:pa55word@erp.example.test']);

    expect(afinaSettingRefusal(fn () => afinaSettings()->preview([new SettingProposal($this->tax, 'S5')], EffectiveDate::on('2026-12-06', 'Europe/Bratislava'))))->toBe('not_future')
        ->and(afinaSettingRefusal(fn () => afinaDecide([new SettingProposal($this->tax, 'S5')], EffectiveDate::on('2027-02-01', 'Europe/Bratislava'))))->toBe('already_scheduled')
        ->and(afinaSettingRefusal(fn () => afinaDecide([$secret], $this->newYear)))->toBe('hidden_value')
        ->and(afinaRows('afina_setting_changes'))->not->toContain('pa55word');
});

it('answers a plan sent twice with the first one, also after its date', function () {
    $proposals = [new SettingProposal($this->tax, 'S23')];
    $token = afinaSettings()->preview($proposals, $this->newYear)->token;
    $first = afinaSettings()->apply($proposals, $token, 'manager:5', null, $this->newYear);
    $second = afinaSettings()->apply($proposals, $token, 'manager:5', null, $this->newYear);
    Carbon::setTestNow('2027-01-02 10:00:00');
    $late = afinaSettings()->apply($proposals, $token, 'manager:5', null, $this->newYear);

    expect([$second->id, $late->id, $late->status])->toBe([$first->id, $first->id, 'applied'])
        ->and(afinaSettingHistory()->revisions($this->tax))->toHaveCount(2);
});

it('leaves a plan to a person when a setting moved meanwhile, and applies nothing of it', function () {
    $change = afinaDecide([new SettingProposal($this->rules, [['provider' => 'books']]), new SettingProposal($this->tax, 'S23')], $this->newYear);
    $this->mappings->put(new MappingChange('tax', 'SK', 'S19', environment: 'live', expectedRevision: 1));
    $open = afinaSettings()->preview([new SettingProposal($this->tax, 'S5')])->toArray()['items'][0]['open_changes'];
    Carbon::setTestNow('2027-01-01 08:00:00');
    $report = afinaSettings()->activateDue();
    $reviews = new SettingReviews(afinaSettings(), afinaSettingHistory());
    [$item] = $reviews->open(1);
    $count = $reviews->openCount();
    $reviews->resolve($item->id, 'manager:6', 'S19 is right');

    expect(array_column($open, 'id'))->toBe([$change->id])
        ->and($report)->toBe(['applied' => [], 'review' => [$change->id]])
        ->and(($this->taxCode)())->toBe('S19')
        ->and(DB::table('afina_settings')->count())->toBe(0)
        ->and($count)->toBe(1)
        ->and($item->code)->toBe('SETTING_CHANGE_NOT_APPLIED')
        ->and($item->title)->toContain('2027-01-01')
        ->and($reviews->openCount())->toBe(0)
        ->and(afinaSettingHistory()->change($change->id)->toArray())->toMatchArray(['status' => 'cancelled', 'code' => 'stale', 'closed_by' => 'manager:6', 'closed_reason' => 'S19 is right'])
        ->and(fn () => $reviews->resolve($item->id, 'manager:6', ''))->toThrow(ReviewException::class);
});

it('checks a plan again on its date', function (string $fault, string $code) {
    afinaDecide([new SettingProposal($this->tax, 'S23'), new SettingProposal($this->rules, [['provider' => 'books']])], $this->newYear);
    $fault === 'the service is gone' ? FakeRoutingKind::$known = ['ledger'] : FakeRoutingKind::$file = ['live' => [['provider' => 'ledger']]];
    Carbon::setTestNow('2027-01-01 08:00:00');
    afinaSettings()->activateDue();

    expect(($this->taxCode)())->toBe('S20')->and(afinaSettingHistory()->recent('needs_review')[0]->code)->toBe($code);
})->with([['the service is gone', 'invalid'], ['the file sets it now', 'managed_elsewhere']]);

it('tries a plan again after a fault of the moment', function () {
    $change = afinaDecide([new SettingProposal($this->rules, [['provider' => 'books']]), new SettingProposal($this->tax, 'S23')], $this->newYear);
    Carbon::setTestNow('2027-01-01 08:00:00');
    FakeRoutingKind::$failWrite = new RuntimeException('database is gone');
    $failed = afinaSettings()->activateDue();
    $during = [afinaSettingHistory()->change($change->id)->status, ($this->taxCode)()];
    FakeRoutingKind::$failWrite = null;

    expect($failed)->toBe(['applied' => [], 'review' => []])->and($during)->toBe(['scheduled', 'S20'])
        ->and(afinaSettings()->activateDue()['applied'])->toBe([$change->id])
        ->and(($this->taxCode)())->toBe('S23');
});

it('withdraws a plan', function () {
    $change = afinaDecide([new SettingProposal($this->tax, 'S23')], $this->newYear);
    $closed = afinaSettings()->cancel($change->id, 'manager:6', 'too early');
    Carbon::setTestNow('2027-01-02 08:00:00');
    afinaSettings()->activateDue();

    expect([$closed->status, $closed->closedBy, $closed->closedReason])->toBe(['cancelled', 'manager:6', 'too early'])
        ->and(($this->taxCode)())->toBe('S20')
        ->and(afinaSettingRefusal(fn () => afinaSettings()->cancel($change->id, 'manager:6')))->toBe('not_found');
});

it('keeps the version a transaction started with when it is retried after the switch', function () {
    afinaDecide([new SettingProposal($this->tax, 'S23')], $this->newYear);
    $started = $this->uses->use(($this->order)('41'), $this->tax);
    Carbon::setTestNow('2027-01-01 08:00:00');
    $retry = $this->uses->use(($this->order)('41'), $this->tax);
    $new = $this->uses->use(($this->order)('42'), $this->tax);
    // Placed at 23:50 local time, taken up after midnight.
    $late = $this->uses->use(($this->order)('43'), $this->tax, new DateTimeImmutable('2026-12-31 23:50:00', new DateTimeZone('Europe/Bratislava')));
    // Placed right after midnight, before any run applied the plan.
    $first = $this->uses->use(($this->order)('44'), $this->tax, new DateTimeImmutable('2027-01-01 00:00:01', new DateTimeZone('Europe/Bratislava')));

    expect([$started->value, $started->superseded])->toBe(['S20', false])
        ->and([$retry->value, $retry->superseded, $retry->revision->revision])->toBe(['S20', true, 1])
        ->and([$new->value, $late->value, $first->value])->toBe(['S23', 'S20', 'S23'])
        ->and($late->basis)->toBe('in_force');
});

it('takes the plan into account when no run has applied it yet', function () {
    afinaDecide([new SettingProposal($this->tax, 'S23')], $this->newYear);
    Carbon::setTestNow('2026-12-31 23:00:01');

    expect($this->uses->use(($this->order)('41'), $this->tax)->value)->toBe('S23');
});

it('keeps the version of past transactions through later changes, a revert and a deletion', function () {
    $this->uses->use(($this->order)('41'), $this->tax);
    afinaAdvance(60);
    $change = afinaDecide([new SettingProposal($this->tax, 'S23')]);
    $this->uses->use(($this->order)('42'), $this->tax);
    afinaAdvance(60);
    afinaDecide(afinaSettings()->revert($change->id));
    afinaAdvance(60);
    afinaDecide([new SettingProposal($this->tax, null)]);
    $used = fn (string $id) => array_map(static fn (array $u) => [$u['purpose'], $u['revision']->revision, $u['revision']->value], $this->uses->of('scommerce', 'order', $id, 'live'));

    expect($used('41'))->toBe([['invoice', 1, 'S20']])
        ->and($used('42'))->toBe([['invoice', 2, 'S23']])
        ->and($used('99'))->toBe([])
        ->and($this->uses->use(($this->order)('42'), $this->tax)->value)->toBe('S23')
        ->and($this->uses->use(($this->order)('42', 'refund'), $this->tax)->value)->toBeNull();
});

it('says when the version is only assumed and when there was no setting', function () {
    $old = $this->uses->use(($this->order)('7'), $this->tax, new DateTimeImmutable('2025-03-01 12:00:00 UTC'));
    $none = $this->uses->use(($this->order)('7'), MappingSettingKind::key('tax', 'HU', '', 'live'));

    expect([$old->basis, $old->value])->toBe(['assumed', 'S20'])
        ->and([$none->revision, $none->value, $none->needsReview()])->toBe([null, null, false]);
});

it('stops a transaction for a person while a due plan is open or a hidden value is gone', function () {
    $c = afinaFakeConnection();
    $erp = ConnectionSettingKind::key($c);
    $write = fn (array $config) => $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'acme', 'active', $config, $this->repo->get($c->id())->configRevision()));
    $write(['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY']);
    $hidden = $this->uses->use(($this->order)('41'), $erp);
    $write(['base_url' => 'https://erp.example.test', 'api_key_env' => 'OTHER_KEY']);
    $gone = $this->uses->use(($this->order)('41'), $erp);

    $plan = afinaDecide([new SettingProposal($this->tax, 'S23')], $this->newYear);
    $this->mappings->put(new MappingChange('tax', 'SK', 'S19', environment: 'live', expectedRevision: 1));
    Carbon::setTestNow('2027-01-01 08:00:00');
    $open = $this->uses->use(($this->order)('50'), $this->tax);
    $older = $this->uses->use(($this->order)('51'), $this->tax, new DateTimeImmutable('2026-12-20 12:00:00 UTC'));
    $stored = DB::table('afina_setting_uses')->where('entity_id', '50')->count();
    afinaSettings()->cancel($plan->id, 'manager:5');

    expect($hidden->value['api_key_env'])->toBe('ERP_KEY')
        ->and([$gone->review, $gone->value])->toBe([SettingUse::VALUE_GONE, null])
        ->and([$open->review, $open->value, $stored])->toBe([SettingUse::PLAN_OPEN, null, 0])
        ->and($older->value)->toBe('S19')
        ->and($this->uses->use(($this->order)('50'), $this->tax)->value)->toBe('S19')
        ->and(afinaRows('afina_setting_uses', 'afina_setting_revisions'))->not->toContain('ERP_KEY');
});

it('stops only the transactions whose setting the open plan changes', function () {
    $hungary = MappingSettingKind::key('tax', 'HU', '', 'live');
    $this->mappings->put(new MappingChange('tax', 'HU', 'S27', environment: 'live'));
    afinaDecide([new SettingProposal($this->tax, 'S23'), new SettingProposal($hungary, 'S27')], $this->newYear);
    $this->mappings->put(new MappingChange('tax', 'SK', 'S19', environment: 'live', expectedRevision: 1));
    Carbon::setTestNow('2027-01-01 08:00:00');
    $changed = $this->uses->use(($this->order)('60'), $this->tax);
    $same = $this->uses->use(($this->order)('60'), $hungary);

    expect((new SettingReviews(afinaSettings(), afinaSettingHistory()))->openCount())->toBe(1)
        ->and($changed->review)->toBe(SettingUse::PLAN_OPEN)
        ->and([$same->review, $same->value, $same->revision?->revision])->toBe([null, 'S27', 1])
        ->and(DB::table('afina_setting_uses')->where('entity_id', '60')->pluck('target')->all())->toBe([$hungary->hash]);
});

it('stops a started transaction when a hidden value was changed past aFina', function () {
    $c = afinaFakeConnection();
    $erp = ConnectionSettingKind::key($c);
    $config = ['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY'];
    $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'acme', 'active', $config, $c->configRevision()));
    $this->uses->use(($this->order)('41'), $erp);
    // A status alone raises the revision number too; the hidden value is the same.
    $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'acme', 'degraded', null, $this->repo->get($c->id())->configRevision()));
    $retry = $this->uses->use(($this->order)('41'), $erp);
    $plan = afinaDecide([new SettingProposal($erp, ['timeout' => 5, 'api_key_env' => SecretMask::MASK] + $config)], $this->newYear);
    DB::table('afina_connections')->update(['config' => json_encode(['api_key_env' => 'OTHER_KEY'] + $config)]);
    $gone = $this->uses->use(($this->order)('41'), $erp);
    $older = $this->uses->use(($this->order)('40'), $erp, new DateTimeImmutable('2026-12-06 10:00:00 UTC'));
    afinaAdvance(60);
    $new = $this->uses->use(($this->order)('42'), $erp);
    Carbon::setTestNow('2027-01-01 08:00:00');
    $report = afinaSettings()->activateDue();

    expect([$retry->review, $retry->value['api_key_env']])->toBe([null, 'ERP_KEY'])
        ->and([$gone->review, $gone->value])->toBe([SettingUse::VALUE_GONE, null])
        ->and([$new->review, $new->value['api_key_env']])->toBe([null, 'OTHER_KEY'])
        ->and($report['review'])->toBe([$plan->id])
        ->and(afinaSettingHistory()->change($plan->id)->code)->toBe('stale');
});

it('keeps settings apart that differ only in their connection', function (string $id) {
    [$first, $second, $none] = array_map(static fn (string $connection) => new SettingKey('invoice_routing', $id, 'live', $connection), ['c-1', 'c-2', '']);
    $rules = static fn (string $provider) => [['provider' => $provider]];
    $kind = $this->app->make(SettingKinds::class)->get('invoice_routing');
    afinaDecide([new SettingProposal($first, $rules('books')), new SettingProposal($second, $rules('ledger'))]);
    $history = afinaSettingHistory();

    expect([$kind->value($first), $kind->value($second), $kind->value($none)])->toBe([$rules('books'), $rules('ledger'), null])
        ->and(array_column($history->revisions($first), 'value'))->toBe([$rules('books')])
        ->and(array_column($history->revisions($second), 'value'))->toBe([$rules('ledger')])
        ->and($history->latest($second)->key->connectionId)->toBe('c-2')
        ->and($history->latest($none))->toBeNull()
        ->and(afinaSettings()->preview([new SettingProposal($second, $rules('books'))])->items[0]->current->value)->toBe($rules('ledger'));

    $plan = afinaDecide([new SettingProposal($first, $rules('ledger'))], $this->newYear);
    expect(array_column($history->open($first), 'id'))->toBe([$plan->id])
        ->and($history->open($second))->toBe([]);

    $used = array_map(fn (SettingKey $key) => $this->uses->use(($this->order)('70'), $key)->value, [$first, $second, $none]);
    afinaDecide([new SettingProposal($second, $rules('books'))]);
    Carbon::setTestNow('2027-01-01 08:00:00');
    $report = afinaSettings()->activateDue();

    expect($used)->toBe([$rules('books'), $rules('ledger'), null])
        ->and($report['review'])->toBe([])
        ->and([$kind->value($first), $kind->value($second), $kind->value($none)])->toBe([$rules('ledger'), $rules('books'), null])
        ->and($this->uses->use(($this->order)('70'), $first)->value)->toBe($rules('books'))
        ->and($this->uses->use(($this->order)('70'), $second)->value)->toBe($rules('ledger'))
        ->and(DB::table('afina_settings')->orderBy('connection_id')->pluck('connection_id')->all())->toBe(['c-1', 'c-2']);
})->with(['an indexed id' => ['rules'], 'an id kept as its hash' => [str_repeat('r', 300)]]);

it('keeps environments apart and asks outside transactions', function () {
    expect(fn () => $this->uses->use(new SettingSubject('scommerce', 'order', '41', 'test'), $this->tax))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DB::transaction(fn () => $this->uses->use(($this->order)('41'), $this->tax)))->toThrow(LogicException::class);
});

it('delivers nothing while a due plan cannot be applied, and goes on with the new settings or a review', function () {
    $subscriptions = new Elcreator\aFina\Events\SubscriptionRegistry();
    $delivered = new ArrayObject();
    $subscriptions->register(new class ($delivered, $this->taxCode) implements Elcreator\aFina\Delivery\EventSubscriberInterface {
        public function __construct(private ArrayObject $delivered, private Closure $taxCode)
        {
        }

        public function id(): string
        {
            return 'books';
        }

        public function eventTypes(): array
        {
            return ['OrderCreated'];
        }

        public function handle(Elcreator\aFina\Events\IntegrationEvent $event): Elcreator\aFina\Delivery\DeliveryOutcome
        {
            $this->delivered[] = $event->source_entity_id . ' with ' . ($this->taxCode)();

            return Elcreator\aFina\Delivery\DeliveryOutcome::succeeded();
        }
    });
    $this->app->instance(Elcreator\aFina\Events\SubscriptionRegistry::class, $subscriptions);
    $deliver = static fn () => afinaRunCommand(new Elcreator\aFina\Console\DeliverCommand(), [], new Elcreator\aFina\Delivery\DeliveryWorker($subscriptions,
        new Elcreator\aFina\Outbox\EventStore(), Elcreator\aFina\Delivery\Backoff::fromConfig([]), new Elcreator\aFina\Delivery\Heartbeat()), afinaSettings());
    $plan = static fn (array $proposals, string $day) => afinaDecide($proposals, EffectiveDate::on($day, 'Europe/Bratislava'))->id;
    $rule = fn (string $provider) => new SettingProposal($this->rules, [['provider' => $provider]]);
    $fault = new RuntimeException('database is gone');

    // A fault of the moment: the order waits for the new tax code.
    $first = $plan([$rule('books'), new SettingProposal($this->tax, 'S23')], '2027-01-01');
    // The scheduler was late: the time counts from the first attempt, not from the date.
    Carbon::setTestNow('2027-01-01 08:00:00');
    afinaMcpEvent('41');
    FakeRoutingKind::$failWrite = $fault;
    [$code, $text] = $deliver();
    $held = [$delivered->getArrayCopy(), afinaSettings()->overdue(), afinaSettingHistory()->change($first)->message];
    $beat = (new Elcreator\aFina\Delivery\Heartbeat())->isFresh('deliver', 10);
    FakeRoutingKind::$failWrite = null;
    $deliver();
    $after = [$delivered->getArrayCopy(), afinaSettings()->overdue(), afinaSettingHistory()->change($first)->message];

    // A fault that lasts: deliveries wait for a while only, then a person decides about the plan.
    $second = $plan([$rule('ledger'), new SettingProposal($this->tax, 'S5')], '2027-02-01');
    Carbon::setTestNow('2027-02-01 08:00:00');
    afinaMcpEvent('42');
    FakeRoutingKind::$failWrite = $fault;
    $deliver();
    afinaAdvance(SettingChanges::HOLD_SECONDS - 1);
    $deliver();
    $waiting = count($delivered);
    afinaAdvance(1);
    $deliver();
    $review = afinaSettingHistory()->change($second);

    expect($code)->toBe(0)->and($text)->toContain("change {$first}")->toContain('claimed 0')
        ->and($held)->toBe([[], [$first], 'The change could not be applied yet (RuntimeException) and is tried again.'])
        ->and($beat)->toBeTrue()
        ->and($after)->toBe([['41 with S23'], [], null])
        ->and($waiting)->toBe(1)
        ->and($delivered->getArrayCopy())->toBe(['41 with S23', '42 with S23'])
        ->and([$review->status, $review->code])->toBe(['needs_review', 'failed'])
        ->and($this->uses->use(($this->order)('42'), $this->tax)->review)->toBe(SettingUse::PLAN_OPEN);
});

it('runs from the command and from the delivery run', function () {
    afinaDecide([new SettingProposal($this->tax, 'S23')], $this->newYear);
    Carbon::setTestNow('2027-01-01 08:00:00');
    $c = afinaFakeConnection();
    DB::table('afina_connections')->update(['config' => '{"base_url":"https://moved.example.test"}']);
    putenv('AFINA_SECRET=' . Elcreator\aFina\Security\Crypt::generateKey());
    [$code, $text] = afinaRunCommand(new SettingsActivateCommand(), [], afinaSettings(), afinaSettingHistory());
    putenv('AFINA_SECRET');
    afinaDecide([new SettingProposal($this->tax, 'S5')], EffectiveDate::on('2027-02-01', 'Europe/Bratislava'));
    Carbon::setTestNow('2027-02-01 08:00:00');
    $worker = new Elcreator\aFina\Delivery\DeliveryWorker(new Elcreator\aFina\Events\SubscriptionRegistry(), new Elcreator\aFina\Outbox\EventStore(),
        Elcreator\aFina\Delivery\Backoff::fromConfig([]), new Elcreator\aFina\Delivery\Heartbeat());
    afinaRunCommand(new Elcreator\aFina\Console\DeliverCommand(), [], $worker, afinaSettings());

    expect([$code, $text])->toBe([0, '[afina:settings:activate] applied 1, waiting for review 0.'])->and(($this->taxCode)())->toBe('S5')
        ->and(afinaSettingHistory()->latest(ConnectionSettingKind::key($c))->value)->toBe(['base_url' => 'https://moved.example.test']);
});
