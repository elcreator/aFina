<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Mcp\Tools\ReviewActTool;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Review\DigestMailer;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewDigest;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;

/** A source whose duplicate-refund reviews offer two decisions; review 2 closes only through one of them. */
final class ActionReviewSource implements ResolvesWithAction
{
    /** @var array<string, bool> id => open */
    public array $rows = ['1' => true, '2' => true];
    public array $calls = [];

    public function key(): string
    {
        return 'acting';
    }

    public function label(): string
    {
        return 'Acting invoices';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return count(array_filter($this->rows));
    }

    public function open(int $page, array $filters = []): array
    {
        return $page === 1 ? array_values(array_filter(array_map(fn ($id) => $this->find((string) $id), array_keys($this->rows)))) : [];
    }

    public function find(string $id): ?ReviewItem
    {
        $this->calls[] = ['find', $id];

        if (!($this->rows[$id] ?? false)) {
            return null;
        }

        return new ReviewItem($id, 'POSSIBLE_DUPLICATE_REFUND', 'order:' . $id, Carbon::parse('2026-12-01 10:00:00'), 'Two refunds of order ' . $id, 'Decide.', [],
            [new ReviewAction('duplicate', 'Duplicate', 'The second refund is cancelled.'), ['key' => 'both_real', 'label' => 'Both are real']],
            $id === '2' ? ReviewItem::CLOSABLE_ACTIONS_ONLY : ReviewItem::CLOSABLE_ANY);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->close(['resolve', $id, $actor, $reason]);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close(['dismiss', $id, $actor, $reason]);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->close(['action', $id, $action, $actor, $reason]);
    }

    private function close(array $call): void
    {
        $this->rows[$call[1]] ?? throw new ReviewException('unknown');
        $this->calls[] = $call;
        $this->rows[$call[1]] = false;
    }
}

/** An older source that lists actions but does not implement ResolvesWithAction: they are ignored. */
final class LegacyActionsReviewSource implements ReviewSource
{
    public array $closed = [];

    public function key(): string
    {
        return 'legacy';
    }

    public function label(): string
    {
        return 'Legacy';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return $this->closed === [] ? 1 : 0;
    }

    public function open(int $page, array $filters = []): array
    {
        return $this->closed === [] ? [new ReviewItem('9', 'X', 'order:9', Carbon::parse('2026-12-01'), 'Old', '', [], [['key' => 'a', 'label' => 'A']], ReviewItem::CLOSABLE_ACTIONS_ONLY)] : [];
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->closed[] = ['resolve', $id];
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->closed[] = ['dismiss', $id];
    }
}

final class ActionDigestMailer implements DigestMailer
{
    public array $sent = [];

    public function send(string $to, string $subject, string $body): void
    {
        $this->sent[] = $body;
    }
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->app->singleton(ReviewSources::class);
    $this->source = new ActionReviewSource();
    $this->legacy = new LegacyActionsReviewSource();
    $this->app->make(ReviewSources::class)->add($this->source);
    $this->app->make(ReviewSources::class)->add($this->legacy);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaReviewFailure(callable $call): ?AdminFailure
{
    try {
        $call();
    } catch (AdminFailure $e) {
        return $e;
    }

    return null;
}

it('validates review actions and closableBy and keeps the old constructor working', function () {
    $at = Carbon::parse('2026-12-01');
    $plain = new ReviewItem('1', 'X', 'order:1', $at, 'T');
    $item = new ReviewItem('1', 'X', 'order:1', $at, 'T', '', [], [['key' => 'dup.1', 'label' => 'pkg::global.dup', 'confirm' => 'Sure?']]);

    expect($plain->actions)->toBe([])->and($plain->closableBy)->toBe('any')
        ->and($plain->toArray())->toMatchArray(['actions' => [], 'closable_by' => 'any'])
        ->and($item->toArray()['actions'])->toBe([['key' => 'dup.1', 'label' => 'pkg::global.dup', 'confirm' => 'Sure?', 'needs_confirm' => true]])
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A', 'confirm' => true])->confirm)->toBe('')
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A', 'confirm' => true])->toArray())->toMatchArray(['confirm' => '', 'needs_confirm' => true])
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A'])->needsConfirm)->toBeFalse()
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A', 'confirm' => false])->needsConfirm)->toBeFalse()
        ->and(ReviewAction::from(['key' => 'a', 'label' => 'A', 'confirm' => 'Warn'])->needsConfirm)->toBeTrue()
        ->and($item->action('dup.1')?->label)->toBe('pkg::global.dup')->and($item->action('nope'))->toBeNull()
        ->and(fn () => new ReviewAction('bad key', 'L'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewAction(str_repeat('a', 65), 'L'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewAction("k\u{00e9}y", 'L'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewAction('a', ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewItem('1', 'X', 's', $at, 'T', '', [], [['key' => 'a', 'label' => 'A'], ['key' => 'a', 'label' => 'B']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewItem('1', 'X', 's', $at, 'T', '', [], [], ReviewItem::CLOSABLE_ACTIONS_ONLY))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReviewItem('1', 'X', 's', $at, 'T', '', [], [], 'never'))->toThrow(InvalidArgumentException::class);
});

it('lists the actions of a source that runs them and drops them for an older source', function () {
    $list = afinaMcpOps()->reviews([]);
    $acting = $list['sources'][0]['items'];
    $legacy = $list['sources'][1]['items'][0];

    expect(array_column($acting[0]['actions'], 'key'))->toBe(['duplicate', 'both_real'])
        ->and($acting[0]['closable_by'])->toBe('any')->and($acting[1]['closable_by'])->toBe('actions_only')
        ->and($legacy['actions'])->toBe([])->and($legacy['closable_by'])->toBe('any');
});

it('takes a listed action only with afina_manage, a reason and a confirmation', function () {
    $args = ['source' => 'acting', 'id' => '1', 'action' => 'duplicate', 'reason' => 'Same refund twice', 'confirm' => 'true'];

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $denied = afinaReviewFailure(fn () => afinaMcpOps()->reviewAct($args));
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $ops = afinaMcpOps();

    expect($denied?->error)->toBe('forbidden')
        ->and(afinaReviewFailure(fn () => $ops->reviewAct(['reason' => ''] + $args))?->error)->toBe('invalid')
        ->and(afinaReviewFailure(fn () => $ops->reviewAct(['confirm' => ''] + $args)))->not->toBeNull()
        ->and(afinaReviewFailure(fn () => $ops->reviewAct(['action' => ''] + $args))?->error)->toBe('invalid')
        ->and(afinaReviewFailure(fn () => $ops->reviewAct(['action' => 'refund_all'] + $args))?->error)->toBe('invalid')
        ->and(afinaReviewFailure(fn () => $ops->reviewAct(['source' => 'legacy', 'id' => '9', 'action' => 'a'] + $args))?->error)->toBe('invalid')
        ->and($this->legacy->closed)->toBe([])
        ->and(array_filter($this->source->calls, fn ($c) => $c[0] !== 'find'))->toBe([]);

    expect($ops->reviewAct($args))->toBe(['source' => 'acting', 'id' => '1', 'status' => 'action', 'action' => 'duplicate'])
        ->and(end($this->source->calls))->toBe(['action', '1', 'duplicate', 'mcp:' . AFINA_MCP_MANAGER, 'Same refund twice'])
        ->and(afinaReviewFailure(fn () => $ops->reviewAct($args))?->error)->toBe('afina.conflict'); // closed: find() says so, the source is not called
});

it('refuses resolve and dismiss of an actions_only review without calling the source', function () {
    $ops = afinaMcpOps();
    $args = ['source' => 'acting', 'id' => '2', 'reason' => 'done', 'confirm' => 'true'];
    $resolve = afinaReviewFailure(fn () => $ops->reviewResolve($args));
    $dismiss = afinaReviewFailure(fn () => $ops->reviewDismiss($args));

    expect($resolve?->error)->toBe('refused')->and($resolve?->getMessage())->toContain('duplicate, both_real')
        ->and($dismiss?->error)->toBe('refused')
        ->and(array_filter($this->source->calls, fn ($c) => $c[0] !== 'find'))->toBe([])
        ->and($this->source->rows['2'])->toBeTrue()
        // a review that may close either way still resolves; an older source keeps closing as before whatever it lists
        ->and($ops->reviewResolve(['id' => '1'] + $args)['status'])->toBe('resolved')
        ->and(afinaReviewFailure(fn () => $ops->reviewResolve(['id' => '1'] + $args))?->error)->toBe('afina.conflict')
        ->and($ops->reviewDismiss(['source' => 'legacy', 'id' => '9'] + $args)['status'])->toBe('dismissed')
        ->and($this->legacy->closed)->toBe([['dismiss', '9']]);
});

it('shows action buttons in the Reviews tab, hides resolve and dismiss for actions_only and posts an action', function () {
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'acting'])->getContent();
    $post = afinaManagerPost('reviewAct', ['source' => 'acting', 'id' => '2', 'action' => 'both_real', 'reason' => 'both real', 'confirm' => '1', 'return' => 'source=acting']);
    $forged = afinaManagerPost('reviewResolve', ['source' => 'acting', 'id' => '1', 'reason' => 'x', 'confirm' => '1']);
    $this->source->rows['2'] = true;
    $forgedOnly = afinaManagerPost('reviewDismiss', ['source' => 'acting', 'id' => '2', 'reason' => 'x', 'confirm' => '1']);

    expect($page)->toContain('reviews/act')->toContain('value="both_real"')->toContain('Both are real')->toContain('The second refund is cancelled.')
        ->toContain('Only one of the decisions below closes this review.')
        ->and(substr_count($page, 'reviews/resolve'))->toBe(1) // review 1 only
        ->and($post->getStatusCode())->toBe(303)->and($post->headers->get('Location'))->toContain('notice=review_acted')
        ->and($forged->getStatusCode())->toBe(303)
        ->and($forgedOnly->getStatusCode())->toBe(409)
        ->and($this->source->rows['2'])->toBeTrue();
});

it('takes an action through the MCP tool and answers a refusal as a ToolError', function () {
    $ok = afinaMcpCall(ReviewActTool::class, ['source' => 'acting', 'id' => '1', 'action' => 'both_real', 'reason' => 'real', 'confirm' => true]);
    $only = afinaMcpCall(ReviewActTool::class, ['source' => 'acting', 'id' => '2', 'action' => 'nope', 'reason' => 'x', 'confirm' => true]);
    $listed = afinaMcpCall(ReviewsTool::class, ['source' => 'acting']);

    expect($ok['ok'])->toBeTrue()->and($ok['data']['action'])->toBe('both_real')
        ->and($only['ok'])->toBeFalse()->and($only['data']['error'])->toBe('invalid')
        ->and($listed['data']['sources'][0]['items'][0]['closable_by'])->toBe('actions_only');
});

it('tells in the digest how many reviews wait for a decision', function () {
    $mailer = new ActionDigestMailer();
    $digest = new ReviewDigest($this->app->make(ReviewSources::class), $mailer, $this->app->make('translator'), 'ops@example.test', 3);
    Carbon::setTestNow('2026-12-06 08:00:00');
    $result = $digest->run();
    Carbon::setTestNow();

    expect($result['counts']['acting']['open'])->toBe(2)
        ->and($mailer->sent[0])->toContain('Acting invoices: 2 of them wait for a decision in the Reviews tab')
        ->and($mailer->sent[0])->not->toContain('Legacy: 1 of them');
});

it('keeps the counts line of a source whose list fails while counting decisions', function () {
    $source = new class () implements ResolvesWithAction {
        public function key(): string { return 'flaky'; }
        public function label(): string { return 'Flaky'; }
        public function openCount(?DateTimeInterface $since = null): int { return 1; }
        public function open(int $page, array $filters = []): array { throw new RuntimeException('bad item'); }
        public function find(string $id): ?ReviewItem { return null; }
        public function resolve(string $id, string $actor, string $reason): void {}
        public function dismiss(string $id, string $actor, string $reason): void {}
        public function resolveWith(string $id, string $action, string $actor, string $reason): void {}
    };
    $sources = new ReviewSources();
    $sources->add($source);
    $mailer = new ActionDigestMailer();
    $result = (new ReviewDigest($sources, $mailer, $this->app->make('translator'), 'ops@example.test', 3))->run(Carbon::parse('2026-12-06 08:00:00'));

    expect($result['counts']['flaky']['open'])->toBe(1)
        ->and($mailer->sent[0])->toContain('Flaky: 1 open')->not->toContain('wait for a decision');
});

it('gives an agent the action label and warning as text, falling back to the supplied text', function () {
    $source = new class () implements ResolvesWithAction {
        public function key(): string { return 'keyed'; }
        public function label(): string { return 'Keyed'; }
        public function openCount(?DateTimeInterface $since = null): int { return 1; }
        public function open(int $page, array $filters = []): array
        {
            return $page > 1 ? [] : [new ReviewItem('1', 'X', 'o:1', Carbon::parse('2026-12-01'), 'T', '', [], [
                ['key' => 'a', 'label' => 'aFina::global.review_digest_subject', 'confirm' => 'aFina::global.review_digest_intro'],
                ['key' => 'b', 'label' => 'pkg::missing.label', 'confirm' => 'pkg::missing.warn'],
            ])];
        }
        public function resolve(string $id, string $actor, string $reason): void {}
        public function dismiss(string $id, string $actor, string $reason): void {}
        public function resolveWith(string $id, string $action, string $actor, string $reason): void {}
        public function find(string $id): ?ReviewItem { return null; }
    };
    $this->app->make(ReviewSources::class)->add($source);
    $actions = afinaMcpCall(ReviewsTool::class, ['source' => 'keyed'])['data']['sources'][0]['items'][0]['actions'];

    expect($actions[0])->toBe(['key' => 'a', 'label' => 'aFina: reviews need attention', 'confirm' => 'These reviews wait for an operator.', 'needs_confirm' => true])
        ->and($actions[1])->toBe(['key' => 'b', 'label' => 'pkg::missing.label', 'confirm' => 'pkg::missing.warn', 'needs_confirm' => true]);
});

it('marks the digest decision count as a lower bound when the scan stops early', function () {
    $source = new class () implements ResolvesWithAction {
        public function key(): string { return 'big'; }
        public function label(): string { return 'Big'; }
        public function openCount(?DateTimeInterface $since = null): int { return 700; }
        public function open(int $page, array $filters = []): array
        {
            return array_map(fn ($i) => new ReviewItem($page . '-' . $i, 'X', 'o', Carbon::parse('2026-12-01'), 'T', '', [], [['key' => 'a', 'label' => 'A']]), range(1, ReviewSource::PAGE_SIZE));
        }
        public function resolve(string $id, string $actor, string $reason): void {}
        public function dismiss(string $id, string $actor, string $reason): void {}
        public function resolveWith(string $id, string $action, string $actor, string $reason): void {}
        public function find(string $id): ?ReviewItem { return null; }
    };
    $this->app->make(ReviewSources::class)->add($source);
    $mailer = new ActionDigestMailer();
    Carbon::setTestNow('2026-12-06 08:00:00');
    (new ReviewDigest($this->app->make(ReviewSources::class), $mailer, $this->app->make('translator'), 'ops@example.test', 3))->run();
    Carbon::setTestNow();

    expect($mailer->sent[0])->toContain('Big: 500+ of them wait for a decision');
});
it('lets an agent act without a reason and keeps no filler, while the manager path requires one', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $base = ['source' => 'acting', 'id' => '1', 'action' => 'duplicate'];

    $noConfirm = afinaMcpCall(ReviewActTool::class, $base + ['reason' => 'x']);
    $ok = afinaMcpCall(ReviewActTool::class, $base + ['confirm' => true, 'reason' => "  \n "]);

    expect($noConfirm['ok'])->toBeFalse()
        ->and($ok['ok'])->toBeTrue()
        ->and(end($this->source->calls))->toBe(['action', '1', 'duplicate', 'mcp:' . AFINA_MCP_MANAGER, ''])
        ->and(afinaReviewFailure(fn () => afinaMcpOps()->reviewAct($base + ['confirm' => 'true']))?->error)->toBe('invalid');

    $with = afinaMcpCall(ReviewActTool::class, ['id' => '2', 'action' => 'both_real', 'reason' => 'Both real', 'confirm' => true] + $base);

    expect($with['ok'])->toBeTrue()
        ->and(end($this->source->calls))->toBe(['action', '2', 'both_real', 'mcp:' . AFINA_MCP_MANAGER, 'Both real']);
});

it('asks the manager to confirm only flagged actions when reviews.confirm_all_actions is off', function () {
    $args = ['source' => 'acting', 'id' => '1', 'reason' => 'Checked'];
    $ops = afinaMcpOps();
    $both = fn () => $ops->reviewAct(['action' => 'both_real'] + $args); // unflagged
    $dup = fn () => $ops->reviewAct(['action' => 'duplicate'] + $args); // has a warning

    // default: every action asks, flagged or not
    expect(afinaReviewFailure($both)?->error)->toBe('invalid')->and($ops->confirmAllReviewActions())->toBeTrue();

    $this->app['config']->set('cms.settings.aFina.reviews.confirm_all_actions', false);

    expect(afinaReviewFailure($dup)?->error)->toBe('invalid')
        ->and(afinaReviewFailure(fn () => $ops->reviewAct(['action' => 'duplicate', 'confirm' => 'false'] + $args))?->error)->toBe('invalid')
        ->and(afinaMcpCall(ReviewActTool::class, ['source' => 'acting', 'id' => '1', 'action' => 'both_real'])['ok'])->toBeFalse() // an agent still confirms
        ->and($ops->reviewAct(['action' => 'both_real'] + $args)['status'])->toBe('action')
        ->and($this->source->rows['1'])->toBeFalse();

    $this->source->rows['1'] = true;

    expect($ops->reviewAct(['action' => 'duplicate', 'confirm' => '1'] + $args)['action'])->toBe('duplicate');
});

it('treats a bool confirm flag as flagged and hides the checkbox of unflagged actions when the setting is off', function () {
    $flagged = new ReviewAction('x', 'X', '', true);
    $all = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'acting'])->getContent();
    $this->app['config']->set('cms.settings.aFina.reviews.confirm_all_actions', false);
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'acting'])->getContent();
    $post = afinaManagerPost('reviewAct', ['source' => 'acting', 'id' => '1', 'action' => 'both_real', 'reason' => 'ok', 'return' => 'source=acting']);

    expect($flagged->needsConfirm)->toBeTrue()
        // checkboxes: resolve and dismiss of review 1, then per review "duplicate" (warning) and, only when all ask, "both_real"
        ->and(substr_count($all, 'name="confirm"'))->toBe(2 + 2 * 2)
        ->and(substr_count($page, 'name="confirm"'))->toBe(2 + 2)
        ->and($post->headers->get('Location'))->toContain('notice=review_acted');
});
