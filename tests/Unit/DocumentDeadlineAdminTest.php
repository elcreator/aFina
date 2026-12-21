<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Console\DocumentDeadlinesCommand;
use Elcreator\aFina\Documents\DeadlineWatcher;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Mcp\Tools\DocumentsTool;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot()); // the clock stands at 2027-01-15 09:30 UTC
    $deadline = static fn (string $kind, string $due) => new DocumentDeadline($kind, $due, 'Europe/Bratislava', 'SK 222/2004 § 85o');
    // Overdue (last day 2027-01-14), approaching (2027-01-15) and far (2027-02-15).
    $this->late = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [$deadline('report_by', '2027-01-14')]))->document->id;
    $this->soon = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-2', number: 'FA-2027-0002', deadlines: [$deadline('issue_by', '2027-01-15')]))->document->id;
    $this->far = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-3', number: 'FA-2027-0003', deadlines: [$deadline('report_by', '2027-02-15')]))->document->id;
    $this->ops = function (array $permissions, string $channel = Access::MANAGER): Operations {
        afinaMcpAs(7, $permissions);

        return new Operations(Container::getInstance(), new Access(7, $channel));
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('filters documents by an approaching or overdue deadline by the clock, before and after the watcher ran', function () {
    $viewer = ($this->ops)([Permissions::VIEW]);
    $before = [array_column($viewer->documents(['deadline' => 'overdue'])['documents'], 'id'), array_column($viewer->documents(['deadline' => 'approaching'])['documents'], 'id')];

    $this->app->make(DeadlineWatcher::class)->run();
    $list = $viewer->documents(['deadline' => 'overdue']);

    expect($before)->toBe([[$this->late], [$this->soon]])
        ->and(array_column($list['documents'], 'id'))->toBe([$this->late])
        ->and($list['deadlines'])->toBe(['approaching' => 1, 'overdue' => 1])
        ->and($list['documents'][0]['deadlines'][0])->toMatchArray(['kind' => 'report_by', 'due' => '2027-01-14', 'state' => 'overdue',
            'due_at' => '2027-01-14T23:00:00.000Z', 'basis' => 'SK 222/2004 § 85o'])
        ->and(array_column($viewer->documents(['deadline' => 'approaching'])['documents'], 'id'))->toBe([$this->soon])
        ->and($viewer->documents([])['total'])->toBe(3)
        ->and($viewer->documentDeadlineCounts())->toBe(['approaching' => 1, 'overdue' => 1])
        ->and(fn () => $viewer->documents(['deadline' => 'soon']))->toThrow(AdminFailure::class, 'approaching or overdue');
});

it('waives a deadline only with afina_manage and a reason, shows the reason on the manager pages only, and refuses an unknown one', function () {
    $args = ['document' => $this->late, 'kind' => 'report_by', 'reason' => 'Reported on paper by Jana Nováková'];

    expect(fn () => ($this->ops)([Permissions::VIEW])->documentDeadlineWaive($args))->toThrow(AdminFailure::class, 'afina_manage')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->documentDeadlineWaive(['reason' => ''] + $args))->toThrow(AdminFailure::class, 'reason')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->documentDeadlineWaive(['kind' => 'deliver_by'] + $args))->toThrow(AdminFailure::class, 'No deliver_by')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->documentDeadlineWaive(['document' => 'x'] + $args))->toThrow(AdminFailure::class, 'uuid');

    $waived = ($this->ops)([Permissions::VIEW, Permissions::MANAGE])->documentDeadlineWaive($args);
    $holder = ($this->ops)([Permissions::VIEW, Permissions::DOCUMENTS])->documents(['number' => 'FA-2027-0001'])['documents'][0]['deadlines'][0];
    $agent = ($this->ops)([Permissions::VIEW, Permissions::DOCUMENTS], Access::MCP)->documents(['number' => 'FA-2027-0001']);
    afinaDocRegistry()->fulfil($this->soon, 'issue_by');

    expect($waived['deadline'])->toMatchArray(['state' => 'waived', 'waived_by' => 'manager:7', 'waive_reason' => 'Reported on paper by Jana Nováková'])
        ->and($holder)->toMatchArray(['state' => 'waived', 'waive_reason' => 'Reported on paper by Jana Nováková'])
        ->and($agent['documents'][0]['deadlines'][0]['state'])->toBe('waived')
        ->and(json_encode($agent, JSON_UNESCAPED_UNICODE))->not->toContain('Nováková')
        ->and(($this->ops)([Permissions::VIEW])->documentDeadlineCounts())->toBe(['approaching' => 0, 'overdue' => 0])
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->documentDeadlineWaive(['document' => $this->soon, 'kind' => 'issue_by', 'reason' => 'x']))
            ->toThrow(AdminFailure::class, 'fulfilled already');
});

it('shows the deadline filter, the overdue badge, each deadline and the waive form to managers only', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $viewer = (string) afinaManagerGet(['tab' => 'documents', 'deadline' => 'overdue'])->getContent();
    $overview = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $manager = (string) afinaManagerGet(['tab' => 'documents', 'deadline' => 'overdue'])->getContent();

    expect($viewer)->toContain('FA-2027-0001')
        ->and($viewer)->not->toContain('FA-2027-0002')
        ->and($viewer)->toContain('name="deadline"')
        ->and($viewer)->toContain('Overdue deadlines: 1')
        ->and($viewer)->toContain('SK 222/2004 § 85o')
        ->and($viewer)->toContain('2027-01-14')
        ->and($viewer)->toContain('aFina does not check that they are legally right')
        ->and($viewer)->not->toContain('documents/deadlines/waive')
        ->and($overview)->toContain('title="Documents with an overdue deadline: 1"')
        ->and($manager)->toContain('documents/deadlines/waive')
        ->and($manager)->toContain('name="kind" value="report_by"');
});

it('waives from the manager page and comes back to the documents tab', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    $response = afinaManagerPost('deadlineWaive', ['document' => $this->late, 'kind' => 'report_by', 'reason' => 'Not applicable',
        'return' => http_build_query(['tab' => 'documents', 'deadline' => 'overdue'])]);
    $page = (string) afinaManagerGet(['tab' => 'documents', 'notice' => 'deadline_waived'])->getContent();

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toContain('tab=documents')->toContain('deadline=overdue')->toContain('notice=deadline_waived')
        ->and($page)->toContain('Deadline waived.')
        ->and($page)->toContain('Waived')
        ->and(afinaDocQueries()->deadlines($this->late)[0]->state)->toBe('waived');
});

it('shows a deadline that no longer applies with its code, off the overdue list and without a waive form', function () {
    afinaDocRegistry()->noLongerApplies($this->late, 'report_by', 'INVOICE_CANCELLED', 'doc-77');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $page = (string) afinaManagerGet(['tab' => 'documents', 'number' => 'FA-2027-0001'])->getContent();

    expect($page)->toContain('No longer applies')->toContain('INVOICE_CANCELLED')->toContain('doc-77')
        ->and($page)->not->toContain('documents/deadlines/waive')
        ->and(($this->ops)([Permissions::VIEW])->documentDeadlineCounts()['overdue'])->toBe(0)
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->documentDeadlineWaive(['document' => $this->late, 'kind' => 'report_by', 'reason' => 'x']))
            ->toThrow(AdminFailure::class, 'no longer applies already');
});

it('filters afina.document.list by deadline for agents', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);

    $overdue = afinaMcpCall(DocumentsTool::class, ['deadline' => 'overdue']);
    $wrong = afinaMcpCall(DocumentsTool::class, ['deadline' => 'later']);

    expect($overdue['ok'])->toBeTrue()
        ->and(array_column($overdue['data']['documents'], 'id'))->toBe([$this->late])
        ->and($overdue['data']['documents'][0]['deadlines'][0]['state'])->toBe('open')
        ->and($overdue['data']['deadlines'])->toBe(['approaching' => 1, 'overdue' => 1])
        ->and($wrong['ok'])->toBeFalse();
})->skip(fn () => !class_exists(Laravel\Mcp\Server\Tool::class), 'needs laravel/mcp');

it('runs the watcher from its command and reports what it moved', function () {
    [$code, $out] = afinaRunCommand(new DocumentDeadlinesCommand(), [], $this->app->make(DeadlineWatcher::class));
    [, $again] = afinaRunCommand(new DocumentDeadlinesCommand(), [], $this->app->make(DeadlineWatcher::class));

    expect($code)->toBe(0)
        ->and($out)->toBe('[afina:documents:deadlines] warned 1, overdue 1, failed 0.')
        ->and($again)->toBe('[afina:documents:deadlines] warned 0, overdue 0, failed 0.');
});

it('schedules afina:documents:deadlines once, every five minutes by default or as configured', function () {
    afinaSchedule($this->app);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $provider->boot();
    Artisan::forgetBootstrappers();
    $default = afinaScheduled($this->app, 'afina:documents:deadlines');

    $this->app = afinaBoot();
    $this->app['config']->set('cms.settings.aFina.documents.deadlines.every_minutes', 1);
    afinaSchedule($this->app);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    Artisan::forgetBootstrappers();

    expect($default)->toHaveCount(1)
        ->and($default[0]->expression)->toBe('*/5 * * * *')
        ->and($default[0]->withoutOverlapping)->toBeTrue()
        ->and(afinaScheduled($this->app, 'afina:documents:deadlines')[0]->expression)->toBe('* * * * *');
});
