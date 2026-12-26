<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\JobsDrainCommand;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobException;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Jobs\MergesPendingPayload;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aFina\Jobs\RetryPolicy;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A handler driven by a closure that gets the request, the runtime and the 1-based call number. */
class AfinaTestJobHandler implements JobHandlerInterface
{
    /** @var list<array<string, mixed>> payloads in call order */
    public array $runs = [];

    public function __construct(private ?Closure $body = null)
    {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $this->runs[] = $request->payload;

        return $this->body === null ? JobOutcome::succeeded(['n' => count($this->runs)]) : ($this->body)($request, $runtime, count($this->runs));
    }
}

/** Accumulates `items` of hints instead of keeping only the newest. */
final class AfinaMergingJobHandler extends AfinaTestJobHandler implements MergesPendingPayload
{
    public function mergePending(array $older, array $newer): array
    {
        return ['items' => array_values(array_unique([...$older['items'], ...$newer['items']]))];
    }
}

function afinaJob(array $payload = ['v' => 1], string $dedup = 'sync', string $environment = 'live', int $maxAttempts = 3): JobRequest
{
    return new JobRequest('test.sync', 1, $payload, new ExecutionContext('shop', '', $environment), $dedup, '', new RetryPolicy($maxAttempts, 10, 100));
}

function afinaJobRow(JobId $id): object
{
    return DB::table('afina_jobs')->where('id', $id->value)->first();
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->registry = new JobHandlerRegistry();
    $this->handler = new AfinaTestJobHandler();
    $this->registry->register('test.sync', $this->handler);
    $this->queue = new DatabaseTaskQueue($this->registry);
    // Lease of 60 s; the jitter source returns the top of the range, so delays are exact.
    $this->worker = fn () => new JobWorker($this->registry, new Heartbeat(), 60, 50, static fn (int $min, int $max) => $max);
});

afterEach(fn () => afinaSiteZone(null));

it('runs a queued job once and releases its active key', function () {
    $id = $this->queue->enqueue(afinaJob());

    expect($this->queue->status($id)->state)->toBe(JobStatus::QUEUED)
        ->and(afinaJobRow($id)->backend)->toBe('fallback');

    $report = ($this->worker)()->run();
    $status = $this->queue->status($id);

    expect($report->claimed)->toBe(1)->and($report->succeeded)->toBe(1)
        ->and($this->handler->runs)->toBe([['v' => 1]])
        ->and($status->state)->toBe(JobStatus::SUCCEEDED)
        ->and($status->isFinished())->toBeTrue()
        ->and($status->result)->toBe(['n' => 1])
        ->and(afinaJobRow($id)->active_key)->toBeNull()
        ->and(($this->worker)()->run()->claimed)->toBe(0);
});

it('deduplicates an enqueue of the same scope and key while the job is unfinished', function () {
    $first = $this->queue->enqueue(afinaJob());
    $second = $this->queue->enqueue(afinaJob());

    expect($second->value)->toBe($first->value)
        ->and(DB::table('afina_jobs')->count())->toBe(1)
        ->and($this->queue->status($first)->generation)->toBe(1);

    ($this->worker)()->run();

    expect($this->handler->runs)->toHaveCount(1);
});

it('gives a job that has not started the newer payload instead of a second run', function () {
    $id = $this->queue->enqueue(afinaJob(['v' => 1]));
    $this->queue->enqueue(afinaJob(['v' => 2]));

    expect($this->queue->status($id)->generation)->toBe(2)->and($this->queue->status($id)->pending)->toBeFalse();

    ($this->worker)()->run();
    ($this->worker)()->run();

    expect($this->handler->runs)->toBe([['v' => 2]]);
});

it('keeps jobs of other scopes, without a key, or after settlement apart', function () {
    $live = $this->queue->enqueue(afinaJob());
    $test = $this->queue->enqueue(afinaJob(environment: 'test'));
    $other = $this->queue->enqueue(new JobRequest('test.sync', 1, ['v' => 1], new ExecutionContext('shop', '', 'live'), 'sync', principal: new PrincipalReference('user', '7')));
    $keyless = [$this->queue->enqueue(afinaJob(dedup: '')), $this->queue->enqueue(afinaJob(dedup: ''))];

    expect(array_unique([$live->value, $test->value, $other->value, $keyless[0]->value, $keyless[1]->value]))->toHaveCount(5);

    ($this->worker)()->run();
    $later = $this->queue->enqueue(afinaJob());

    expect($later->value)->not->toBe($live->value)
        ->and(DB::table('afina_jobs')->where('deduplication_key', 'sync')->count())->toBe(4);
});

it('records a hint that arrives while running as the pending generation and runs it exactly once more', function () {
    $this->handler = new AfinaTestJobHandler(function (JobRequest $request, JobRuntime $runtime, int $n) {
        if ($n === 1) {
            $this->queue->enqueue(afinaJob(['v' => 2]));
            $this->queue->enqueue(afinaJob(['v' => 3]));
            expect($this->queue->status($runtime->jobId())->pending)->toBeTrue();
        }

        return JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob(['v' => 1]));

    $first = ($this->worker)()->run();
    $between = $this->queue->status($id);
    $betweenKey = afinaJobRow($id)->active_key;
    ($this->worker)()->run();
    ($this->worker)()->run();

    expect($first->requeued)->toBe(1)
        ->and($between->state)->toBe(JobStatus::QUEUED)
        ->and($between->generation)->toBe(3)
        ->and($between->pending)->toBeFalse()
        ->and($betweenKey)->not->toBeNull()
        ->and($this->handler->runs)->toBe([['v' => 1], ['v' => 3]])
        ->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED)
        ->and(afinaJobRow($id)->active_key)->toBeNull();
});

it('merges pending hints with the handler policy', function () {
    $handler = new AfinaMergingJobHandler(function (JobRequest $request, JobRuntime $runtime, int $n) {
        if ($n === 1) {
            $this->queue->enqueue(afinaJob(['items' => ['b']]));
            $this->queue->enqueue(afinaJob(['items' => ['c', 'b']]));
        }

        return JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $handler);
    $this->queue->enqueue(afinaJob(['items' => ['a']]));

    ($this->worker)()->run();
    ($this->worker)()->run();

    expect($handler->runs)->toBe([['items' => ['a']], ['items' => ['b', 'c']]]);
});

it('runs a hint received during a retry wait after the retried generation', function () {
    $this->handler = new AfinaTestJobHandler(fn (JobRequest $r, JobRuntime $rt, int $n) => $n === 1 ? JobOutcome::retry('busy') : JobOutcome::succeeded());
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob(['v' => 1]));

    ($this->worker)()->run();
    $this->queue->enqueue(afinaJob(['v' => 2]));
    $waiting = $this->queue->status($id);
    afinaAdvance(10);
    ($this->worker)()->run();
    ($this->worker)()->run();

    expect($waiting->state)->toBe(JobStatus::RETRY)->and($waiting->pending)->toBeTrue()
        ->and($this->handler->runs)->toBe([['v' => 1], ['v' => 1], ['v' => 2]])
        ->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});

function afinaNews(array $payload = ['v' => 2]): JobRequest
{
    return new JobRequest('test.sync', 1, $payload, new ExecutionContext('shop', '', 'live'), 'sync', '', new RetryPolicy(3, 10, 100), bringForward: true);
}

it('brings a waiting retry forward for a hint that asks, past our backoff only', function (Closure $first, int $wait) {
    $this->handler = new AfinaTestJobHandler(fn ($r, $rt, int $call) => $call === 1 ? $first() : JobOutcome::succeeded());
    $this->registry = new JobHandlerRegistry();
    $this->registry->register('test.sync', $this->handler);
    $queue = new DatabaseTaskQueue($this->registry);
    $id = $queue->enqueue(afinaJob(['v' => 1]));
    ($this->worker)()->run();
    $due = $queue->status($id)->availableAt->getTimestamp();
    Carbon::setTestNow(Carbon::now()->addSecond());

    // A routine hint leaves the retry where it was.
    $queue->enqueue(afinaJob(['v' => 2]));
    expect($queue->status($id)->availableAt->getTimestamp())->toBe($due);

    $queue->enqueue(afinaNews());
    ($this->worker)()->run();

    // Brought forward, the old request is retried in this pass and the hints run in the next one.
    expect($this->handler->runs)->toHaveCount($wait === 0 ? 2 : 1);

    if ($wait !== 0) {
        expect($queue->status($id)->availableAt->getTimestamp())->toBe($due);
    }
})->with([
    'backoff' => [fn () => JobOutcome::retry('down'), 0],
    'retry after' => [fn () => JobOutcome::retry('slow down', 60), 60],
    'deferral' => [fn () => JobOutcome::deferred('not yet', 60), 60],
]);

it('applies a wish that arrived during the run to the retry it ends in, not before a Retry-After', function (Closure $outcome, int $expected) {
    $queue = null;
    $this->handler = new AfinaTestJobHandler(function ($r, $rt, int $call) use (&$queue, $outcome) {
        $queue->enqueue(afinaNews());

        return $outcome();
    });
    $this->registry = new JobHandlerRegistry();
    $this->registry->register('test.sync', $this->handler);
    $queue = new DatabaseTaskQueue($this->registry);
    $id = $queue->enqueue(afinaJob(['v' => 1]));
    $now = Carbon::now()->getTimestamp();
    ($this->worker)()->run();

    expect($queue->status($id)->availableAt->getTimestamp() - $now)->toBe($expected)
        ->and(afinaJobRow($id)->status)->toBe(JobStatus::RETRY);
})->with([
    'backoff' => [fn () => JobOutcome::retry('down'), 0],
    'retry after' => [fn () => JobOutcome::retry('slow down', 60), 60],
]);

it('leaves a retry of unknown floor where it was', function () {
    $this->handler = new AfinaTestJobHandler(fn () => JobOutcome::retry('down'));
    $this->registry = new JobHandlerRegistry();
    $this->registry->register('test.sync', $this->handler);
    $queue = new DatabaseTaskQueue($this->registry);
    $id = $queue->enqueue(afinaJob(['v' => 1]));
    ($this->worker)()->run();
    // As on a row that began to wait before the column existed.
    DB::table('afina_jobs')->update(['retry_floor_at' => null]);
    $due = $queue->status($id)->availableAt->getTimestamp();

    $queue->enqueue(afinaNews());

    expect($queue->status($id)->availableAt->getTimestamp())->toBe($due);
});

it('re-runs a job once after its worker was killed, never alongside a live lease', function () {
    $other = null;
    $this->handler = new AfinaTestJobHandler(function () use (&$other) {
        // Another worker polling while this one holds the lease gets nothing.
        $other = ($this->worker)()->claimNext();

        return JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob());

    $killed = ($this->worker)()->claimNext();
    afinaAdvance(30);
    $early = ($this->worker)()->run();
    afinaAdvance(31);
    $late = ($this->worker)()->run();
    $again = ($this->worker)()->run();

    expect($killed)->not->toBeNull()
        ->and($early->claimed)->toBe(0)
        ->and($late->claimed)->toBe(1)
        ->and($other)->toBeNull()
        ->and($this->handler->runs)->toHaveCount(1)
        ->and($again->claimed)->toBe(0)
        ->and($this->queue->status($id)->attempts)->toBe(2)
        ->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});

it('gives a running job to no second worker when the website moves east, also after a heartbeat', function () {
    afinaSiteZone('Europe/Bratislava');
    $this->queue->enqueue(afinaJob());
    $lease = ($this->worker)()->claimNext();
    $runtime = new Elcreator\aFina\Jobs\FencedJobRuntime($lease, 60);
    afinaAdvance(30);
    $beat = $runtime->heartbeat();

    afinaSiteZone('Asia/Tokyo');
    afinaAdvance(59);
    $live = ($this->worker)()->claimNext();
    afinaAdvance(2);
    $next = ($this->worker)()->claimNext();

    expect([$beat, $live])->toBe([true, null])
        ->and($next?->id->value)->toBe($lease->id->value)
        ->and(($this->worker)()->complete($next, JobOutcome::succeeded()))->toBe(JobStatus::SUCCEEDED)
        ->and(afinaJobRow($lease->id))->toMatchObject(['lease_until' => null, 'lease_until_ts' => null]);
});

it('keeps a lease whose heartbeat repeats within the same second', function () {
    $this->queue->enqueue(afinaJob());
    $lease = ($this->worker)()->claimNext();
    $runtime = new Elcreator\aFina\Jobs\FencedJobRuntime($lease, 60);

    // The clock stands still, so the second renewal writes the values already stored: MySQL reports 0 changed rows.
    expect($runtime->heartbeat())->toBeTrue()
        ->and($runtime->heartbeat())->toBeTrue()
        ->and($runtime->progress('half', 50))->toBeTrue();
});

it('reports a lease lost to a takeover committed after the worker transaction took its snapshot', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-jobs');
    $this->app = afinaBoot($file);
    $id = (new DatabaseTaskQueue($this->registry))->enqueue(afinaJob());
    $stale = ($this->worker)()->claimNext();
    $runtime = new Elcreator\aFina\Jobs\FencedJobRuntime($stale, 60);

    try {
        DB::beginTransaction();
        // The first read fixes the REPEATABLE READ snapshot while the old lease is still current.
        $before = afinaJobRow($id)->lease_token;
        afinaAdvance(61);
        $current = (new JobWorker($this->registry, new Heartbeat('peer'), 60, connection: 'peer'))->claimNext();

        expect($before)->toBe($stale->token)
            ->and($current)->not->toBeNull()
            ->and($runtime->heartbeat())->toBeFalse();
    } finally {
        DB::rollBack();
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
})->skip((afinaServerConnection()['driver'] ?? null) !== 'mysql', 'needs the MySQL REPEATABLE READ snapshot');

it('rejects completion, heartbeat and progress through a lease that was taken over', function () {
    $id = $this->queue->enqueue(afinaJob());
    $stale = ($this->worker)()->claimNext();
    afinaAdvance(61);
    $current = ($this->worker)()->claimNext();
    $runtime = new Elcreator\aFina\Jobs\FencedJobRuntime($stale, 60);

    expect(($this->worker)()->complete($stale, JobOutcome::succeeded()))->toBe(JobWorker::FENCED)
        ->and($runtime->heartbeat())->toBeFalse()
        ->and($runtime->progress('late'))->toBeFalse()
        ->and($runtime->cancellationRequested())->toBeTrue()
        ->and(afinaJobRow($id)->status)->toBe(JobStatus::RUNNING)
        ->and(afinaJobRow($id)->lease_token)->toBe($current->token)
        ->and(($this->worker)()->complete($current, JobOutcome::succeeded()))->toBe(JobStatus::SUCCEEDED);
});

it('extends the lease on heartbeat and reports progress', function () {
    $seen = [];
    $this->handler = new AfinaTestJobHandler(function (JobRequest $r, JobRuntime $runtime) {
        afinaAdvance(50);
        expect($runtime->progress('half', 150))->toBeTrue();
        afinaAdvance(50);
        // Without the heartbeat the lease would have run out by now.
        expect(($this->worker)()->claimNext())->toBeNull()->and($runtime->attempt())->toBe(1);

        return JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $this->handler);
    $this->queue->enqueue(afinaJob());

    $report = ($this->worker)()->run(reporter: function (JobId $id, string $message, ?int $percent) use (&$seen) {
        $seen[] = [$message, $percent];
    });

    expect($report->succeeded)->toBe(1)->and($seen)->toBe([['half', 100]]);
});

it('buries a job whose final attempt lost its lease instead of running it again', function () {
    $id = $this->queue->enqueue(afinaJob(maxAttempts: 1));
    ($this->worker)()->claimNext();
    afinaAdvance(61);

    $report = ($this->worker)()->run();

    expect($report->dead)->toBe(1)->and($report->claimed)->toBe(0)
        ->and($this->handler->runs)->toBe([])
        ->and($this->queue->status($id)->state)->toBe(JobStatus::DEAD)
        ->and($this->queue->status($id)->lastError)->toContain('lease expired')
        ->and(afinaJobRow($id)->active_key)->toBeNull();
});

it('cancels a job before it runs', function () {
    $id = $this->queue->enqueue(afinaJob());

    $this->queue->requestCancel($id);
    $this->queue->requestCancel($id);
    $report = ($this->worker)()->run();

    expect($report->claimed)->toBe(0)
        ->and($this->handler->runs)->toBe([])
        ->and($this->queue->status($id)->state)->toBe(JobStatus::CANCELLED)
        ->and($this->queue->enqueue(afinaJob())->value)->not->toBe($id->value);
});

it('cancels a running job that stops, instead of retrying it', function () {
    $this->handler = new AfinaTestJobHandler(function (JobRequest $r, JobRuntime $runtime) {
        $this->queue->requestCancel($runtime->jobId());

        return $runtime->cancellationRequested() ? JobOutcome::retry('stopped on request') : JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob());

    $report = ($this->worker)()->run();
    afinaAdvance(3600);

    expect($report->cancelled)->toBe(1)
        ->and($this->queue->status($id)->state)->toBe(JobStatus::CANCELLED)
        ->and($this->queue->status($id)->lastError)->toContain('stopped on request')
        ->and(afinaJobRow($id)->active_key)->toBeNull()
        ->and(($this->worker)()->run()->claimed)->toBe(0)
        ->and($this->handler->runs)->toHaveCount(1);
});

it('keeps a success that finished despite a cancel request', function () {
    $this->handler = new AfinaTestJobHandler(function (JobRequest $r, JobRuntime $runtime) {
        $this->queue->requestCancel($runtime->jobId());

        return JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob());

    ($this->worker)()->run();

    expect($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});

it('drops hints known at the cancel request but runs one that arrives after it', function () {
    $this->handler = new AfinaTestJobHandler(function (JobRequest $r, JobRuntime $runtime, int $n) {
        if ($n === 1) {
            $this->queue->enqueue(afinaJob(['v' => 2]));
            $this->queue->requestCancel($runtime->jobId());
            $this->queue->enqueue(afinaJob(['v' => 3]));

            return JobOutcome::retry('stopped');
        }

        return JobOutcome::succeeded();
    });
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob(['v' => 1]));

    $first = ($this->worker)()->run();
    $between = $this->queue->status($id);
    ($this->worker)()->run();

    expect($first->cancelled)->toBe(1)->and($first->requeued)->toBe(1)
        ->and($between->state)->toBe(JobStatus::QUEUED)
        ->and($between->cancelRequested)->toBeFalse()
        ->and($this->handler->runs)->toBe([['v' => 1], ['v' => 3]])
        ->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});

it('settles a cancelled job whose worker died without running it again', function () {
    $id = $this->queue->enqueue(afinaJob());
    ($this->worker)()->claimNext();
    $this->queue->requestCancel($id);
    afinaAdvance(61);

    $report = ($this->worker)()->run();

    expect($report->claimed)->toBe(0)->and($report->cancelled)->toBe(1)
        ->and($this->handler->runs)->toBe([])
        ->and($this->queue->status($id)->state)->toBe(JobStatus::CANCELLED);
});

it('retries with backoff and goes dead when the attempts run out', function () {
    $this->handler = new AfinaTestJobHandler(fn () => throw new RuntimeException('remote down, token=abc123'));
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob());

    ($this->worker)()->run();
    $first = $this->queue->status($id);
    afinaAdvance(9);
    $tooEarly = ($this->worker)()->run()->claimed;
    afinaAdvance(1);
    ($this->worker)()->run();
    $second = $this->queue->status($id);
    afinaAdvance(20);
    $last = ($this->worker)()->run();
    $status = $this->queue->status($id);

    expect($first->state)->toBe(JobStatus::RETRY)
        ->and($first->availableAt->toDateTimeString())->toBe('2026-12-06 10:00:10')
        ->and($tooEarly)->toBe(0)
        ->and($second->availableAt->toDateTimeString())->toBe('2026-12-06 10:00:30')
        ->and($last->dead)->toBe(1)
        ->and($status->state)->toBe(JobStatus::DEAD)
        ->and($status->attempts)->toBe(3)
        ->and($status->lastError)->toContain('Gave up after 3 attempts')
        ->and($status->lastError)->not->toContain('abc123')
        ->and(afinaJobRow($id)->active_key)->toBeNull()
        ->and($this->handler->runs)->toHaveCount(3);
});

it('defers a job without spending an attempt, also on its last one', function () {
    $this->handler = new AfinaTestJobHandler(fn (JobRequest $r, JobRuntime $rt, int $n) => $n === 1 ? JobOutcome::deferred('held elsewhere', 500) : JobOutcome::succeeded());
    $this->registry->register('test.sync', $this->handler);
    $id = $this->queue->enqueue(afinaJob(maxAttempts: 1));

    $first = ($this->worker)()->run();
    $deferred = $this->queue->status($id);
    afinaAdvance(499);
    $tooEarly = ($this->worker)()->run()->claimed;
    afinaAdvance(1);
    $second = ($this->worker)()->run();

    expect($first->retried)->toBe(1)->and($first->dead)->toBe(0)
        ->and($deferred->state)->toBe(JobStatus::RETRY)
        ->and($deferred->attempts)->toBe(0)
        ->and($deferred->availableAt->toDateTimeString())->toBe('2026-12-06 10:08:20')
        ->and($deferred->lastError)->toContain('held elsewhere')
        ->and($tooEarly)->toBe(0)
        ->and($second->succeeded)->toBe(1)
        ->and($this->queue->status($id)->attempts)->toBe(1);
});

it('buries a permanent failure at once with its remedy', function (Closure $body) {
    $this->registry->register('test.sync', new AfinaTestJobHandler($body));
    $id = $this->queue->enqueue(afinaJob());

    $status = null;

    expect(($this->worker)()->run()->dead)->toBe(1)
        ->and(($status = $this->queue->status($id))->state)->toBe(JobStatus::DEAD)
        ->and($status->lastError)->toContain('bad mapping')
        ->and($status->lastError)->not->toContain('Remedy')
        ->and($status->remedy)->toBe('fix the mapping')
        ->and($status->remedyText())->toBe('fix the mapping')
        ->and(afinaJobRow($id)->remedy)->toBe('fix the mapping');
})->with([
    'outcome' => [fn () => JobOutcome::permanent('bad mapping', 'fix the mapping')],
    'exception' => [fn () => throw new PermanentIntegrationException('bad mapping', 'fix the mapping')],
]);

it('keeps a remedy key verbatim and translates it when shown, in the reader language with English as the fallback', function () {
    $loader = new ArrayLoader();
    $loader->addMessages('en', 'global', ['error_sku_conflict' => 'Merge the duplicate products, then run the sync again.'], 'aDolibarr');
    $loader->addMessages('de', 'global', ['error_sku_conflict' => 'Doppelte Produkte zusammenführen, dann erneut synchronisieren.'], 'aDolibarr');
    $this->app->instance('translator', new Translator($loader, 'de'));
    $this->registry->register('test.sync', new AfinaTestJobHandler(fn () => JobOutcome::permanent('SKU_CONFLICT: two products', 'aDolibarr::global.error_sku_conflict')));
    $id = $this->queue->enqueue(afinaJob());

    $worker = ($this->worker)();
    $command = new JobsDrainCommand();
    $output = new BufferedOutput();
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
    $command->setInput(new ArrayInput([], $command->getDefinition()));
    $command->handle($worker);
    $status = $this->queue->status($id);

    expect(afinaJobRow($id)->remedy)->toBe('aDolibarr::global.error_sku_conflict')
        ->and($status->remedyText())->toBe('Doppelte Produkte zusammenführen, dann erneut synchronisieren.')
        ->and($status->remedyText('fr'))->toBe('Merge the duplicate products, then run the sync again.')
        ->and($output->fetch())->toContain('dead 1')->toContain('(test.sync): SKU_CONFLICT: two products')
        ->toContain('  Doppelte Produkte zusammenführen');
});

it('splits the remedy off a job error written before the remedy column', function () {
    $id = $this->queue->enqueue(afinaJob());
    DB::table('afina_jobs')->where('id', $id->value)->update(['status' => JobStatus::DEAD, 'active_key' => null,
        'last_error' => 'PermanentIntegrationException: bad mapping Remedy: fix the mapping']);

    $status = $this->queue->status($id);

    expect($status->lastError)->toBe('PermanentIntegrationException: bad mapping')
        ->and($status->remedy)->toBe('fix the mapping');
});

it('validates requests before anything is stored', function (Closure $make) {
    expect(fn () => $this->queue->enqueue($make()))->toThrow(JobException::class)
        ->and(DB::table('afina_jobs')->count())->toBe(0);
})->with([
    'unregistered type' => [fn () => new JobRequest('test.unknown', 1, [], new ExecutionContext('shop'))],
    'newer schema' => [fn () => new JobRequest('test.sync', 2, [], new ExecutionContext('shop'))],
    'oversized payload' => [fn () => afinaJob(['blob' => str_repeat('x', JobRequest::MAX_PAYLOAD_BYTES)])],
    'not JSON' => [fn () => afinaJob(['bad' => "\xB1"])],
    'bad type' => [fn () => new JobRequest('App\\Evil', 1, [], new ExecutionContext('shop'))],
    'bad date' => [fn () => new JobRequest('test.sync', 1, [], new ExecutionContext('shop'), availableAt: 'soon-ish')],
]);

it('waits until availableAt', function () {
    $id = $this->queue->enqueue(new JobRequest('test.sync', 1, [], new ExecutionContext('shop'), availableAt: '2026-12-06T10:05:00Z'));

    $early = ($this->worker)()->run()->claimed;
    afinaAdvance(300);

    expect($early)->toBe(0)->and(($this->worker)()->run()->claimed)->toBe(1)
        ->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});

it('leaves jobs of types without a handler in this process alone', function () {
    $id = $this->queue->enqueue(afinaJob());
    $elsewhere = new JobWorker(new JobHandlerRegistry(), new Heartbeat(), 60);

    expect($elsewhere->run()->claimed)->toBe(0)->and($this->queue->status($id)->state)->toBe(JobStatus::QUEUED);
});

it('answers unknown jobs with an exception', function () {
    $id = new JobId('00000000-0000-4000-8000-000000000000');

    expect(fn () => $this->queue->status($id))->toThrow(JobException::class)
        ->and(fn () => $this->queue->requestCancel($id))->toThrow(JobException::class)
        ->and(fn () => new JobId('not-a-uuid'))->toThrow(JobException::class);
});

it('does not let a second session claim a leased job', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-jobs');
    $this->app = afinaBoot($file);
    $queue = new DatabaseTaskQueue($this->registry);
    $id = $queue->enqueue(afinaJob());

    $lease = ($this->worker)()->claimNext();
    $peer = new JobWorker($this->registry, new Heartbeat('peer'), 60, connection: 'peer');

    expect($lease)->not->toBeNull()
        ->and($peer->claimNext())->toBeNull()
        ->and((new DatabaseTaskQueue($this->registry, 'peer'))->enqueue(afinaJob())->value)->toBe($id->value);

    DB::disconnect('peer');
    DB::disconnect();
    @unlink($file);
});

it('runs from afina:jobs:drain and reports the counters', function () {
    $this->queue->enqueue(afinaJob());
    $this->app->instance(JobWorker::class, ($this->worker)());
    $command = new JobsDrainCommand();
    $command->setLaravel($this->app);
    $output = new BufferedOutput();
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
    $command->setInput(new ArrayInput(['--limit' => 5], $command->getDefinition()));

    expect($command->handle($this->app->make(JobWorker::class)))->toBe(0)
        ->and($output->fetch())->toContain('claimed 1, succeeded 1, retried 0, dead 0, cancelled 0, fenced 0, requeued 0');
});

it('honours an availableAt in another zone than the site', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Bratislava');

    try {
        Carbon::setTestNow('2026-12-06 10:00:00'); // 09:00 UTC
        $id = $this->queue->enqueue(new JobRequest('test.sync', 1, [], new ExecutionContext('shop'), availableAt: '2026-12-06T09:05:00Z'));

        $early = ($this->worker)()->run()->claimed;
        afinaAdvance(300);
        $due = ($this->worker)()->run()->claimed;
    } finally {
        date_default_timezone_set($zone);
    }

    expect($early)->toBe(0)->and($due)->toBe(1)->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});

it('refuses to fold a request of another schema version into an unfinished job', function () {
    $this->registry->register('test.sync', $this->handler, 2);
    $id = $this->queue->enqueue(afinaJob(['v' => 1]));

    expect(fn () => $this->queue->enqueue(new JobRequest('test.sync', 2, ['v' => 2], new ExecutionContext('shop', '', 'live'), 'sync', '', new RetryPolicy(3, 10, 100))))
        ->toThrow(JobException::class, 'schema version');

    ($this->worker)()->run();

    expect($this->handler->runs)->toBe([['v' => 1]])->and($this->queue->status($id)->generation)->toBe(1);
});

it('loses an enqueue race inside a caller transaction without aborting that transaction', function () {
    $queue = $this->queue;
    $request = afinaJob();
    $first = $queue->enqueue($request);

    // The insert a racing enqueue makes after its read missed the active row the other one took.
    [$lost, $count] = DB::transaction(fn () => [
        (fn () => $this->insert(DB::connection(), $request, JobTable::activeKey($request)))->call($queue),
        DB::table('afina_jobs')->count(),
    ]);

    expect($lost)->toBeNull()
        ->and($count)->toBe(1)
        ->and(afinaJobRow($first)->status)->toBe(JobStatus::QUEUED);
});

it('raises on an out-of-range value instead of reporting the insert as done', function () {
    $request = new JobRequest('test.sync', 5_000_000_000, ['v' => 1], new ExecutionContext('shop', '', 'live'), 'sync', '', new RetryPolicy(3, 10, 100));

    expect(fn () => (fn () => $this->insert(DB::connection(), $request, JobTable::activeKey($request)))->call($this->queue))
        ->toThrow(QueryException::class)
        ->and(DB::table('afina_jobs')->count())->toBe(0);
})->skip(fn () => !afinaOnServer(), 'SQLite integers have no column range');

it('keeps a job of a type without a handler waiting without spending attempts', function () {
    $id = $this->queue->enqueue(afinaJob());
    $bare = new JobWorker(new JobHandlerRegistry(), new Heartbeat(), 60);
    $lease = ($this->worker)()->claimNext();

    expect($bare->run()->claimed)->toBe(0)
        ->and($bare->process($lease))->toBe(JobStatus::RETRY);

    $row = afinaJobRow($id);
    expect($row->status)->toBe(JobStatus::RETRY)->and((int) $row->attempts)->toBe(0);

    Carbon::setTestNow('2026-12-06 10:10:00');
    $report = ($this->worker)()->run();

    expect($report->succeeded)->toBe(1)->and($this->queue->status($id)->state)->toBe(JobStatus::SUCCEEDED);
});
