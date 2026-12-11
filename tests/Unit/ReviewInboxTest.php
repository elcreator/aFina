<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Console\ReviewsDigestCommand;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Review\DigestMailer;
use Elcreator\aFina\Review\ReviewDigest;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Security\Permissions;

/** A package's review source over an array, and a mailer that records. */
final class FakeReviewSource implements ReviewSource
{
    /** @var array<string, array{code: string, at: string, open: bool}> */
    public array $rows = [];
    public array $closed = [];
    public bool $broken = false;
    public bool $sinceBroken = false;

    public function __construct(private string $key = 'fake')
    {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Fake invoices';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        $this->broken && throw new RuntimeException('db down');
        $since !== null && $this->sinceBroken && throw new RuntimeException('db down');

        return count(array_filter($this->rows, fn ($r) => $r['open'] && ($since === null || Carbon::parse($r['at'])->gte($since))));
    }

    public function open(int $page, array $filters = []): array
    {
        $this->broken && throw new RuntimeException('db down');
        $out = [];

        foreach ($this->rows as $id => $r) {
            if ($r['open'] && (($filters['code'] ?? $r['code']) === $r['code'])) {
                $out[] = new ReviewItem((string) $id, $r['code'], 'order:' . $id, Carbon::parse($r['at']), 'Refund of order ' . $id,
                    'Check the invoice.', ['amount' => '10.00 EUR', 'api_key' => 'secret=sk_live_ABCDEF1234567890']);
            }
        }

        return array_slice($out, ($page - 1) * ReviewSource::PAGE_SIZE, ReviewSource::PAGE_SIZE);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->close('resolved', $id, $actor, $reason);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close('dismissed', $id, $actor, $reason);
    }

    private function close(string $how, string $id, string $actor, string $reason): void
    {
        if (!($this->rows[$id]['open'] ?? false)) {
            throw new ReviewException('Review ' . $id . ' is not open.');
        }

        $this->rows[$id]['open'] = false;
        $this->closed[] = [$how, $id, $actor, $reason];
    }
}

final class FakeDigestMailer implements DigestMailer
{
    public array $sent = [];
    public bool $fail = false;

    public function send(string $to, string $subject, string $body): void
    {
        $this->fail && throw new ReviewException('The digest was not sent.');
        $this->sent[] = [$to, $subject, $body];
    }
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->app->singleton(ReviewSources::class);
    $this->source = new FakeReviewSource();
    $this->source->rows = [
        '1' => ['code' => 'POSSIBLE_DUPLICATE_REFUND', 'at' => '2026-12-01 10:00:00', 'open' => true],
        '2' => ['code' => 'REFUND_NO_INVOICE', 'at' => '2026-12-05 10:00:00', 'open' => true],
        '3' => ['code' => 'REFUND_NO_INVOICE', 'at' => '2026-12-05 11:00:00', 'open' => false],
    ];
    $this->app->make(ReviewSources::class)->add($this->source);
    $this->mailer = new FakeDigestMailer();
    $this->app->instance(DigestMailer::class, $this->mailer);
    $this->app->bind(ReviewDigest::class, static fn ($app) => new ReviewDigest(
        $app->make(ReviewSources::class), $app->make(DigestMailer::class), $app->make('translator'),
        (string) $app['config']->get('cms.settings.aFina.operator_email'), (int) $app['config']->get('cms.settings.aFina.reviews.overdue_days'),
        'https://example.test/manager/modules/x?tab=reviews',
    ));
    $this->app['config']->set('cms.settings.aFina.operator_email', 'ops@example.test');
    $this->app['config']->set('cms.settings.aFina.reviews.overdue_days', 3);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('registers sources by a valid, free key', function () {
    $sources = new ReviewSources();
    $sources->add(new FakeReviewSource('a_b'));

    expect($sources->get('a_b'))->toBeInstanceOf(FakeReviewSource::class)->and($sources->get('x'))->toBeNull()
        ->and(fn () => $sources->add(new FakeReviewSource('a_b')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $sources->add(new FakeReviewSource('Bad Key')))->toThrow(InvalidArgumentException::class);
});

it('lists open reviews with a filter by source and code, scrubbed, and counts a failing source as failed', function () {
    $ops = afinaMcpOps();
    $all = $ops->reviews([]);
    $json = json_encode($all);
    $coded = $ops->reviews(['source' => 'fake', 'code' => 'REFUND_NO_INVOICE']);
    $this->source->broken = true;
    $failed = $ops->reviews([]);

    expect($all['open_total'])->toBe(2)->and($all['sources'][0]['items'])->toHaveCount(2)
        ->and($all['sources'][0]['items'][0])->toMatchArray(['code' => 'POSSIBLE_DUPLICATE_REFUND', 'subject' => 'order:1', 'created_at' => '2026-12-01T10:00:00Z'])
        ->and($json)->not->toContain('sk_live_ABCDEF1234567890')
        ->and(array_column($coded['sources'][0]['items'], 'id'))->toBe(['2'])
        ->and($failed['sources'][0]['failed'])->toBeTrue()->and($failed['sources'][0]['items'])->toBe([])
        ->and(fn () => $ops->reviews(['source' => 'nope']))->toThrow(AdminFailure::class);
});

it('resolves and dismisses only with afina_manage, a reason and a confirmation', function () {
    $args = ['source' => 'fake', 'id' => '1', 'reason' => 'Refund was real', 'confirm' => 'true'];

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $denied = null;

    try {
        afinaMcpOps()->reviewResolve($args);
    } catch (AdminFailure $e) {
        $denied = $e->error;
    }

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $ops = afinaMcpOps();

    expect($denied)->toBe('forbidden')
        ->and(fn () => $ops->reviewResolve(['reason' => ''] + $args))->toThrow(AdminFailure::class)
        ->and(fn () => $ops->reviewResolve(['confirm' => ''] + $args))->toThrow(AdminFailure::class)
        ->and(fn () => $ops->reviewResolve(['source' => 'nope'] + $args))->toThrow(AdminFailure::class)
        ->and($this->source->closed)->toBe([]);

    expect($ops->reviewResolve($args))->toBe(['source' => 'fake', 'id' => '1', 'status' => 'resolved'])
        ->and($ops->reviewDismiss(['id' => '2'] + $args)['status'])->toBe('dismissed')
        ->and($this->source->closed)->toBe([['resolved', '1', 'mcp:' . AFINA_MCP_MANAGER, 'Refund was real'], ['dismissed', '2', 'mcp:' . AFINA_MCP_MANAGER, 'Refund was real']])
        ->and(fn () => $ops->reviewResolve($args))->toThrow(AdminFailure::class); // closed already: a conflict, not a crash
});

it('shows the Reviews tab with its badge, the forms for managers and posts a resolve back to the tab', function () {
    $page = (string) afinaManagerGet(['tab' => 'reviews'])->getContent();
    $viewer = (function () {
        afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);

        return (string) afinaManagerGet(['tab' => 'reviews'])->getContent();
    })();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $post = afinaManagerPost('reviewResolve', ['source' => 'fake', 'id' => '1', 'reason' => 'done', 'confirm' => '1', 'return' => 'source=fake']);
    $refused = afinaManagerPost('reviewDismiss', ['source' => 'fake', 'id' => '2', 'reason' => 'x']);

    expect($page)->toContain('POSSIBLE_DUPLICATE_REFUND')->and($page)->toContain('Fake invoices')->and($page)->toContain('reviews/resolve')
        ->and($page)->toContain('title="Open reviews: 2"')->and($page)->not->toContain('sk_live_')
        ->and($viewer)->toContain('REFUND_NO_INVOICE')->and($viewer)->not->toContain('reviews/resolve')
        ->and($post->getStatusCode())->toBe(303)->and($post->headers->get('Location'))->toContain('tab=reviews')->toContain('notice=review_resolved')->toContain('source=fake')
        ->and($refused->getStatusCode())->toBe(422)->and((string) $refused->getContent())->toContain('reviews/dismiss');
});

it('reports reviews_open in health and through the read-only MCP tool', function () {
    $health = afinaMcpOps()->health([]);
    $tool = afinaMcpCall(ReviewsTool::class, ['source' => 'fake']);

    expect($health['reviews_open'])->toBe(['fake' => 2])
        ->and($tool['ok'])->toBeTrue()->and($tool['data']['open_total'])->toBe(2)
        ->and($tool['json'])->not->toContain('sk_live_')
        ->and((new ReflectionClass(ReviewsTool::class))->implementsInterface(EvolutionCMS\eMCP\Contracts\WritesSite::class))->toBeFalse()
        ->and(in_array(ReviewsTool::class, Elcreator\aFina\Mcp\ToolProvider::CORE, true))->toBeTrue();
});

it('sends the digest with counts only, then waits until something new or overdue appears', function () {
    Carbon::setTestNow('2026-12-06 08:00:00');
    $first = $this->app->make(ReviewDigest::class)->run();
    $body = $this->mailer->sent[0][2] ?? '';

    expect($first['sent'])->toBeTrue()->and($first['counts'])->toBe(['fake' => ['open' => 2, 'new' => 2, 'overdue' => 1]])
        ->and($this->mailer->sent[0][0])->toBe('ops@example.test')
        ->and($body)->toContain('Fake invoices: 2 open, 2 new, 1 overdue')->and($body)->toContain('https://example.test/manager/modules/x?tab=reviews')->and($body)->not->toContain('order:')->and($body)->not->toContain('sk_live_');

    // Same day again: the old one is overdue still, so the reminder goes out; with nothing overdue and nothing new it does not.
    Carbon::setTestNow('2026-12-07 08:00:00');
    expect($this->app->make(ReviewDigest::class)->run()['counts']['fake'])->toBe(['open' => 2, 'new' => 0, 'overdue' => 1]);
    $this->source->rows['1']['open'] = false;
    Carbon::setTestNow('2026-12-07 09:00:00');
    $quiet = $this->app->make(ReviewDigest::class)->run();
    $this->source->rows['4'] = ['code' => 'X', 'at' => '2026-12-07 09:30:00', 'open' => true];
    Carbon::setTestNow('2026-12-07 10:00:00');
    $fresh = $this->app->make(ReviewDigest::class)->run();

    expect($quiet)->toMatchArray(['sent' => false, 'reason' => 'nothing_new'])
        ->and($fresh['counts']['fake'])->toBe(['open' => 2, 'new' => 1, 'overdue' => 0])
        ->and($this->mailer->sent)->toHaveCount(3);
});

it('sends no digest without a valid operator email, skips a broken source, and records nothing when the mail fails', function () {
    Carbon::setTestNow('2026-12-06 08:00:00');
    $this->app['config']->set('cms.settings.aFina.operator_email', '');
    expect($this->app->make(ReviewDigest::class)->run()['reason'])->toBe('no_recipient');

    $this->app['config']->set('cms.settings.aFina.operator_email', 'not-an-email');
    expect($this->app->make(ReviewDigest::class)->run()['reason'])->toBe('bad_recipient');

    $this->app['config']->set('cms.settings.aFina.operator_email', 'ops@example.test');
    $this->source->broken = true;
    expect($this->app->make(ReviewDigest::class)->run()['reason'])->toBe('nothing_new');

    $this->source->broken = false;
    $this->mailer->fail = true;
    expect(fn () => $this->app->make(ReviewDigest::class)->run())->toThrow(ReviewException::class);
    $this->mailer->fail = false;

    expect($this->app->make(ReviewDigest::class)->run()['sent'])->toBeTrue()->and($this->mailer->sent)->toHaveCount(1);
});

it('runs as afina:reviews:digest', function () {
    Carbon::setTestNow('2026-12-06 08:00:00');
    $command = new ReviewsDigestCommand();
    $command->setOutput(new Illuminate\Console\OutputStyle(new Symfony\Component\Console\Input\ArrayInput([]), $out = new Symfony\Component\Console\Output\BufferedOutput()));
    $code = $command->handle($this->app->make(ReviewDigest::class));

    expect($code)->toBe(0)->and($out->fetch())->toContain('sent.')->and($this->mailer->sent)->toHaveCount(1);
});

it('schedules afina:reviews:digest once, daily at the configured time', function () {
    $this->app['config']->set('cms.settings.aFina.reviews.digest_at', '07:15');
    afinaSchedule($this->app);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $provider->boot();
    Illuminate\Console\Application::forgetBootstrappers();
    $events = afinaScheduled($this->app, 'afina:reviews:digest');

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('15 7 * * *');
});

it('keeps a failed source on its old digest watermark so its new reviews are reported once it recovers', function () {
    $other = new FakeReviewSource('other');
    $other->rows = ['9' => ['code' => 'X', 'at' => '2026-12-06 07:00:00', 'open' => true]];
    $other->broken = true;
    $this->app->make(ReviewSources::class)->add($other);

    Carbon::setTestNow('2026-12-06 08:00:00');
    $first = $this->app->make(ReviewDigest::class)->run();
    $other->broken = false;
    Carbon::setTestNow('2026-12-07 08:00:00');
    $second = $this->app->make(ReviewDigest::class)->run();

    expect($first['counts'])->not->toHaveKey('other')
        ->and($second['counts']['other'])->toBe(['open' => 1, 'new' => 1, 'overdue' => 0]);
});

it('keeps every source in the filter and survives a failing label', function () {
    $other = new FakeReviewSource('other');
    $other->rows = [];
    $this->app->make(ReviewSources::class)->add($other);
    $ops = afinaMcpOps();
    $only = $ops->reviews(['source' => 'fake']);
    $page = (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'fake'])->getContent();
    $labelless = new class implements ReviewSource {
        public function key(): string { return 'nolabel'; }
        public function label(): string { throw new RuntimeException('x'); }
        public function openCount(?DateTimeInterface $since = null): int { return 0; }
        public function open(int $page, array $filters = []): array { return []; }
        public function resolve(string $id, string $actor, string $reason): void {}
        public function dismiss(string $id, string $actor, string $reason): void {}
    };
    $this->app->make(ReviewSources::class)->add($labelless);
    $all = $ops->reviews([]);

    expect($only['sources'])->toHaveCount(1)->and(array_column($only['choices'], 'source'))->toBe(['fake', 'other'])
        ->and($page)->toContain('<option value="other"')
        ->and(array_column($all['sources'], 'label'))->toContain('nolabel');
});

it('keeps the digest going when a source label throws and falls back to the source key', function () {
    $labelless = new class implements ReviewSource {
        public function key(): string { return 'nolabel'; }
        public function label(): string { throw new RuntimeException('x'); }
        public function openCount(?DateTimeInterface $since = null): int { return 1; }
        public function open(int $page, array $filters = []): array { return []; }
        public function resolve(string $id, string $actor, string $reason): void {}
        public function dismiss(string $id, string $actor, string $reason): void {}
    };
    $this->app->make(ReviewSources::class)->add($labelless);
    Carbon::setTestNow('2026-12-06 08:00:00');
    $run = $this->app->make(ReviewDigest::class)->run();

    expect($run['sent'])->toBeTrue()->and($run['counts'])->toHaveKeys(['fake', 'nolabel'])
        ->and($this->mailer->sent[0][2])->toContain('Fake invoices: 2 open')->and($this->mailer->sent[0][2])->toContain('nolabel: 1 open');
});

it('reports the existing reviews of a source registered after the last digest', function () {
    Carbon::setTestNow('2026-12-06 08:00:00');
    $this->app->make(ReviewDigest::class)->run();
    $late = new FakeReviewSource('late');
    $late->rows = ['7' => ['code' => 'X', 'at' => '2026-12-05 07:00:00', 'open' => true]];
    $this->app->make(ReviewSources::class)->add($late);
    Carbon::setTestNow('2026-12-06 09:00:00');
    $second = $this->app->make(ReviewDigest::class)->run();

    expect($second['counts']['late'])->toBe(['open' => 1, 'new' => 1, 'overdue' => 0])
        ->and($second['counts']['fake']['new'])->toBe(0);
});

it('keeps a long review id whole so the list and the close action agree', function () {
    $id = str_repeat('a', 300);
    $this->source->rows[$id] = ['code' => 'LONG', 'at' => '2026-12-05 07:00:00', 'open' => true];
    $ops = afinaMcpOps();
    $shown = array_column($ops->reviews(['source' => 'fake', 'code' => 'LONG'])['sources'][0]['items'], 'id');

    expect($shown)->toBe([$id])
        ->and(fn () => new ReviewItem(str_repeat('a', ReviewItem::MAX_ID_BYTES + 1), 'X', 's', Carbon::now(), 't'))->toThrow(InvalidArgumentException::class);
});

it('does not advance the watermark of a source whose later count failed', function () {
    $other = new FakeReviewSource('other');
    $other->rows = ['9' => ['code' => 'X', 'at' => '2026-12-06 07:00:00', 'open' => true]];
    $other->sinceBroken = true;
    $this->app->make(ReviewSources::class)->add($other);

    Carbon::setTestNow('2026-12-06 08:00:00');
    $first = $this->app->make(ReviewDigest::class)->run();
    $other->sinceBroken = false;
    Carbon::setTestNow('2026-12-07 08:00:00');
    $second = $this->app->make(ReviewDigest::class)->run();

    expect($first['counts'])->not->toHaveKey('other')
        ->and($second['counts']['other'])->toBe(['open' => 1, 'new' => 1, 'overdue' => 0]);
});

it('passes a review id with surrounding spaces to the source as listed', function () {
    $id = ' 5 ';
    $this->source->rows[$id] = ['code' => 'X', 'at' => '2026-12-05 07:00:00', 'open' => true];
    $args = ['source' => 'fake', 'id' => $id, 'reason' => 'done', 'confirm' => '1'];

    expect(afinaMcpOps()->reviewResolve($args)['id'])->toBe($id)
        ->and($this->source->closed[0][1])->toBe($id);
});
