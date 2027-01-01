<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Manager\FlashedNotice;
use Elcreator\aFina\Manager\ModuleController;
use Elcreator\aFina\Mcp\Tools\ReviewActTool;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Reconciliation\CaseAction;
use Elcreator\aFina\Review\PreviewsReviewAction;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewCase;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewLink;
use Elcreator\aFina\Review\ReviewNotice;
use Elcreator\aFina\Review\ReviewPreview;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Review\ReviewTable;
use Elcreator\aFina\Review\ShowsReviewCase;
use Elcreator\aFina\Security\Permissions;

/** Splits a refund over the lines of an invoice: 30 details, a table, two amounts, a preview and a notice. */
final class SplitReviewSource implements PreviewsReviewAction, ResolvesWithNotice, ShowsReviewCase
{
    public array $decisions = [];
    public array $previews = [];
    public bool $open = true;
    public string $rate = '20';
    public string $version = '1';
    public ?ReviewNotice $notice = null;
    public ?Throwable $previewFails = null;
    public string $confirm = '';
    public array $more = [];

    public function key(): string
    {
        return 'split';
    }

    public function label(): string
    {
        return 'Split';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return (int) $this->open;
    }

    public function open(int $page, array $filters = []): array
    {
        return $page === 1 && $this->open ? [$this->find('7.1')] : [];
    }

    public function find(string $id): ?ReviewItem
    {
        $amount = static fn (string $key) => new ReviewActionInput($key, 'number', 'Line ' . $key, true, scale: 2, min: '0', max: '100');
        $details = [];

        foreach (range(1, 30) as $n) {
            $details["line_{$n}"] = "value {$n}";
        }

        return !$this->open ? null : new ReviewItem($id, 'REFUND_SPLIT', 'order:42', Carbon::parse('2026-12-01'), 'Split the refund', '', $details, [
            new ReviewAction('allocate', 'Allocate', $this->confirm, inputs: [$amount('a'), $amount('b')], preview: true),
            new ReviewAction('record', 'Record the correction', preview: true, peopleOnly: true),
            new ReviewAction('leave', 'Leave it'),
            ...$this->more,
        ], pagedDetails: true);
    }

    public function reviewCase(string $id, bool $personal = false): ?ReviewCase
    {
        $item = $this->find($id);

        return $item === null ? null : new ReviewCase($item, history: [
            ['event' => 'opened', 'action' => null, 'actor' => 'afina', 'at' => '2026-12-01T00:00:00Z', 'revision' => 1, 'reason' => 'typed by a person', 'evidence' => null, 'inputs' => []],
        ], table: new ReviewTable(['Line', 'Amount'], [['Shoes', '60.00'], ['Token ' . str_repeat('a1B2', 10), null]], 'Lines of the invoice'));
    }

    public function previewAction(string $id, string $action, string $actor, array $inputs): ReviewPreview
    {
        $this->previews[] = [$id, $action, $actor, $inputs];

        if ($this->previewFails !== null) {
            throw $this->previewFails;
        }

        return new ReviewPreview("Credit note at {$this->rate} %", new ReviewTable(['Line', 'Credit'], array_map(null, array_keys($inputs) ?: ['all'], array_values($inputs) ?: ['100.00'])), $this->version);
    }

    public function resolveWithNotice(ReviewDecision $decision): ?ReviewNotice
    {
        $this->decisions[] = $decision;

        return $this->notice;
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        throw new LogicException('resolveWithNotice() takes its place');
    }

    public function resolve(string $id, string $actor, string $reason): void {}

    public function dismiss(string $id, string $actor, string $reason): void {}
}

/** Built for aFina 0.1.83: none of the later interfaces, more than 20 details. */
final class OldReviewSource implements ResolvesWithActionInputs
{
    public array $calls = [];
    public array $extra = [];
    public bool $paged = false;

    public function key(): string
    {
        return 'old';
    }

    public function label(): string
    {
        return 'Old';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return 1;
    }

    public function open(int $page, array $filters = []): array
    {
        return $page === 1 ? [$this->find('1')] : [];
    }

    public function find(string $id): ?ReviewItem
    {
        return new ReviewItem($id, 'OLD', 'order:1', Carbon::parse('2026-12-01'), 'Old', '', array_fill_keys(array_map(static fn ($n) => "d{$n}", range(1, 25)), 'x'),
            [new ReviewAction('go', 'Go', '', false, [['key' => 'note', 'label' => 'Note']]), new ReviewAction('plain', 'Plain'), ...$this->extra], pagedDetails: $this->paged);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->calls[] = [$action];
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $this->calls[] = [$action, $inputs];
    }

    public function resolve(string $id, string $actor, string $reason): void {}

    public function dismiss(string $id, string $actor, string $reason): void {}
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->app->singleton(ReviewSources::class);
    $this->source = new SplitReviewSource();
    $this->old = new OldReviewSource();
    $this->app->make(ReviewSources::class)->add($this->source);
    $this->app->make(ReviewSources::class)->add($this->old);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $this->base = ['source' => 'split', 'id' => '7.1', 'action' => 'allocate'];
    $this->inputs = ['a' => '60', 'b' => '39.5'];
    $this->yes = ['reason' => 'Agreed', 'confirm' => '1'];
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated'], $_SESSION['afina_flashed_notices']);
});

function afinaFeatureFailure(callable $call): ?AdminFailure
{
    try {
        $call();
    } catch (AdminFailure $e) {
        return $e;
    }

    return null;
}

function afinaReviewToken(string $page): string
{
    expect(preg_match('/name="preview_token" value="([0-9a-f]{64})"/', $page, $m))->toBe(1);

    return $m[1];
}

it('takes a number as a decimal string within its scale and limits', function () {
    $money = new ReviewActionInput('m', 'number', 'M', scale: 2, min: '-5', max: '1000');
    $whole = ReviewActionInput::from(['key' => 'w', 'type' => 'number', 'label' => 'W', 'scale' => 0, 'min' => 1]);
    $free = new ReviewActionInput('f', 'number', 'F');

    expect(array_map($money->validate(...), ['12.5', ' 007 ', 9, '-0', '-5.00', '1000', '0.05', '-4.99']))->toBe(['12.50', '7.00', '9.00', '0.00', '-5.00', '1000.00', '0.05', '-4.99'])
        ->and($whole->validate('12'))->toBe('12')
        ->and($free->validate('1.250'))->toBe('1.250')
        ->and($free->validate('123456789012345678.123456789012'))->toBe('123456789012345678.123456789012')
        ->and($money->toArray())->toMatchArray(['type' => 'number', 'scale' => 2, 'min' => '-5', 'max' => '1000'])
        ->and($free->toArray())->not->toHaveKeys(['scale', 'min', 'max']);

    foreach (['12.505', '12,50', '1e2', '+5', '.5', '5.', '1 000', '0x1F', '-5.01', '1000.01', '10000', 12.5, ['1'], true, 'NAN'] as $bad) {
        expect(fn () => $money->validate($bad))->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => $whole->validate('0'))->toThrow(InvalidArgumentException::class, 'at least 1')
        ->and(fn () => $whole->validate('1.0'))->toThrow(InvalidArgumentException::class, 'whole number')
        ->and(fn () => new ReviewActionInput('k', 'text', 'L', scale: 2))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewActionInput('k', 'number', 'L', scale: 13))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewActionInput('k', 'number', 'L', min: '2', max: '1.99'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewActionInput('k', 'number', 'L', scale: 1, min: '0.05'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReviewActionInput::from(['key' => 'k', 'type' => 'number', 'label' => 'L', 'max' => 1.5]))->toThrow(InvalidArgumentException::class);
});

it('previews an action without changing anything and runs it with the token', function () {
    $ops = afinaMcpOps();
    $shown = $ops->reviewPreview(['inputs' => $this->inputs] + $this->base);

    expect($shown['preview'])->toBe(['text' => 'Credit note at 20 %', 'table' => ['columns' => ['Line', 'Credit'], 'rows' => [['a', '60.00'], ['b', '39.50']]]])
        ->and($this->source->decisions)->toBe([]);

    // the same numbers typed another way are the same inputs
    $done = $ops->reviewAct(['inputs' => ['b' => '39.50', 'a' => '060.0'], 'preview_token' => $shown['preview_token']] + $this->base + $this->yes);
    $decision = $this->source->decisions[0];

    expect($done)->toBe(['source' => 'split', 'id' => '7.1', 'status' => 'action', 'action' => 'allocate'])
        ->and([$decision->id, $decision->action, $decision->reason, $decision->inputs])->toBe(['7.1', 'allocate', 'Agreed', ['a' => '60.00', 'b' => '39.50']])
        ->and($decision->actor)->toBe('mcp:' . AFINA_MCP_MANAGER)
        ->and($decision->preview?->version)->toBe('1');
});

it('refuses a missing token, one for other inputs, another review or action, and one whose preview reads otherwise now', function () {
    $ops = afinaMcpOps();
    $token = $ops->reviewPreview(['inputs' => $this->inputs] + $this->base)['preview_token'];
    $act = fn (array $with = []) => afinaFeatureFailure(fn () => $ops->reviewAct($with + ['inputs' => $this->inputs, 'preview_token' => $token] + $this->base + $this->yes))?->error;

    expect(afinaFeatureFailure(fn () => $ops->reviewAct(['inputs' => $this->inputs] + $this->base + $this->yes))?->extra['errors'])->toHaveKey('preview_token')
        ->and($act(['inputs' => ['a' => '60', 'b' => '39.51']]))->toBe('afina.conflict')
        ->and($act(['id' => '7.2']))->toBe('afina.conflict')
        ->and($act(['preview_token' => str_repeat('0', 64)]))->toBe('afina.conflict')
        ->and($act(['preview_token' => $ops->reviewPreview(['action' => 'record'] + $this->base)['preview_token']]))->toBe('afina.conflict');

    $this->source->rate = '23';
    expect($act())->toBe('afina.conflict');

    [$this->source->rate, $this->source->version] = ['20', '2'];
    expect($act())->toBe('afina.conflict');

    [$this->source->version, $this->source->confirm] = ['1', 'Another warning'];
    expect($act())->toBe('afina.conflict')->and($this->source->decisions)->toBe([]);

    $this->source->confirm = '';
    expect($act())->toBeNull()->and($this->source->decisions)->toHaveCount(1);
});

it('checks inputs and permissions before a preview and explains one that cannot be made', function () {
    $ops = afinaMcpOps();
    $preview = fn (array $with = []) => afinaFeatureFailure(fn () => $ops->reviewPreview($with + ['inputs' => $this->inputs] + $this->base));

    expect($preview(['inputs' => ['a' => '101', 'b' => '1']])?->extra['errors'])->toHaveKey('inputs.a')
        ->and($preview(['inputs' => ['a' => 12.5, 'b' => '1']])?->extra['errors'])->toHaveKey('inputs.a')
        ->and($preview(['action' => 'leave', 'inputs' => []])?->error)->toBe('invalid')
        ->and($this->source->previews)->toBe([]);

    $this->source->previewFails = new ReviewException('The lines add up to 99.50, not 100.');
    expect($preview()?->error)->toBe('afina.conflict')->and($preview()?->getMessage())->toContain('99.50');

    $this->source->previewFails = new RuntimeException('dsn with a password');
    expect($preview()?->error)->toBe('refused')->and($preview()?->getMessage())->not->toContain('password');

    $this->source->open = false;
    expect($preview()?->error)->toBe('afina.conflict');

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    expect($preview()?->error)->toBe('forbidden');
});

it('hides and refuses an action with a preview when the source cannot make one', function () {
    $this->old->extra = [new ReviewAction('shown_first', 'Shown first', preview: true)];
    $ops = afinaMcpOps();
    $args = ['source' => 'old', 'id' => '1', 'action' => 'shown_first'];

    expect(array_column($ops->reviews(['source' => 'old'])['sources'][0]['items'][0]['actions'], 'key'))->toBe(['go', 'plain'])
        ->and(afinaFeatureFailure(fn () => $ops->reviewPreview($args))?->error)->toBe('invalid')
        ->and(afinaFeatureFailure(fn () => $ops->reviewAct($args + $this->yes))?->error)->toBe('invalid')
        ->and($this->old->calls)->toBe([]);
});

it('previews, refuses an old token with a fresh preview and runs the action in the manager', function () {
    $list = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'split'])->getContent();
    $first = (string) afinaManagerPost('reviewPreview', $this->base + ['inputs' => $this->inputs, 'return' => 'source=split'])->getContent();
    $token = afinaReviewToken($first);

    expect($list)->toContain('reviews/preview')->toContain('inputmode="decimal"')
        ->and($first)->toContain('Credit note at 20 %')->toContain('<td>39.50</td>')->toContain('name="inputs[a]" value="60.00"')->toContain('Nothing is done yet.');

    $stale = afinaManagerPost('reviewAct', $this->base + $this->yes + ['inputs' => ['a' => '50', 'b' => '39.5'], 'preview_token' => $token]);
    $again = (string) $stale->getContent();

    expect($stale->getStatusCode())->toBe(409)
        ->and($this->source->decisions)->toBe([])
        ->and($again)->toContain('role="alert"')->toContain('<td>50.00</td>')->toContain('value="Agreed"')
        ->and(afinaReviewToken($again))->not->toBe($token);

    $done = afinaManagerPost('reviewAct', $this->base + $this->yes + ['inputs' => ['a' => '50', 'b' => '39.5'], 'preview_token' => afinaReviewToken($again), 'return' => 'source=split&case=7.1&details_page=2']);

    expect($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('notice=review_acted')->not->toContain('case=')->not->toContain('details_page')->not->toContain('note=')
        ->and($this->source->decisions[0]->inputs)->toBe(['a' => '50.00', 'b' => '39.50']);
});

it('shows the refusal in the tab when a preview or a stale action cannot be shown again', function () {
    $bad = afinaManagerPost('reviewPreview', $this->base + ['inputs' => ['a' => 'x', 'b' => '1']]);
    $this->source->open = false;
    $closed = afinaManagerPost('reviewAct', $this->base + $this->yes + ['inputs' => $this->inputs, 'preview_token' => str_repeat('0', 64)]);

    expect($bad->getStatusCode())->toBe(422)->and((string) $bad->getContent())->toContain('a is a number with a point')
        ->and($closed->getStatusCode())->toBe(409)->and((string) $closed->getContent())->toContain('is not open any more');
});

it('shows a notice of the package once after the redirect, without its text in the address', function () {
    $this->source->notice = new ReviewNotice(ReviewNotice::WARNING, 'The refund <b>still</b> has no match.');
    $post = afinaManagerPost('reviewAct', ['action' => 'leave'] + $this->base + $this->yes);
    parse_str((string) parse_url((string) $post->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($post->headers->get('Location'))->not->toContain('match');

    $page = (string) afinaManagerGet($query)->getContent();
    $reload = (string) afinaManagerGet($query)->getContent();

    expect($page)->toContain('Review decision recorded.')->toContain('af-warn" role="alert">The refund &lt;b&gt;still&lt;/b&gt; has no match.')
        ->and($reload)->toContain('Review decision recorded.')->not->toContain('has no match')
        ->and((string) afinaManagerGet(['note' => 'Pay here'] + $query)->getContent())->not->toContain('Pay here');
});

it('keeps only the last few notices of a session', function () {
    $ids = array_map(static fn (int $n) => FlashedNotice::keep(['level' => 'info', 'text' => "n{$n}"]), range(1, 7));

    expect(FlashedNotice::take($ids[1]))->toBeNull()
        ->and(FlashedNotice::take($ids[6]))->toBe(['level' => 'info', 'text' => 'n7'])
        ->and(FlashedNotice::take($ids[6]))->toBeNull()
        ->and(FlashedNotice::take($ids[2]))->toBe(['level' => 'info', 'text' => 'n3'])
        ->and(FlashedNotice::take(['x']))->toBeNull();
});

it('shows the link of a notice with its text, escaped, and gives it to an agent', function () {
    $link = ReviewLink::screen('Settle <b>it</b>', 'documents', ['number' => 'FA "1"&x=2'], 'correction-7');
    $this->source->notice = new ReviewNotice(ReviewNotice::INFO, 'Next step.', $link);
    parse_str((string) parse_url((string) afinaManagerPost('reviewAct', ['action' => 'leave'] + $this->base + $this->yes)->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($link->url)->toBe('?tab=documents&number=FA%20%221%22%26x%3D2#correction-7')
        ->and((string) afinaManagerGet($query)->getContent())
        ->toMatch('~Next step\. <a href="[^"?]*/modules/[0-9a-f]{32}\?tab=documents&amp;number=FA%20%221%22%26x%3D2#correction-7">Settle &lt;b&gt;it&lt;/b&gt;</a>~');

    $this->source->notice = new ReviewNotice(ReviewNotice::INFO, 'Next step.', ReviewLink::screen('aFina::global.tab_documents', 'documents'));

    expect(afinaMcpCall(ReviewActTool::class, ['action' => 'leave', 'confirm' => true] + $this->base)['data']['notice'])
        ->toBe(['level' => 'info', 'text' => 'Next step.', 'link' => ['label' => 'Documents', 'url' => '?tab=documents']])
        ->and((new ReviewNotice(ReviewNotice::INFO, 'x'))->toArray())->toBe(['level' => 'info', 'text' => 'x']);
});

it('links a notice to every screen and filter of aFina and to nothing else', function () {
    foreach (ModuleController::TABS as $tab) {
        expect(ReviewLink::screen('x', $tab, array_fill_keys(ModuleController::FILTERS[$tab], '1'), 'a-1')->isScreen())->toBeTrue();
    }

    foreach (['https://example.com/?tab=documents', '?tab=elsewhere', '?tab=&number=1', '?tab=', '?tab=documents&notice=retried', '?tab=documents&number[]=1', '?tab=documents&tab=plans',
        '?tab=documents&source=x', '?tab=documents#', '?tab=documents#a/b', '?tab=documents&number=' . str_repeat('1', 192)] as $url) {
        expect(fn () => new ReviewNotice('info', 'x', new ReviewLink('x', $url)))->toThrow(InvalidArgumentException::class, 'screen of aFina');
    }

    expect(fn () => new ReviewLink('x', '?tab[]=documents'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReviewLink::screen('x', 'plans'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReviewLink::screen('x', 'documents', ['tab' => 'plans', 'note' => 'n1']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReviewLink::screen(' ', 'documents'))->toThrow(InvalidArgumentException::class)
        ->and(in_array('notice_link', ReviewSources::FEATURES, true))->toBeTrue();
});

it('refuses a notice, a preview or a table that says nothing', function () {
    expect(fn () => new ReviewNotice('danger', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewNotice('info', ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewPreview())->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewTable([], []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewTable(['A', 'B'], [['1']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewTable(['A'], [[1.5]]))->toThrow(InvalidArgumentException::class)
        ->and((new ReviewTable(['A'], array_fill(0, 203, [1])))->toArray())->toMatchArray(['more_rows' => 3])
        ->and((new ReviewTable(['A'], array_fill(0, 203, [1])))->toArray()['rows'])->toHaveCount(200);
});

it('gives an agent the same preview and notice', function () {
    $this->source->notice = new ReviewNotice(ReviewNotice::INFO, 'aFina::global.notice_review_acted');
    $preview = afinaMcpCall(ReviewActTool::class, $this->base + ['inputs' => $this->inputs, 'preview' => true]);
    $person = afinaReviewToken((string) afinaManagerPost('reviewPreview', $this->base + ['inputs' => $this->inputs])->getContent());

    expect($preview['ok'])->toBeTrue()
        ->and(array_keys($preview['data']))->toBe(['source', 'id', 'status', 'action', 'preview', 'preview_token'])
        ->and($preview['data']['status'])->toBe('preview')
        ->and($preview['data']['preview']['text'])->toBe('Credit note at 20 %')
        ->and($preview['data']['preview_token'])->toBe($person)
        ->and($this->source->decisions)->toBe([]);

    $run = $this->base + ['inputs' => $this->inputs, 'preview_token' => $person];

    expect(afinaMcpCall(ReviewActTool::class, $run)['ok'])->toBeFalse() // still confirms
        ->and(afinaMcpCall(ReviewActTool::class, ['preview' => 'maybe', 'confirm' => true] + $run)['ok'])->toBeFalse()
        ->and($this->source->decisions)->toBe([])
        ->and(afinaMcpCall(ReviewActTool::class, ['confirm' => true] + $run)['data']['notice'])->toBe(['level' => 'info', 'text' => 'Review decision recorded.']);
});

it('lets an agent see and preview a people-only action but never run it', function () {
    $args = ['action' => 'record'] + $this->base;
    $listed = afinaMcpCall(ReviewsTool::class, ['source' => 'split'])['data']['sources'][0]['items'][0]['actions'];
    $preview = afinaMcpCall(ReviewActTool::class, $args + ['preview' => true]);
    $run = afinaMcpCall(ReviewActTool::class, $args + ['preview_token' => $preview['data']['preview_token'], 'confirm' => true]);

    expect($listed[1])->toMatchArray(['key' => 'record', 'preview' => true, 'people_only' => true])
        ->and($listed[0])->not->toHaveKey('people_only')
        ->and($preview['data']['people_only'])->toBeTrue()
        ->and($run['ok'])->toBeFalse()->and($run['data']['error'])->toBe('refused')->and($run['data']['message'])->toContain('Only a person')
        // the channel decides too, not only the flag of the caller
        ->and(afinaFeatureFailure(fn () => afinaMcpOps()->reviewAct($args + $this->yes + ['preview_token' => $preview['data']['preview_token']]))?->error)->toBe('refused')
        ->and($this->source->decisions)->toBe([]);

    $post = afinaManagerPost('reviewAct', $args + $this->yes + ['preview_token' => $preview['data']['preview_token']]);

    expect($post->getStatusCode())->toBe(303)->and($this->source->decisions[0]->actor)->toBe('manager:' . AFINA_MCP_MANAGER);
});

it('neither previews nor runs for an agent a people-only action without a preview', function () {
    $this->source->more = [new ReviewAction('confirm_note', 'Confirm the credit note', peopleOnly: true)];
    $args = ['action' => 'confirm_note'] + $this->base;
    $preview = afinaMcpCall(ReviewActTool::class, $args + ['preview' => true]);
    $run = afinaMcpCall(ReviewActTool::class, $args + ['confirm' => true]);

    expect($preview['data']['message'])->toContain('has no preview')
        ->and($run['data']['error'])->toBe('refused')->and($run['data']['message'])->not->toContain('preview=true')
        ->and($this->source->previews)->toBe([])
        ->and($this->source->decisions)->toBe([]);
});

it('marks a decision about a difference people-only and tells a package what this version can do', function () {
    expect(CaseAction::settle('entered', 'Entered', 'It closes.', peopleOnly: true)->action->peopleOnly)->toBeTrue()
        ->and(CaseAction::note('ask', 'Ask')->action->toArray())->not->toHaveKey('people_only')
        ->and(CaseAction::write('restore', 'Restore', 'It writes.', Permissions::MANAGE, peopleOnly: true)->action->toArray())->toHaveKey('people_only')
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A', 'people_only' => 1, 'preview' => true]))->peopleOnly->toBeTrue()->preview->toBeTrue()
        ->and(ReviewSources::FEATURES)->toContain('people_only', 'preview', 'notice', 'number_input', 'table', 'paged_details');
});

it('shows the rows and all details on the page of a review and to an agent', function () {
    $list = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'split'])->getContent();
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'split', 'case' => '7.1'])->getContent();
    $agent = afinaMcpCall(ReviewsTool::class, ['source' => 'split', 'case' => '7.1']);
    $case = $agent['data']['case'];

    expect($list)->toContain('line_20: value 20')->not->toContain('line_21')->toContain('And 10 more details.')->toContain('Open the review')
        ->and($page)->toContain('Lines of the invoice')->toContain('<td>60.00</td>')->toContain('<td>Token ********</td>')->toContain('<td>value 30</td>')->not->toContain('Compare both sides')
        ->and($case['item']['details'])->toHaveCount(20)->and($case['item']['details_total'])->toBe(30)
        ->and($case['details'])->toMatchArray(['page' => 1, 'has_more' => false, 'total' => 30])
        ->and($case['details']['rows'][29])->toBe(['name' => 'line_30', 'value' => 'value 30'])
        ->and($case['table'])->toBe(['columns' => ['Line', 'Amount'], 'rows' => [['Shoes', '60.00'], ['Token ********', null]], 'title' => 'Lines of the invoice'])
        ->and($agent['json'])->not->toContain('typed by a person')
        ->and($case)->not->toHaveKeys(['can_reveal', 'personal']);

    $this->source->open = false;

    expect(afinaMcpCall(ReviewsTool::class, ['source' => 'split', 'case' => '7.1'])['data']['error'])->toBe('not_found')
        ->and(afinaMcpCall(ReviewsTool::class, ['case' => '7.1'])['data']['error'])->toBe('invalid');
});

it('pages through details, masked like the ones in the list', function () {
    $details = array_fill_keys(array_map(static fn ($n) => "d{$n}", range(1, 120)), 'password=hunter2');
    $item = new ReviewItem('1', 'X', 's', Carbon::parse('2026-12-01'), 'T', details: ['flag' => true] + $details, pagedDetails: true);
    $last = $item->detailsPage(3);

    expect($item->detailsPage()['rows'])->toHaveCount(50)->and($item->detailsPage()['has_more'])->toBeTrue()
        ->and($item->detailsPage()['rows'][0])->toBe(['name' => 'flag', 'value' => 'true'])
        ->and($last['rows'])->toHaveCount(21)->and($last['has_more'])->toBeFalse()->and($last['total'])->toBe(121)
        ->and(json_encode($last))->not->toContain('hunter2')
        ->and($item->detailsPage(9)['rows'])->toBe([])
        ->and(fn () => new ReviewItem('1', 'X', 's', Carbon::now(), 'T', details: range(0, 1000), pagedDetails: true))->toThrow(InvalidArgumentException::class);
});

it('shows all details of a source without a page of its own once it asks for them', function () {
    $ops = afinaMcpOps();

    expect($ops->reviewCase(['source' => 'old', 'case' => '1']))->toBeNull();

    $this->old->paged = true;

    expect($ops->reviews(['source' => 'old'])['sources'][0]['items'][0])->toMatchArray(['has_case' => true, 'details_total' => 25])
        ->and($ops->reviewCase(['source' => 'old', 'case' => '1'])['details']['rows'])->toHaveCount(25);
});

it('runs a source built for an earlier version unchanged', function () {
    $ops = afinaMcpOps();
    $item = $ops->reviews(['source' => 'old'])['sources'][0]['items'][0];
    $args = ['source' => 'old', 'id' => '1'] + $this->yes;

    expect(array_keys($item))->toBe(['id', 'code', 'subject', 'created_at', 'title', 'remedy', 'details', 'actions', 'closable_by'])
        ->and($item['details'])->toHaveCount(20)
        ->and($item['actions'])->toBe([
            ['key' => 'go', 'label' => 'Go', 'confirm' => '', 'needs_confirm' => false, 'inputs' => [
                ['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false, 'options' => [], 'help' => '', 'max_length' => 200],
            ]],
            ['key' => 'plain', 'label' => 'Plain', 'confirm' => '', 'needs_confirm' => false],
        ])
        ->and($ops->reviewAct(['action' => 'go', 'inputs' => ['note' => 'hi']] + $args))->toBe(['source' => 'old', 'id' => '1', 'status' => 'action', 'action' => 'go'])
        ->and($ops->reviewAct(['action' => 'plain'] + $args)['status'])->toBe('action')
        ->and($this->old->calls)->toBe([['go', ['note' => 'hi']], ['plain']]);
});
