<?php

namespace Elcreator\aFina\Admin;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Documents\BuyerLink;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Payments\ExternalMoneyReports;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\DecisionDomains;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFina\Connectors\MappingCheckFailed;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\MissingMappings;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Documents\DeadlineStore;
use Elcreator\aFina\Documents\DeadlineWatcher;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentException;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFileException;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservationStore;
use Elcreator\aFina\Documents\RecordedObservation;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Documents\WatchedDeadline;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\LocalAuthorization;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationDescriptor;
use Elcreator\aFina\Operations\OperationHandlers;
use Elcreator\aFina\Operations\OperationRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Payments\PaymentCancelException;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFina\Payments\PaymentSettlementException;
use Elcreator\aFina\Payments\PaymentSettlements;
use Elcreator\aFina\Payments\RefundRequestDecisions;
use Elcreator\aFina\Payments\RefundRequestException;
use Elcreator\aFina\Payments\RefundRequestRecord;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\Payments\ManualReceiptException;
use Elcreator\aFina\SCommerce\Payments\ManualMoneyReviews;
use Elcreator\aFina\SCommerce\Payments\ManualReceipts;
use Elcreator\aFina\SCommerce\Payments\PaymentMethodCatalog;
use Elcreator\aFina\SCommerce\OrderBackfill;
use Elcreator\aFina\SCommerce\InvalidOrderBackfillFilter;
use Elcreator\aFina\SCommerce\OrderBackfillException;
use Elcreator\aFina\SCommerce\OrderBackfillFilter;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\Obligations\ObligationException;
use Elcreator\aFina\Obligations\ObligationScope;
use Elcreator\aFina\Obligations\ObligationState;
use Elcreator\aFina\Obligations\Obligations;
use Elcreator\aFina\Periods\AgentHoldNotices;
use Elcreator\aFina\Periods\AgentNoticeSetting;
use Elcreator\aFina\Periods\PeriodReviews;
use Elcreator\aFina\Review\PreviewsReviewAction;
use Elcreator\aFina\Review\ReviewCase;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewPreview;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Review\ShowsReviewCase;
use Elcreator\aFina\Review\TakesProposals;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Security\Actor;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\ReceiptTimes;
use Elcreator\aFina\Transport\RemoteBackfill;
use Elcreator\aFina\Transport\RemoteDeliverySubscriber;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * What a manager can read and do in aFina, as plain methods over the services the commands use.
 * The AI agent tools and the manager module pages are thin layers over this one class, so both
 * apply the same permissions, argument checks, limits and audit trail.
 *
 * Kept free of any protocol or UI: permissions, argument checks and the shape of every answer run
 * in the ordinary test suite. Every method checks the manager's permission itself and answers from
 * an allowlist of fields: no credentials, webhook secrets, connection config, raw payloads,
 * receipt bodies, payment context or customer data (a quarantined payment receipt is shown by its
 * metadata only). Event payloads are shown only through the observe
 * view of the minimisation policy. Changes are recorded under the actor of {@see Access}.
 */
final class Operations
{
    public const PAGE_LIMIT = 50;
    /** The documents page stops asking a slow remote disk for its files after this long. */
    private const STORED_FILES_SECONDS = 3;

    public const SUBJECT_SETTING = 'cms.settings.aFina.mcp.subject_tools';

    /** A refund request waiting longer than this many days is shown as old: the customer may turn to a chargeback. */
    public const REFUND_REQUEST_OLD_DAYS = 'cms.settings.aFina.finance.refund_request_old_days';

    /** A worker whose last heartbeat is older than this is reported stale. */
    public const WORKER_STALE_SECONDS = Heartbeat::STALE_SECONDS;

    /** Bytes of one string a review row shows over the admin surfaces; longer ones are cut. */
    private const REVIEW_LEAF = 20000;

    /** Bytes of argument JSON a money operation may carry: the confirmation shows all of them. */
    private const MONEY_ARGUMENTS_SHOWN = 1000;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    // ---------------------------------------------------------------- reads

    /** @param array<string, mixed> $a */
    public function health(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $db = $this->db();
        $now = Carbon::now();
        $hours = $this->int($a, 'hours', 24, 1, 168);
        $queue = array_fill_keys([DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::PARKED, DeliveryStatus::RUNNING, DeliveryStatus::DEAD], 0);
        $history = 0;

        foreach ($db->table('afina_deliveries')->selectRaw('status, lane, count(*) as n')
            ->whereIn('status', array_keys($queue))->groupBy('status', 'lane')->get() as $row) {
            $queue[(string) $row->status] += (int) $row->n;
            $history += $row->lane === DeliveryLane::HISTORY && $row->status !== DeliveryStatus::DEAD ? (int) $row->n : 0;
        }

        // Parked deliveries wait on purpose, sometimes for weeks: they are not lag.
        $oldest = $db->table('afina_deliveries')->where('lane', DeliveryLane::LIVE)->whereIn('status', [DeliveryStatus::QUEUED, DeliveryStatus::RETRY])
            ->where(static fn (Builder $q) => $q->whereNull('next_at')->orWhere('next_at', '<=', $now))->min('created_at');

        $workers = [];
        $state = [DeliveryWorker::WORKER => 'never', JobWorker::WORKER => 'never'];

        foreach ($db->table('afina_heartbeats')->orderBy('worker')->get() as $row) {
            $beat = $row->beat_at === null ? null : Carbon::parse($row->beat_at);
            $stats = json_decode((string) $row->stats, true);
            $age = $beat === null ? null : (int) $beat->diffInSeconds($now, true);
            $stale = $age === null || $age > self::WORKER_STALE_SECONDS;
            $workers[] = [
                'worker' => (string) $row->worker,
                'beat_at' => self::time($beat),
                'age_seconds' => $age,
                'stale' => $stale,
                'stats' => is_array($stats) ? array_filter($stats, 'is_int') : [],
            ];
            $state[(string) $row->worker] = $stale ? 'stale' : 'running';
        }

        $since = $now->copy()->subHours($hours);
        $dead = $db->table('afina_deliveries')->where('status', DeliveryStatus::DEAD)->where('completed_at', '>=', $since)
            ->orderByDesc('completed_at')->limit(500)->get(['consumer_id', 'last_error', 'error_code']);
        $codes = [];
        $consumers = [];

        foreach ($dead as $row) {
            $code = MissingMappings::code($row) ?? 'unspecified';
            $codes[$code] = ($codes[$code] ?? 0) + 1;
            $consumers[(string) $row->consumer_id] = ($consumers[(string) $row->consumer_id] ?? 0) + 1;
        }

        arsort($codes);
        arsort($consumers);

        return [
            'version' => self::version(),
            'now' => self::time($now),
            'workers' => $workers,
            // running, stale or never, for afina:deliver (own cron line or supervisor) and afina:jobs:drain (CMS scheduler).
            'worker_state' => ['deliver' => $state[DeliveryWorker::WORKER], 'jobs' => $state[JobWorker::WORKER]],
            'queue' => $queue + ['history_pending' => $history],
            'jobs_unhandled' => $this->unhandledJobs($db),
            'lag_seconds' => $oldest === null ? 0 : (int) Carbon::parse($oldest)->diffInSeconds($now, true),
            'paused_consumers' => array_values(array_map(static fn (array $p) => [
                'consumer_id' => $p['consumer_id'],
                'reason' => $p['reason'],
                'paused_at' => self::time($p['paused_at']),
                'next_probe_at' => self::time($p['probe_at']),
            ], array_filter($this->pauses()->all(), static fn (array $p) => $p['paused']))),
            'history_paused' => $db->table('afina_consumer_pauses')->whereNotNull('history_paused_at')->orderBy('consumer_id')
                ->pluck('consumer_id')->map(static fn ($id) => (string) $id)->all(),
            'errors' => [
                'hours' => $hours,
                'dead' => count($dead),
                'by_code' => array_slice($codes, 0, 10, true),
                'by_consumer' => array_slice($consumers, 0, 10, true),
            ],
            'scommerce' => [
                'adapter' => $this->app->bound(SCommerceAdapter::class),
                'payment_methods' => self::scommerceActive(),
            ],
            'finance' => Schema::hasTable('afina_payments'),
            'remote_transport' => $this->remoteEnabled(),
            // env, file, missing, unreadable or invalid (Crypt::source()); never the key.
            'secret' => Crypt::source(),
            'reviews_open' => $this->reviewCounts(),
        ];
    }

    /**
     * Unfinished background jobs (queued, retrying or running on an expired lease) per type that has no handler in this process, for example the types of a
     * package switched off. They wait in the queue as they are.
     *
     * @return array<string, int>
     */
    private function unhandledJobs(\Illuminate\Database\Connection $db): array
    {
        $query = $db->table('afina_jobs')->selectRaw('job_type, count(*) as n')
            ->where(static fn (Builder $q) => $q->whereIn('status', [JobStatus::QUEUED, JobStatus::RETRY])
                ->orWhere(static fn (Builder $r) => EventTime::maybePassed($r->where('status', JobStatus::RUNNING), 'lease_until', Carbon::now())));
        $types = $this->app->make(JobHandlerRegistry::class)->types();

        if ($types !== []) {
            $query->whereNotIn('job_type', $types);
        }

        $out = [];

        foreach ($query->groupBy('job_type')->orderBy('job_type')->get() as $row) {
            $out[(string) $row->job_type] = (int) $row->n;
        }

        return $out;
    }

    /**
     * Open reviews per source (Review\ReviewSource); a source that fails is left out. Needs afina_view.
     *
     * @return array<string, int>
     */
    public function reviewCounts(): array
    {
        $this->access->require(Permissions::VIEW);
        $out = [];

        foreach ($this->reviewSources()->all() as $key => $source) {
            try {
                $out[$key] = max(0, $source->openCount(null));
            } catch (\Throwable) {
                // one package's table never breaks health or a badge
            }
        }

        return $out;
    }

    /**
     * Adjustments of agents that are held now, and how the e-mails about them went ({@see AgentHoldNotices::summary()}).
     * Needs afina_view.
     *
     * @return array{held: int, until: ?string, failed: int, unknown: int, bad_address: bool}
     */
    public function agentHolds(): array
    {
        $this->access->require(Permissions::VIEW);

        return AgentHoldNotices::summary($this->app->make(AgentNoticeSetting::class));
    }

    /**
     * The open reviews of every source, or of one (`source`) or one code (`code`), a page each (`page`, from 1).
     * What a source reports is cut and scrubbed (ReviewItem); a failing source is shown as failed.
     *
     * @param array<string, mixed> $a
     * @return array{sources: list<array<string, mixed>>, open_total: int, page: int, choices: list<array{source: string, label: string}>, confirm_all_actions: bool}
     */
    public function reviews(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $only = $this->text($a, 'source', 64);
        $code = $this->text($a, 'code', 64);
        $page = $this->int($a, 'page', 1, 1, 100000);
        $sources = $this->reviewSources()->all();

        if ($only !== '' && !isset($sources[$only])) {
            throw AdminFailure::invalid('source', 'Unknown review source "' . SecretMask::redact($only, 64) . '"; known: ' . implode(', ', array_keys($sources)) . '.');
        }

        $out = [];
        $choices = [];
        $total = 0;

        foreach ($sources as $key => $source) {
            $label = $this->reviewLabel($key, $source);
            $choices[] = ['source' => $key, 'label' => $label];
            $entry = ['source' => $key, 'label' => $label, 'open' => 0, 'items' => [], 'has_more' => false, 'failed' => false];

            try {
                $entry['open'] = max(0, $source->openCount(null));
                $total += $entry['open'];

                if ($only === '' || $only === $key) {
                    $items = array_slice($source->open($page, $code === '' ? [] : ['code' => $code]), 0, ReviewSource::PAGE_SIZE);
                    $entry['items'] = array_map(fn ($item) => $this->reviewRow($source, $this->readable($item)), $items);
                    $entry['has_more'] = count($items) >= ReviewSource::PAGE_SIZE;
                }
            } catch (\Throwable $e) {
                $entry['failed'] = true;
                $this->logger()->warning('aFina review source failed.', ['source' => $key, 'error' => $e::class]);
            }

            if ($only === '' || $only === $key) {
                $out[] = $entry;
            }
        }

        return ['sources' => $out, 'open_total' => $total, 'page' => $page, 'choices' => $choices, 'confirm_all_actions' => $this->confirmAllReviewActions()];
    }

    /** The reviews for an agent, which cannot resolve translation keys: action labels and warnings come as text. */
    public function reviewsForAgent(array $a): array
    {
        $result = $this->reviews($a);

        foreach ($result['sources'] as &$source) {
            $source['items'] = array_map(fn (array $item) => $this->itemForAgent($item), $source['items']);
        }

        return $result + (in_array($this->text($a, 'source', 64), ['', PeriodReviews::KEY], true) ? ['open_ledgers' => $this->ledgerAdmin()->standingForAgent()] : [])
            + ($this->text($a, 'source', 64) === ManualMoneyReviews::KEY ? ['earlier_captures' => $this->earlierCaptureAdmin()->list(Input::revision($a, 'captures_after') ?? 0)] : []);
    }

    /**
     * One open review for an agent (`source`, `case`, `details_page`): what reviewCase() shows, without personal values and
     * without what people wrote in its history.
     *
     * @throws AdminFailure not_found when it is closed or its source shows no single review
     */
    public function reviewCaseForAgent(array $a): array
    {
        $case = $this->reviewCase($a) ?? throw AdminFailure::notFound('That review is not open any more, or its source shows no single review; list the reviews again.');
        $case['item'] = $this->itemForAgent($case['item']);
        $case['history'] = array_map(static fn (array $one) => array_diff_key($one, array_flip(['reason', 'evidence', 'inputs'])), $case['history']);

        if (isset($case['table'])) {
            $case['table'] = $this->tableForAgent($case['table']);
        }

        return ['case' => array_diff_key($case, array_flip(['written', 'personal', 'can_reveal', 'confirm_all_actions']))];
    }

    private function itemForAgent(array $item): array
    {
        foreach ($item['links'] ?? [] as $i => $link) {
            $item['links'][$i]['label'] = $this->translated($link['label'], [], $link['label']);
        }

        foreach ($item['actions'] as &$action) {
            $action['label'] = $this->translated($action['label'], [], $action['label']);
            $action['confirm'] = $this->translated($action['confirm'], [], $action['confirm']);

            foreach ($action['inputs'] ?? [] as $i => $input) {
                $action['inputs'][$i]['label'] = $this->translated($input['label'], [], $input['label']);
                $action['inputs'][$i]['help'] = $this->translated($input['help'], [], $input['help']);
            }
        }

        return $item;
    }

    private function tableForAgent(array $table): array
    {
        $table['columns'] = array_map(fn (string $label) => $this->translated($label, [], $label), $table['columns']);

        return isset($table['title']) ? array_replace($table, ['title' => $this->translated($table['title'], [], $table['title'])]) : $table;
    }

    /** `reviews.confirm_all_actions`: the manager confirms every review action, not only the flagged ones. */
    public function confirmAllReviewActions(): bool
    {
        return filter_var($this->app['config']->get('cms.settings.' . aFinaServiceProvider::NAME . '.reviews.confirm_all_actions', true), FILTER_VALIDATE_BOOLEAN);
    }

    /** What people or agents wrote needs afina_manage; anybody else sees only that it exists. */
    private function readable(ReviewItem $item): ReviewItem
    {
        return $item->written === [] || $this->access->can(Permissions::MANAGE) ? $item
            : $item->withoutWritten($this->translated('aFina::global.ui_review_detail_hidden', [], '(hidden)'));
    }

    /** Actions and actions_only count only for a source that can run them; for any other the item closes as before. */
    private function reviewRow(ReviewSource $source, ReviewItem $item): array
    {
        $row = $item->toArray();

        if (!$source instanceof ResolvesWithAction) {
            $row['actions'] = [];
            $row['closable_by'] = ReviewItem::CLOSABLE_ANY;
        } else {
            // an action that asks for input or has a preview cannot run without the source taking it
            $row['actions'] = array_values(array_filter($row['actions'], static fn (array $x) => (!isset($x['inputs']) || self::takesInputs($source))
                && (!isset($x['preview']) || $source instanceof PreviewsReviewAction)));
        }

        foreach ($row['actions'] as $i => $action) {
            if (isset($action['permission'])) {
                $row['actions'][$i]['allowed'] = $this->access->can($action['permission']);
            }
        }

        if (isset($row['deadline'])) {
            $row['overdue'] = $row['deadline'] < Carbon::now('UTC')->format('Y-m-d');
        }

        return $row + ($source instanceof ShowsReviewCase || (isset($row['details_total']) && $source instanceof ResolvesWithAction) ? ['has_case' => true] : [])
            + ($source instanceof TakesProposals ? ['takes_proposals' => true] : []);
    }

    private static function takesInputs(ReviewSource $source): bool
    {
        return $source instanceof ResolvesWithActionInputs || $source instanceof ResolvesWithNotice;
    }

    /**
     * One open review with both sides field by field, its rows, all its details and its history (Review\ShowsReviewCase),
     * null when it is closed or its source shows none. What people wrote (reasons, evidence, inputs) needs afina_manage.
     *
     * @param array<string, mixed> $a source, case (the id of the review), details_page (for one with paged details)
     * @param bool $personal shows personal values too, read now from both sides; needs afina_documents_view. For the
     *        manager's screen only, never for an agent
     * @return array<string, mixed>|null
     */
    public function reviewCase(array $a, bool $personal = false): ?array
    {
        $this->access->require(Permissions::VIEW);

        if ($personal) {
            $this->access->require(Permissions::DOCUMENTS);
        }

        $key = $this->required($a, 'source', 64);
        $this->required($a, 'case', ReviewItem::MAX_ID_BYTES);
        $id = (string) $a['case'];
        $page = $this->int($a, 'details_page', 1, 1, 1000);
        $source = $this->reviewSources()->get($key) ?? throw AdminFailure::notFound('No review source "' . SecretMask::redact($key, 64) . '".');

        try {
            $case = $source instanceof ShowsReviewCase ? $source->reviewCase($id, $personal) : null;

            // a source without a page of its own still has to show the details a list leaves out
            if (!$source instanceof ShowsReviewCase && $source instanceof ResolvesWithAction && ($item = $source->find($id))?->pagedDetails) {
                $case = new ReviewCase($item);
            }
        } catch (\Throwable $e) {
            $this->logger()->warning('aFina review source failed.', ['source' => $key, 'error' => $e::class]);

            throw AdminFailure::refused('The review could not be read; the package reports the cause in the log.');
        }

        if ($case === null) {
            return null;
        }

        if ($personal) {
            $this->logger()->info('aFina showed the personal values of a review.', ['source' => $key, 'id' => $case->item->id, 'actor' => $this->access->actorId()]);
        }

        $written = $this->access->can(Permissions::MANAGE);
        $item = $this->readable($case->item);
        $history = array_map(static fn (array $one) => $written ? $one : array_replace($one, ['reason' => null, 'evidence' => null, 'inputs' => []]), $case->history);

        return [
            'source' => $key,
            'label' => $this->reviewLabel($key, $source),
            'item' => $this->reviewRow($source, $item),
            'fields' => self::redactLeaves($case->fields, 300),
            'history' => self::redactLeaves($history, 500),
            'written' => $written,
            'personal' => $case->personal,
            'can_reveal' => $case->hasPersonal && $this->access->can(Permissions::DOCUMENTS),
            'confirm_all_actions' => $this->confirmAllReviewActions(),
        ] + ($case->table === null ? [] : ['table' => $case->table->toArray()])
            + ($item->pagedDetails ? ['details' => $item->detailsPage($page)] : []);
    }

    /**
     * What still has to happen on the accounting side, by source: the duties (deadlines, reads of the accounting service,
     * settings that switch an export off, open reviews and what packages add) with their state, scoped by `entity` (legal
     * entity), `connection`, `environment`, `order`, `period` (YYYY-MM), `code`, `state` (outstanding by default, all, or one state), one
     * `source` and a `page`. A source that cannot apply a filter is left out and named in `unscoped`. Amounts need
     * afina_documents_view. Who fulfilled a duty by hand, and what they wrote, is for the manager pages with afina_manage. No customer data.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    public function obligations(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $filters = [];

        foreach (ObligationScope::FILTERS as $name) {
            if (($value = $this->text($a, $name, 191)) !== '') {
                $filters[$name] = $value;
            }
        }

        $only = $this->text($a, 'source', 64);
        $service = $this->obligationService();
        $keys = array_keys($service->sources());

        if ($only !== '' && !in_array($only, $keys, true)) {
            throw AdminFailure::invalid('source', 'Unknown obligation source "' . SecretMask::redact($only, 64) . '"; known: ' . implode(', ', $keys) . '.');
        }

        try {
            $state = $this->text($a, 'state', 24);
            $scope = new ObligationScope($filters, $state === '' ? ObligationState::FILTER_OUTSTANDING : ($state === 'all' ? null : $state), $this->access->can(Permissions::DOCUMENTS));
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('filter', $e->getMessage());
        }

        $page = $this->int($a, 'page', 1, 1, 100000);
        $read = $service->read($scope, $page, $only === '' ? null : $only);
        $written = $this->access->can(Permissions::MANAGE);
        // What people wrote stays on the manager pages, as the reasons of document statuses do.
        $text = $written && $this->access->channel === Access::MANAGER;

        foreach ($read['sources'] as &$source) {
            foreach ($source['items'] as &$item) {
                isset($item['manual']) && !$text && $item['manual'] = ['at' => $item['manual']['at']];
                // The evidence a source reports is free text, as restricted as the reasons of document statuses.
                !$text && $item['evidence'] = null;
            }
        }

        unset($source, $item);

        return $read + ['page' => $page, 'state' => $scope->state, 'choices' => $service->choices(), 'states' => ObligationState::ALL, 'can_see_amounts' => $scope->amounts, 'can_fulfil' => $written];
    }

    /** The obligations for an agent, which cannot resolve translation keys: titles, origins, remedies and link labels come as text. */
    public function obligationsForAgent(array $a): array
    {
        $result = $this->obligations($a);

        foreach ($result['sources'] as &$source) {
            $source['label'] = $this->translated($source['label'], [], $source['label']);

            foreach ($source['items'] as &$item) {
                $item['title'] = $this->translated($item['title'], $item['title_params'], $item['title']);

                foreach (['origin', 'remedy'] as $field) {
                    $item[$field] = $this->translated($item[$field], [], $item[$field]);
                }

                foreach ($item['links'] as $i => $link) {
                    $item['links'][$i]['label'] = $this->translated($link['label'], [], $link['label']);
                }
            }
        }

        return $result;
    }

    /**
     * Duties that still wait, for a badge: every source, no filters. `failed` is true when a source could not be read,
     * so the count is not the whole.
     *
     * @return array{count: int, failed: bool}
     */
    public function obligationCount(): array
    {
        $this->access->require(Permissions::VIEW);
        $read = $this->obligationService()->outstanding();

        return ['count' => $read['count'], 'failed' => $read['failed'] !== []];
    }

    /**
     * Records that a person did an outstanding duty by hand. It writes nothing to any service, closes nothing in the source
     * and cannot authorize a money movement or a document. The manager gives a reason and the evidence (a document number, a
     * link, the accountant's note) and confirms; an agent passes confirm=true and may omit either when the owner said to skip
     * it, which is stored as none.
     *
     * @param array<string, mixed> $a source, ref (as listed), reason, evidence, confirm
     */
    public function obligationFulfil(array $a, bool $agent = false): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $source = $this->required($a, 'source', 64);
        $this->required($a, 'ref', \Elcreator\aFina\Obligations\Obligation::MAX_REF_BYTES);
        $ref = (string) $a['ref']; // as listed: never trimmed
        $reason = $agent ? $this->text($a, 'reason', 500) : $this->reason($a);
        $evidence = $agent ? $this->text($a, 'evidence', 500) : $this->required($a, 'evidence', 500);
        $this->confirmed($a);

        try {
            $duty = $this->obligationService()->fulfil($source, $ref, $this->access->actorId(), $reason === '' ? null : $reason, $evidence === '' ? null : $evidence, new ObligationScope());
        } catch (ObligationException $e) {
            throw match ($e->reason) {
                ObligationException::UNKNOWN => AdminFailure::notFound(SecretMask::redact($e->getMessage(), 300)),
                ObligationException::REFUSED => AdminFailure::refused(SecretMask::redact($e->getMessage(), 300)),
                default => AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300)),
            };
        }

        $this->logger()->info('aFina obligation fulfilled by hand.', ['source' => $source, 'actor' => $this->access->actorId(), 'reason' => $reason !== '', 'evidence' => $evidence !== '']);

        $shown = $duty->toArray();
        $agent && isset($shown['manual']) && $shown['manual'] = ['at' => $shown['manual']['at']];

        return ['source' => $source, 'ref' => $ref, 'state' => $duty->state, 'obligation' => $shown];
    }

    /**
     * Takes back a statement that a duty was done by hand: it counts as outstanding again, as its source reports it.
     *
     * @param array<string, mixed> $a source, ref, reason, confirm
     */
    public function obligationReopen(array $a, bool $agent = false): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $source = $this->required($a, 'source', 64);
        $this->required($a, 'ref', \Elcreator\aFina\Obligations\Obligation::MAX_REF_BYTES);
        $ref = (string) $a['ref'];
        $reason = $agent ? $this->text($a, 'reason', 500) : $this->reason($a);
        $this->confirmed($a);

        try {
            $this->obligationService()->reopen($source, $ref, $this->access->actorId(), $reason === '' ? null : $reason);
        } catch (ObligationException $e) {
            throw $e->reason === ObligationException::UNKNOWN ? AdminFailure::notFound(SecretMask::redact($e->getMessage(), 300)) : AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300));
        }

        $this->logger()->info('aFina obligation reopened.', ['source' => $source, 'actor' => $this->access->actorId()]);

        return ['source' => $source, 'ref' => $ref, 'status' => 'reopened'];
    }

    private function obligationService(): Obligations
    {
        return $this->app->make(Obligations::class);
    }

    /** A source whose label fails is shown by its key, not as a broken tab. */
    private function reviewLabel(string $key, ReviewSource $source): string
    {
        try {
            return $source->label();
        } catch (\Throwable) {
            return $key;
        }
    }

    public function settingHelps(): SettingHelps
    {
        return $this->app->make(SettingHelps::class);
    }

    private function reviewSources(): ReviewSources
    {
        return $this->app->make(ReviewSources::class);
    }

    /** @param array<string, mixed> $a */
    public function connections(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $provider = $this->text($a, 'provider', 64);
        $status = $this->text($a, 'status', 32);

        $admin = $this->connectionAdmin();

        return [
            'connections' => array_map(fn (Connection $c) => $admin->view($c) + $this->links($c),
                $this->connectionRepository()->list($provider === '' ? null : $provider, $status === '' ? null : $status)),
            // What afina.connection.save can create: provider, type, environments and fields (secret ones marked).
            'providers' => $admin->providers(),
        ];
    }

    /**
     * For the manager's screens only: links to the connection, or to a document of it, in the service's web app.
     *
     * @return array{links?: list<array{label: string, url: string}>}
     */
    private function links(?Connection $connection, ?LegalDocument $document = null): array
    {
        if ($this->access->channel !== Access::MANAGER) {
            return [];
        }

        return ['links' => $connection === null || !$this->app->bound(ConnectionSources::class) ? [] : $this->app->make(ConnectionSources::class)->links($connection, $document)];
    }

    /** Creating, changing and checking connections, with this manager, channel and gate. */
    public function connectionAdmin(): ConnectionAdmin
    {
        return new ConnectionAdmin($this->app, $this->access, $this->gate);
    }

    /** Who issues the invoices of an order: rules, check and decisions, with this manager, channel and gate. */
    public function issuerAdmin(): IssuerAdmin
    {
        return new IssuerAdmin($this->app, $this->access, $this->gate);
    }

    /** Where the corrections of documents stand and a person's decisions about them, with this manager, channel and gate. */
    public function correctionAdmin(): CorrectionAdmin
    {
        return new CorrectionAdmin($this->app, $this->access, $this->logger(), $this->gate);
    }

    /** The ledgers and a person's standing answers about their periods, with this manager, channel and gate. */
    public function ledgerAdmin(): LedgerAdmin
    {
        return new LedgerAdmin($this->app, $this->access, $this->logger(), $this->gate);
    }

    /** Payments counted from a paid status alone, with this manager, channel and gate. */
    public function earlierCaptureAdmin(): EarlierCaptureAdmin
    {
        return new EarlierCaptureAdmin($this->app, $this->access, $this->logger(), $this->gate);
    }

    /** The E-mail tab and its test e-mail, with this manager, channel and gate. */
    public function buyerMailAdmin(): BuyerMailAdmin
    {
        return new BuyerMailAdmin($this->app, $this->access, $this->gate, $this->buyerMailLog());
    }

    /** The log of e-mails to buyers, sending one again and proposing it, with this manager, channel and gate. */
    public function buyerMailLog(): BuyerMailLog
    {
        return new BuyerMailLog($this->app, $this->access, $this->logger(), $this->gate);
    }

    /** The e-mails other packages sent through aFina, read only. */
    public function packageMailLog(): PackageMailLog
    {
        return new PackageMailLog($this->app, $this->access);
    }

    /** Previewing, dating, applying and taking back changes of settings, and their history, with this manager, channel and gate. */
    public function settingAdmin(): SettingAdmin
    {
        return new SettingAdmin($this->app, $this->access, $this->gate);
    }

    /**
     * Both dimensions of the setup for an agent, which cannot resolve translation keys: the texts come resolved, and
     * the adviser's name and the owner's notes stay on the manager pages.
     *
     * @param array<string, mixed> $a environment, connection, status
     */
    public function setupForAgent(array $a): array
    {
        return $this->setupAdmin()->report($a, true);
    }

    /** The setup checks, with this manager, channel and gate. */
    public function setupAdmin(): SetupAdmin
    {
        return new SetupAdmin($this->app, $this->access, $this->gate);
    }

    /** Questions for an accountant, with this manager, channel and gate. */
    public function questionnaireAdmin(): QuestionnaireAdmin
    {
        return new QuestionnaireAdmin($this->app, $this->access, $this->gate);
    }

    /** Acknowledgments, owner decisions and the evidence behind approvals, with this manager, channel and gate. */
    public function evidenceAdmin(): EvidenceAdmin
    {
        return new EvidenceAdmin($this->app, $this->access, $this->gate);
    }

    /** Approved settings profiles, with this manager, channel and gate. */
    public function profileAdmin(): ProfileAdmin
    {
        return new ProfileAdmin($this->app, $this->access, $this->gate);
    }

    /** @param array<string, mixed> $a */
    public function deliveries(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        [$page, $limit] = $this->paging($a);
        $query = $this->db()->table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id');

        if (($consumer = $this->text($a, 'consumer', 128)) !== '') {
            $query->where('d.consumer_id', $consumer);
        }

        if (($status = $this->text($a, 'status', 16)) !== '') {
            if (!in_array($status, DeliveryStatus::ALL, true)) {
                throw AdminFailure::invalid('status', 'Unknown status; use queued, running, retry, parked, succeeded, dead, ignored or cancelled.');
            }
            $query->where('d.status', $status);
        }

        if (($lane = $this->lane($a, '')) !== '') {
            $query->where('d.lane', $lane);
        }

        if (($code = $this->text($a, 'code', 64)) !== '') {
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{1,63}$/D', $code) !== 1) {
                throw AdminFailure::invalid('code', 'An error code is letters, digits and underscores, such as UNMAPPED_PRODUCT.');
            }
            // Codes are upper case; rows from before the error_code column are not matched. The park code
            // also finds a delivery that went dead waiting (PARKED_EXPIRED), like deliveriesRetry().
            $code = strtoupper($code);
            $query->where(static fn (Builder $q) => $q->where('d.error_code', $code)->orWhere('d.park_code', $code));
        }

        if (($event = $this->text($a, 'event', 64)) !== '') {
            preg_match(self::UUID, $event) === 1 ? $query->where('d.event_id', $event) : $query->where('e.event_type', $event);
        }

        if (($order = $this->text($a, 'order', 64)) !== '') {
            $payments = Schema::hasTable('afina_payments')
                ? $this->db()->table('afina_payments')->where('order_local_id', $order)->limit(100)->pluck('uuid')->all() : [];
            // Document events have the document as their subject: found through the document's order links.
            $documents = Schema::hasTable('afina_document_links') ? $this->db()->table('afina_documents')->whereIn('id', $this->db()->table('afina_document_links')
                ->where('type', 'order')->where('target_id', $order)->select('document_id'))->limit(100)->pluck('uuid')->all() : [];
            $query->where(static fn (Builder $q) => $q->where(static fn (Builder $q) => $q->where('e.source_entity_type', 'order')->where('e.source_entity_id', $order))
                ->when($payments !== [], static fn (Builder $q) => $q->orWhereIn('e.source_entity_id', $payments))
                ->when($documents !== [], static fn (Builder $q) => $q->orWhere(static fn (Builder $q) => $q->where('e.source_entity_type', LegalDocument::ENTITY)
                    ->whereIn('e.source_entity_id', $documents))));
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('d.updated_at')->orderBy('d.id')->offset(($page - 1) * $limit)->limit($limit)
            ->get(['d.id', 'd.event_id', 'd.consumer_id', 'd.status', 'd.lane', 'd.attempts', 'd.next_at', 'd.completed_at', 'd.created_at',
                'd.updated_at', 'd.last_error', 'd.remedy', 'd.error_code', 'd.park_code', 'd.park_reason', 'd.wake_on', 'd.parked_at', 'd.parked_ts', 'd.parked_until',
                'd.parked_until_ts',
                'd.park_checks', 'e.event_type', 'e.source_entity_type', 'e.source_entity_id']);

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $page * $limit < $total,
            'deliveries' => $rows->map(fn (object $row) => $this->deliveryView($row))->all(),
        ];
    }

    /** One delivery as the list and show tools answer it: error, its code and the translated remedy. */
    private function deliveryView(object $row): array
    {
        $failure = Remedy::fromRow($row->last_error, $row->remedy);

        return [
            'id' => (string) $row->id,
            'consumer' => (string) $row->consumer_id,
            'status' => (string) $row->status,
            'lane' => (string) $row->lane,
            'attempts' => (int) $row->attempts,
            'event' => [
                'id' => (string) $row->event_id,
                'type' => (string) $row->event_type,
                'entity' => $row->source_entity_type . ':' . $row->source_entity_id,
            ],
            'error_code' => MissingMappings::code($row),
            'error' => $failure['error'] === '' ? null : ErrorCode::redact($failure['error'], (string) ($row->error_code ?? '')),
            'remedy' => $failure['remedy'] === '' ? null : Remedy::text($failure['remedy']),
            'remedy_key' => Remedy::isKey($failure['remedy']) ? $failure['remedy'] : null,
            'created_at' => self::time($row->created_at),
            'updated_at' => self::time($row->updated_at),
            'next_at' => in_array($row->status, DeliveryStatus::DUE, true) ? self::time($row->next_at) : null,
            'completed_at' => self::time($row->completed_at),
            'park' => self::parkView($row),
        ];
    }

    /**
     * What a parked delivery waits for, also kept on one that went dead as `parked_expired`: its code,
     * reason, subjects (`source/entity_type/entity_id`), since when and until when.
     *
     * @return array{code: string, reason: string, waits_for: list<string>, since: ?string, until: ?string, rechecks: int}|null
     */
    private static function parkView(object $row): ?array
    {
        if (($row->park_code ?? null) === null) {
            return null;
        }

        $wakeOn = json_decode((string) $row->wake_on, true);

        return [
            'code' => (string) $row->park_code,
            'reason' => SecretMask::redact((string) $row->park_reason),
            'waits_for' => array_values(array_map(
                static fn (array $s) => ($s['source'] ?? '') . '/' . ($s['entity_type'] ?? '') . '/' . ($s['entity_id'] ?? ''),
                array_filter(is_array($wakeOn) ? $wakeOn : [], 'is_array'),
            )),
            'since' => self::time(EventTime::fixed($row, 'parked_at', EventTime::LATER)),
            'until' => self::time(EventTime::fixed($row, 'parked_until', EventTime::LATER)),
            'rechecks' => (int) $row->park_checks,
        ];
    }

    /** @param array<string, mixed> $a */
    public function deliveryShow(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $id = $this->uuid($a, 'delivery');
        $row = $this->db()->table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id')->where('d.id', $id)
            ->first(['d.*', 'e.event_type', 'e.source_entity_type', 'e.source_entity_id', 'e.source', 'e.occurred_at']);

        if ($row === null) {
            throw AdminFailure::notFound("Delivery {$id} does not exist.");
        }

        $out = $this->deliveryView($row) + ['lease_until' => $row->status === DeliveryStatus::RUNNING ? self::time(EventTime::read($row, 'lease_until', EventTime::LATER)) : null];
        $out['event'] += ['source' => (string) $row->source, 'occurred_at' => self::utc($row->occurred_at), 'view' => null];

        try {
            $record = (new EventStore())->find((string) $row->event_id);

            if ($record !== null) {
                // Always the observe view: the consumer's own policy may be `full`.
                $view = (new Minimiser())->project($record, '');
                $out['event']['view'] = $view->event->payload;
                $out['event']['redacted_paths'] = count($view->redactions);
            }
        } catch (\Throwable $e) {
            $out['event']['view_error'] = (new \ReflectionClass($e))->getShortName();
        }

        $out['actions'] = $this->db()->table('afina_delivery_actions')->where('delivery_id', $id)->orderByDesc('created_at')->limit(20)
            ->get()->map(static fn (object $r) => [
                'action' => (string) $r->action,
                'from_status' => (string) $r->from_status,
                'actor' => (string) $r->actor_id,
                'reason' => (string) $r->reason,
                'at' => self::time($r->created_at),
            ])->all();

        return ['delivery' => $out];
    }

    /** @param array<string, mixed> $a */
    public function consumers(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $db = $this->db();
        $registry = $this->app->make(SubscriptionRegistry::class);
        $state = $db->table('afina_consumer_pauses')->get()->keyBy('consumer_id');
        $counts = [];

        foreach ($db->table('afina_deliveries')->selectRaw('consumer_id, status, count(*) as n')->groupBy('consumer_id', 'status')->get() as $row) {
            $counts[(string) $row->consumer_id][(string) $row->status] = (int) $row->n;
        }

        // Errors retry with backoff and never pause the lane; only an unavailable service does.
        $retrying = $db->table('afina_deliveries')->where('lane', 'live')->where('status', 'retry')
            ->selectRaw('consumer_id, count(*) as n')->groupBy('consumer_id')->pluck('n', 'consumer_id')->all();

        $ids = array_values(array_unique([...$registry->consumers(), ...array_map('strval', $state->keys()->all()), ...array_map('strval', array_keys($counts))]));
        sort($ids, SORT_STRING);
        $handled = $registry->handledConsumers();
        $history = $this->historyDecision();
        $out = [];

        foreach (array_slice($ids, 0, 200) as $id) {
            $subscription = $registry->get($id);
            $row = $state->get($id);
            $out[] = [
                'consumer' => $id,
                'subscribed' => $subscription !== null,
                'event_types' => $subscription['event_types'] ?? [],
                'environment' => $subscription === null ? null : $registry->environment($id),
                'connection_id' => ($subscription['connection_id'] ?? '') === '' ? null : $subscription['connection_id'],
                'handled_here' => in_array($id, $handled, true),
                'paused' => $row !== null && $row->paused_at !== null,
                'pause_reason' => $row?->reason === null ? null : (string) $row->reason,
                'paused_at' => self::time($row?->paused_at),
                'next_probe_at' => self::time($row?->probe_at),
                'waits_in_row' => (int) ($row?->waits ?? 0),
                'live_retrying' => (int) ($retrying[$id] ?? 0),
                'history_lane' => [
                    'paused' => $row !== null && $row->history_paused_at !== null,
                    'paused_at' => self::time($row?->history_paused_at),
                    'next_batch_at' => self::time($row?->history_next_at),
                    'slowed_until' => self::time($row?->slow_until),
                ],
                'history_decision' => $id === RemoteDeliverySubscriber::CONSUMER ? $history : null,
                'deliveries' => $counts[$id] ?? [],
                'recent_actions' => $db->table('afina_delivery_actions')->where('consumer_id', $id)->where('delivery_id', '')
                    ->orderByDesc('created_at')->limit(5)->get()->map(static fn (object $r) => [
                        'action' => (string) $r->action, 'actor' => (string) $r->actor_id, 'reason' => (string) $r->reason, 'at' => self::time($r->created_at),
                    ])->all(),
            ];
        }

        return ['consumers' => $out, 'truncated' => count($ids) > 200];
    }

    /** The consumer ids `consumers()` lists, without their details. */
    public function consumerIds(): array
    {
        $this->access->require(Permissions::VIEW);
        $db = $this->db();
        $ids = array_values(array_unique([
            ...$this->app->make(SubscriptionRegistry::class)->consumers(),
            ...array_map('strval', $db->table('afina_consumer_pauses')->pluck('consumer_id')->all()),
            ...array_map('strval', $db->table('afina_deliveries')->distinct()->pluck('consumer_id')->all()),
        ]));
        sort($ids, SORT_STRING);

        return array_slice($ids, 0, 200);
    }

    /** @param array<string, mixed> $a */
    public function mappings(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $connection = $this->connection($this->required($a, 'connection', 64));
        $repository = $this->app->make(MappingRepository::class);

        $mappings = array_map(static fn ($m) => [
            'domain' => $m->domain,
            'key' => $m->sourceKey,
            'source' => $m->source,
            'value' => is_array($m->value) ? SecretMask::tree($m->value) : (is_string($m->value) ? SecretMask::redact($m->value) : $m->value),
            'revision' => $m->revision,
            'managed_by' => $m->managedBy,
            'origin' => $m->origin,
        ], $repository->list($connection->id(), $connection->environment()));

        $missing = [];

        foreach ($this->missingMappings()->of($connection) as [$deliveryId, $domain, $key, $code]) {
            $slot = $domain . ':' . $key;
            $missing[$slot] ??= ['domain' => $domain, 'key' => $key, 'error_code' => $code, 'deliveries' => 0, 'sample' => [],
                'mapped_now' => $repository->resolve(new MappingQuery($domain, $key, $connection->id(), $connection->environment())) !== null];
            $missing[$slot]['deliveries']++;

            if (count($missing[$slot]['sample']) < 5) {
                $missing[$slot]['sample'][] = $deliveryId;
            }
        }

        return ['connection_id' => $connection->id(), 'environment' => $connection->environment(), 'mappings' => $mappings, 'missing' => array_values($missing)];
    }

    /** @param array<string, mixed> $a */
    public function payments(array $a): array
    {
        $this->access->require(Permissions::VIEW);

        if (!Schema::hasTable('afina_payments')) {
            throw AdminFailure::refused('aFina Finance has no payments table on this site.');
        }

        [$page, $limit] = $this->paging($a);
        $query = $this->db()->table('afina_payments');

        foreach (['order' => 'order_local_id', 'status' => 'status', 'provider' => 'provider', 'environment' => 'environment', 'connection' => 'connection_id'] as $arg => $column) {
            if (($value = $this->text($a, $arg, 64)) !== '') {
                $query->where($column, $value);
            }
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get([
            'id', 'uuid', 'connection_id', 'provider', 'environment', 'commerce_source', 'order_local_type', 'order_local_id', 'amount_minor', 'currency',
            'ledger_kind', 'method_code', 'status', 'authorized_minor', 'captured_minor', 'refunded_minor', 'disputed_minor', 'remote_payment_id',
            'failure_code', 'failure_fact_id', 'failure_outcome', 'failed_at', 'pending_stage', 'created_at', 'updated_at', 'create_operation_key',
            'collection_owner', 'account_key', 'create_operation_id',
            ...(Schema::hasColumn('afina_payments', 'poll_next_at') ? ['poll_attempts', 'poll_next_at'] : []),
            ...(Schema::hasColumn('afina_payments', 'cancel_requested_at') ? ['cancel_requested_at', 'cancel_requested_by', 'cancel_reason'] : []),
            ...(Schema::hasColumn('afina_payments', 'late_captured_at')
                ? ['late_captured_at', 'late_capture_reviewed_at', 'late_capture_reviewed_by', 'late_capture_review', 'late_capture_review_reason'] : []),
            ...array_intersect(['created_ts', 'late_captured_ts', 'late_capture_reviewed_ts', 'cancel_requested_ts', 'day_zone', 'day_zone_from', 'capture_due_at'],
                Schema::getColumnListing('afina_payments')),
        ]);
        $facts = $rows->isEmpty() ? collect() : $this->db()->table('afina_transactions')->whereIn('payment_id', $rows->pluck('id')->all())
            ->orderBy('occurred_at')->get(['payment_id', 'type', 'amount_minor', 'currency', 'effect_code', 'occurred_at', 'event_id'])->groupBy('payment_id');
        $references = $this->orderReferences($rows->all());
        $cancels = $this->app->bound(PaymentCancellations::class) ? $this->app->make(PaymentCancellations::class) : null;
        $states = $this->app->bound(PaymentSettlements::class) ? $this->app->make(PaymentSettlements::class)->describe($rows->all()) : [];
        // By table name: the kernel reads Finance tables but never imports Finance.
        $refunds = $rows->isEmpty() || !Schema::hasTable('afina_refunds') ? collect() : $this->db()->table('afina_refunds')
            ->whereIn('payment_id', $rows->pluck('id')->all())->orderBy('id')
            ->get(['payment_id', 'uuid', 'status', 'amount_minor', 'currency', 'provider_refund_id', 'idempotency_key', 'error_code', 'recover_next_at', 'created_at', 'updated_at',
                ...array_intersect(['created_ts', 'day_zone', 'day_zone_from'], Schema::getColumnListing('afina_refunds'))])
            ->groupBy('payment_id');

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $page * $limit < $total,
            'payments' => $rows->map(fn (object $p) => [
                'id' => (string) $p->uuid,
                'connection_id' => (string) $p->connection_id,
                'provider' => (string) $p->provider,
                'environment' => (string) $p->environment,
                'order' => $p->order_local_id === '' ? null : ['source' => (string) $p->commerce_source, 'type' => (string) $p->order_local_type, 'id' => (string) $p->order_local_id],
                'amount_minor' => (int) $p->amount_minor,
                'currency' => (string) $p->currency,
                'kind' => (string) $p->ledger_kind,
                'method' => (string) $p->method_code,
                'status' => (string) $p->status,
                // Only while pending: awaiting_customer (payment page opened) or processing (the customer finished, money on its way).
                'pending_stage' => $p->status === 'pending' && in_array($p->pending_stage, ['awaiting_customer', 'processing'], true) ? (string) $p->pending_stage : null,
                'authorized_minor' => (int) $p->authorized_minor,
                'captured_minor' => (int) $p->captured_minor,
                'refunded_minor' => (int) $p->refunded_minor,
                'disputed_minor' => (int) $p->disputed_minor,
                'remote_payment_id' => $p->remote_payment_id === null ? null : (string) $p->remote_payment_id,
                // Status lookups of afina:finance:recover (ReportsPaymentStatus): those in a row that changed nothing, and the next one.
                'poll' => !in_array($p->status, ['pending', 'partially_captured'], true) || !isset($p->poll_attempts) ? null : [
                    'attempts' => (int) $p->poll_attempts,
                    'next_at' => self::time($p->poll_next_at),
                ],
                // Whether a person can cancel it at its provider now (pending only).
                'can_cancel' => $p->status === 'pending' && $p->remote_payment_id !== null && $cancels?->cancellable((string) $p->provider) === true
                    && ($states[$p->uuid]['blocked'] ?? null) === null,
                // Why it cannot be ended now: a PaymentSettlements code and its text; null when it can be, or is settled.
                'cancel_blocked' => $states[$p->uuid]['blocked'] ?? null,
                'cancel_blocked_text' => ($states[$p->uuid]['blocked'] ?? null) === null ? null
                    : $this->translated('aFina::global.payment_blocked_' . $states[$p->uuid]['blocked'], [], 'This payment cannot be ended now: ' . $states[$p->uuid]['blocked'] . '.'),
                // What a person can do in the Payments tab: look up a create without a known outcome, or ask about a pending payment.
                'can_look_up' => $states[$p->uuid]['look_up'] ?? false,
                'look_up_after' => self::time($states[$p->uuid]['look_up_after'] ?? null),
                'can_check' => $states[$p->uuid]['check'] ?? false,
                // About until when the customer can pay, as the provider's package assumes it.
                'payable_until' => self::time($states[$p->uuid]['payable_until'] ?? null),
                // An operator's cancel request: who, when and why (the first request).
                'cancel' => ($p->cancel_requested_at ?? null) === null ? null : [
                    'at' => self::time(EventTime::told($p, 'cancel_requested_at')),
                    'by' => (string) $p->cancel_requested_by,
                    'reason' => SecretMask::redact((string) $p->cancel_reason, 500),
                ],
                // Money captured after the payment had failed (review source late_capture): the order may be paid twice.
                'late_capture' => ($p->late_captured_at ?? null) === null ? null : [
                    'at' => self::time(EventTime::told($p, 'late_captured_at')),
                    'failure_outcome' => $p->failure_outcome === null ? null : (string) $p->failure_outcome,
                    'replaced' => $this->replacedAttempt($p),
                    // Open until reviewed; a later late capture clears the review stamp. The decision shown stays the last one.
                    'open' => $p->late_capture_reviewed_at === null,
                    'review' => $p->late_capture_review === null ? null : [
                        'decision' => (string) $p->late_capture_review,
                        'by' => (string) $p->late_capture_reviewed_by,
                        'reason' => SecretMask::redact((string) $p->late_capture_review_reason, 500),
                        'at' => self::time(EventTime::told($p, 'late_capture_reviewed_at')),
                    ],
                ],
                // Why it failed: a code of the provider; `source` create is a refused create(), fact a failure the provider reported.
                'failure' => $p->failure_code === null || $p->status !== 'failed' ? null : [
                    'reason' => (string) $p->failure_code,
                    'source' => $p->failure_fact_id === null || $p->failure_code === PaymentSettlements::NEVER_ARRIVED ? 'create' : 'fact',
                    'at' => self::utc($p->failed_at),
                ],
                'created_at' => self::time(EventTime::told($p, 'created_at')),
                // The time zone of the payment, and whether it was recorded or assumed.
                'zone' => $p->day_zone ?? null,
                'zone_from' => $p->day_zone_from ?? null,
                'updated_at' => self::time($p->updated_at),
                'facts' => ($facts->get($p->id) ?? collect())->map(static fn (object $t) => [
                    'type' => (string) $t->type,
                    'amount_minor' => (int) $t->amount_minor,
                    'currency' => (string) $t->currency,
                    'effect' => (string) $t->effect_code,
                    'occurred_at' => self::utc($t->occurred_at),
                    'event_id' => $t->event_id === null ? null : (string) $t->event_id,
                ])->values()->all(),
                // requested, pending, unknown and confirmed hold their amount; `source` provider: made in the provider's dashboard.
                'refunds' => ($refunds->get($p->id) ?? collect())->map(static fn (object $r) => [
                    'id' => (string) $r->uuid,
                    'status' => (string) $r->status,
                    'amount_minor' => (int) $r->amount_minor,
                    'currency' => (string) $r->currency,
                    'provider_refund_id' => $r->provider_refund_id === null ? null : (string) $r->provider_refund_id,
                    'source' => $r->idempotency_key === null ? 'provider' : 'afina',
                    'error' => $r->error_code === null ? null : (string) $r->error_code,
                    // When afina:finance:recover asks the provider again; null: at its next run, or never for a final refund.
                    'next_check_at' => in_array($r->status, ['confirmed', 'failed'], true) ? null : self::time($r->recover_next_at),
                    'created_at' => self::time(EventTime::told($r, 'created_at')),
                    'zone' => $r->day_zone ?? null,
                    'zone_from' => $r->day_zone_from ?? null,
                    'updated_at' => self::time($r->updated_at),
                ])->values()->all(),
                'references' => $p->order_local_id === '' ? [] : ($references[$p->order_local_type . ':' . $p->order_local_id] ?? []),
            ])->all(),
        ];
    }

    /** Whether a newer attempt of the payment's intent exists (`<intent>:attempt-N` keys, as Finance's PaymentInitiator). */
    private function replacedAttempt(object $p): bool
    {
        $key = (string) $p->create_operation_key;
        $intent = str_contains($key, ':attempt-') ? substr($key, 0, (int) strpos($key, ':attempt-')) : $key;

        return $key !== '' && $this->db()->table('afina_payments')->where('id', '>', $p->id)->where('create_operation_key', 'like', $intent . ':attempt-%')->exists();
    }

    /**
     * Refund requests of customers, the system or packages (Finance), waiting ones oldest first, others newest first:
     * the payment and its order, amount, reason code, requester, the requester's note and evidence, the decision and
     * the refund it became. A waiting request older than `finance.refund_request_old_days` (7) is `old`. Empty
     * without Finance.
     *
     * @param array<string, mixed> $a status, payment, page, limit
     */
    public function refundRequests(array $a): array
    {
        $this->access->require(Permissions::VIEW);

        if (!Schema::hasTable('afina_refund_requests')) {
            throw AdminFailure::refused('aFina Finance has no refund requests on this site.');
        }

        [$page, $limit] = $this->paging($a);
        $status = $this->text($a, 'status', 16);

        if ($status !== '' && !in_array($status, RefundRequestRecord::STATUSES, true)) {
            throw AdminFailure::invalid('status', 'The status is one of ' . implode(', ', RefundRequestRecord::STATUSES) . '.');
        }

        $now = Carbon::now();
        $oldDays = max(1, (int) ($this->app->bound('config') ? $this->app['config']->get(self::REFUND_REQUEST_OLD_DAYS, 7) : 7));
        $query = $this->db()->table('afina_refund_requests as q')->join('afina_payments as p', 'p.id', '=', 'q.payment_id')
            ->when($status !== '', static fn ($q) => $q->where('q.status', $status))
            ->when(($payment = $this->text($a, 'payment', 36)) !== '', static fn ($q) => $q->where('p.uuid', $payment));
        $total = (clone $query)->count();
        $waiting = $this->db()->table('afina_refund_requests')->where('status', RefundRequestRecord::REQUESTED);
        $ageOf = static fn (object $r): ?int => ($created = EventTime::told($r, 'created_at')) === null ? null
            : (int) Carbon::instance($created)->diffInSeconds($now, true);
        $isOld = static fn (?int $age): bool => $age !== null && $age > $oldDays * 86400;

        if (Schema::hasColumns('afina_refund_requests', ['created_ts', 'day_zone'])) {
            $dated = (clone $waiting)->whereNotNull('created_at');
            // As the ages below: in days of 24 hours, also when the clocks change, and the few without seconds in the zone of each request.
            $old = (clone $dated)->where('created_ts', '<', $now->getTimestamp() - $oldDays * 86400)->count()
                + (clone $dated)->whereNull('created_ts')->get(['created_at', 'day_zone'])->filter(static fn (object $r) => $isOld($ageOf($r)))->count();
        } else {
            $old = (clone $waiting)->where('created_at', '<', $now->copy()->subDays($oldDays))->count();
        }

        // Raw SQL gets no table prefix of its own: the grammar names the alias as the query does (evo_q on Evolution).
        [$statusColumn, $idColumn] = [$query->getGrammar()->wrap('q.status'), $query->getGrammar()->wrap('q.id')];
        $rows = $query->orderByRaw("CASE WHEN {$statusColumn} = ? THEN 0 ELSE 1 END", [RefundRequestRecord::REQUESTED])
            ->orderByRaw("CASE WHEN {$statusColumn} = ? THEN {$idColumn} END", [RefundRequestRecord::REQUESTED])->orderByDesc('q.id')
            ->offset(($page - 1) * $limit)->limit($limit)
            ->get(['q.*', 'p.uuid as payment_uuid', 'p.provider', 'p.environment', 'p.commerce_source', 'p.order_local_type', 'p.order_local_id']);
        $refunds = $rows->whereNotNull('refund_uuid')->isEmpty() ? collect() : $this->db()->table('afina_refunds')
            ->whereIn('uuid', $rows->whereNotNull('refund_uuid')->pluck('refund_uuid')->all())->get(['uuid', 'status', 'error_code'])->keyBy('uuid');

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $page * $limit < $total,
            'old_after_days' => $oldDays,
            'waiting' => ['count' => (clone $waiting)->count(), 'old' => $old],
            'refund_requests' => $rows->map(function (object $r) use ($ageOf, $isOld, $refunds) {
                $age = $r->status === RefundRequestRecord::REQUESTED ? $ageOf($r) : null;
                $refund = $r->refund_uuid === null ? null : $refunds->get($r->refund_uuid);
                $evidence = $r->evidence === null ? [] : json_decode((string) $r->evidence, true);

                return [
                    'id' => (string) $r->uuid,
                    'payment_id' => (string) $r->payment_uuid,
                    'provider' => (string) $r->provider,
                    'environment' => (string) $r->environment,
                    'order' => $r->order_local_id === '' ? null : ['source' => (string) $r->commerce_source, 'type' => (string) $r->order_local_type, 'id' => (string) $r->order_local_id],
                    'status' => (string) $r->status,
                    'amount_minor' => (int) $r->amount_minor,
                    'currency' => (string) $r->currency,
                    'full' => (bool) $r->full,
                    'reason_code' => (string) $r->reason_code,
                    'requested_by' => (string) $r->requested_by,
                    'source' => (string) $r->source,
                    'note' => SecretMask::redact((string) $r->note, 500),
                    'evidence' => is_array($evidence) ? SecretMask::tree($evidence, [], 200) : [],
                    'approved_minor' => $r->approved_minor === null ? null : (int) $r->approved_minor,
                    'refund' => $r->refund_uuid === null ? null : ['id' => (string) $r->refund_uuid, 'status' => $refund === null ? null : (string) $refund->status,
                        'error' => $refund?->error_code === null ? null : (string) $refund->error_code],
                    'decided_by' => $r->decided_by === null ? null : (string) $r->decided_by,
                    'decided_at' => self::time(EventTime::told($r, 'decided_at')),
                    'decision_reason' => (string) $r->decision_reason,
                    // A refusal of the refund on the last approval, or why the refund failed.
                    'error' => $r->error_code === null ? null : (string) $r->error_code,
                    'created_at' => self::time(EventTime::told($r, 'created_at')),
                    'age_seconds' => $age,
                    'old' => $isOld($age),
                ];
            })->all(),
        ];
    }

    /**
     * Payment webhook receipts in quarantine (or, with `status` dismissed, closed by an operator), newest first: the
     * provider, environment, connection, event type and id, the quarantine code and times, never the notification.
     * They are replayed or dismissed with `afina:finance-receipts`. Empty without Finance.
     *
     * @param array<string, mixed> $a status (quarantined|dismissed), page, limit
     */
    public function financeReceipts(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $status = $this->text($a, 'status', 16) ?: 'quarantined';

        if (!in_array($status, ['quarantined', 'dismissed'], true)) {
            throw AdminFailure::invalid('status', 'status is quarantined or dismissed.');
        }

        [$page, $limit] = $this->paging($a);
        // By table name: the kernel reads Finance tables but never imports Finance.
        $installed = Schema::hasTable('afina_finance_webhook_receipts') && Schema::hasColumn('afina_finance_webhook_receipts', 'quarantined_at');
        $query = $this->db()->table('afina_finance_webhook_receipts')->where('status', $status);
        $total = $installed ? (clone $query)->count() : 0;
        $rows = $installed ? $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get([
            'id', 'connection_id', 'provider', 'environment', 'event_type', 'provider_event_id', 'status', 'last_error_code', 'attempts', 'replays',
            'received_at', 'quarantined_at', 'updated_at', 'replayed_at', 'replayed_by', 'dismissed_at', 'dismissed_by', 'dismiss_reason',
            ...ReceiptTimes::columns($this->db()->getName()),
        ]) : collect();

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $page * $limit < $total,
            'receipts' => $rows->map(static fn (object $r) => [
                'id' => (int) $r->id,
                'connection_id' => (string) $r->connection_id,
                'provider' => (string) $r->provider,
                'environment' => (string) $r->environment,
                'event_type' => (string) $r->event_type,
                'provider_event_id' => (string) $r->provider_event_id,
                'status' => (string) $r->status,
                'code' => $r->last_error_code === null ? null : (string) $r->last_error_code,
                'attempts' => (int) $r->attempts,
                'replays' => (int) $r->replays,
                'received_at' => self::time(ReceiptTimes::told($r, 'received_at')),
                // Receipts quarantined before the time was kept show their last change.
                'quarantined_at' => self::time(ReceiptTimes::told($r, $r->quarantined_at === null ? 'updated_at' : 'quarantined_at')),
                'replayed' => $r->replayed_at === null ? null : ['at' => self::time(ReceiptTimes::told($r, 'replayed_at')), 'by' => (string) $r->replayed_by],
                'dismissed' => $r->dismissed_at === null ? null : ['at' => self::time(ReceiptTimes::told($r, 'dismissed_at')), 'by' => (string) $r->dismissed_by,
                    'reason' => (string) $r->dismiss_reason],
                // The time zone of the receipt, and whether it was recorded or assumed.
                'zone' => $r->day_zone ?? null,
                'zone_from' => $r->day_zone_from ?? null,
            ])->all(),
        ];
    }

    /** How many payment webhook receipts wait in quarantine; 0 without Finance. */
    public function financeReceiptCount(array $a = []): int
    {
        $this->access->require(Permissions::VIEW);

        return Schema::hasTable('afina_finance_webhook_receipts')
            ? $this->db()->table('afina_finance_webhook_receipts')->where('status', 'quarantined')->count() : 0;
    }

    /**
     * Legal documents packages recorded, newest first: metadata, statuses with their history, what was seen of them
     * later in their service, links and file metadata. The recipient, the buyer's link, the recipient checks, actors and reasons only on
     * the manager pages and only with afina_documents_view; never to agents.
     *
     * @param array<string, mixed> $a order, number, provider, environment, kind, deadline (approaching|overdue), changed (bool), page, limit
     */
    public function documents(array $a): array
    {
        $this->access->require(Permissions::VIEW);

        if (!Schema::hasTable('afina_documents')) {
            throw AdminFailure::refused('aFina has no documents table on this site; run the migrations.');
        }

        [$page, $limit] = $this->paging($a);
        $query = $this->db()->table('afina_documents');

        foreach (['number' => 'number', 'provider' => 'provider', 'environment' => 'environment', 'kind' => 'kind'] as $arg => $column) {
            if (($value = $this->text($a, $arg, 191)) !== '') {
                $query->where($column, $value);
            }
        }

        if (($order = $this->text($a, 'order', 191)) !== '') {
            $query->whereIn('id', $this->db()->table('afina_document_links')->where('type', 'order')->where('target_id', $order)->select('document_id'));
        }

        $watch = DeadlineStore::installed($this->db());

        if (($deadline = $this->text($a, 'deadline', 16)) !== '') {
            if (!in_array($deadline, DeadlineWatcher::FILTERS, true)) {
                throw AdminFailure::invalid('deadline', 'deadline is approaching or overdue.');
            }

            $watch ? $query->whereIn('id', $this->deadlineWatcher()->scope($this->db()->table(DeadlineStore::TABLE), $deadline)->select('document_id'))
                : $query->whereRaw('1 = 0');
        }

        if ($this->flag($a, 'changed')) {
            ObservationStore::installed($this->db()) ? $query->whereIn('id', $this->db()->table(ObservationStore::TABLE)->select('document_id')) : $query->whereRaw('1 = 0');
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get()->all();
        $documents = $this->app->make(DocumentQueries::class)->hydrateMany($rows);
        $uuids = [];

        $buyerLinks = [];

        foreach ($rows as $row) {
            $uuids[(int) $row->id] = (string) $row->uuid;
            $buyerLinks[(string) $row->uuid] = $row->{BuyerLink::COLUMN} ?? null;
        }

        $watched = DeadlineStore::forDocuments($this->db(), $uuids);
        $ids = array_flip($uuids);
        $observed = ObservationStore::forDocuments($this->db(), array_keys($uuids));
        $followers = $this->documentFollowers(array_values($uuids));
        $stored = $this->access->channel === Access::MANAGER ? $this->storedFiles($documents) : [];
        $personal = $this->access->channel === Access::MANAGER && $this->access->can(Permissions::DOCUMENTS);
        // On the manager pages only: agents see no corrections yet.
        $corrections = $this->access->channel === Access::MANAGER ? $this->correctionAdmin()->of($documents, $ids, $personal) : null;
        $emails = $this->access->channel === Access::MANAGER ? $this->buyerMailLog()->ofDocuments(array_values($uuids)) : null;
        $queries = $this->app->make(DocumentQueries::class);
        $connections = [];

        if ($this->access->channel === Access::MANAGER && array_filter($documents, static fn (LegalDocument $d) => (string) $d->connectionId !== '') !== []) {
            foreach ($this->connectionRepository()->list() as $connection) {
                $connections[$connection->id()] = $connection;
            }
        }

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $page * $limit < $total,
            'can_download' => $this->access->can(Permissions::DOCUMENTS),
            'deadlines' => $this->deadlineCounts(),
            'documents' => array_map(fn (LegalDocument $d) => [
                // Where each deadline stands; the declared ones when the watch table is missing.
                'deadlines' => $watch ? array_map(static fn (WatchedDeadline $w) => $w->toArray($personal), $watched[$ids[$d->id]] ?? [])
                    : array_map(static fn (DocumentDeadline $x) => $x->toArray(), $d->deadlines),
                'files' => array_map(static fn (DocumentFile $f) => $f->toArray() + (isset($stored[$f->id]) ? ['stored' => $stored[$f->id]] : []), $d->files),
            ] + $d->toArray($personal) + ($personal && ($buyerLink = BuyerLink::opened($d->id, $buyerLinks[$d->id])) !== null ? ['buyer_link' => $buyerLink] : []) + $this->links($connections[$d->connectionId] ?? null, $d) + [
                'observations' => array_map(static fn (RecordedObservation $o) => $o->toArray($personal), $observed[$ids[$d->id]] ?? []),
                'followed_by' => $followers[$d->id] ?? [],
            ] + ($corrections === null ? [] : ['corrections' => $corrections[$d->id] ?? null]) + ($emails === null ? [] : ['emails' => $emails[$d->id] ?? []]) + [
                'history' => array_map(static fn (StatusReport $r) => [
                    'dimension' => $r->dimension,
                    'status' => $r->status,
                    'previous_status' => $r->previousStatus,
                    'at' => $r->at,
                    'source' => $r->source,
                    'evidence' => $r->evidence,
                    'applied' => $r->applied,
                ] + ($personal ? ['actor' => $r->actor, 'reason' => $r->reason] : []), $queries->history($d->id)),
            ], $documents),
        ];
    }

    /**
     * The recorded documents that link these as the ones they correct, cancel, replace or settle.
     *
     * @param list<string> $ids
     * @return array<string, list<array{id: string, relation: string, kind: string, number: ?string, lifecycle: ?string}>> by document id
     */
    private function documentFollowers(array $ids): array
    {
        $out = [];
        $rows = $this->db()->table('afina_document_links as l')->join('afina_documents as d', 'd.id', '=', 'l.document_id')->where('l.type', DocumentLink::DOCUMENT)
            ->whereIn('l.target_id', $ids)->orderBy('l.id')->get(['l.target_id', 'l.relation', 'd.uuid', 'd.kind', 'd.number', 'd.lifecycle']);

        foreach ($rows as $row) {
            $out[(string) $row->target_id][] = ['id' => (string) $row->uuid, 'relation' => (string) $row->relation, 'kind' => (string) $row->kind,
                'number' => $row->number, 'lifecycle' => $row->lifecycle];
        }

        return $out;
    }

    /**
     * Whether the bytes of each file are on aFina's disk, by file id; the hash is checked only when a file is read.
     *
     * @param list<LegalDocument> $documents
     * @return array<string, string> present, missing, or unknown when the disk does not answer
     */
    private function storedFiles(array $documents): array
    {
        $files = $this->app->make(DocumentFiles::class);
        $until = microtime(true) + self::STORED_FILES_SECONDS;
        $out = [];

        foreach ($documents as $document) {
            foreach ($document->files as $file) {
                if (!$file->available()) {
                    continue;
                }

                try {
                    $out[(string) $file->id] = microtime(true) > $until ? 'unknown' : ($files->exists($file) ? 'present' : 'missing');
                } catch (\Throwable) {
                    $out[(string) $file->id] = 'unknown';
                }
            }
        }

        return $out;
    }

    /**
     * A stored file of a document, checked against its hash, for the manager's download. Needs
     * afina_documents_view, and afina_manage too once an erasure restricted the document.
     *
     * @param array<string, mixed> $a document, file (ids)
     * @return array{file: DocumentFile, document: LegalDocument, stream: resource}
     */
    public function documentFile(array $a): array
    {
        $this->access->require(Permissions::DOCUMENTS);
        $documentId = $this->required($a, 'document', 36);
        $fileId = $this->required($a, 'file', 36);
        $document = Schema::hasTable('afina_documents') ? $this->app->make(DocumentQueries::class)->find($documentId) : null;
        $file = $document?->file($fileId);

        if ($file === null) {
            throw AdminFailure::notFound('No such document file.');
        }

        if ($document->restrictedAt !== null) {
            $this->access->require(Permissions::MANAGE);
        }

        try {
            $stream = $this->app->make(DocumentFiles::class)->read($file);
        } catch (DocumentFileException $e) {
            throw AdminFailure::refused($e->getMessage());
        }

        return ['file' => $file, 'document' => $document, 'stream' => $stream];
    }

    /**
     * How many documents have a deadline approaching and how many one overdue, by the clock (as the
     * `deadline` filter of documents()); zeros before the migrations ran.
     *
     * @return array{approaching: int, overdue: int}
     */
    public function documentDeadlineCounts(array $a = []): array
    {
        $this->access->require(Permissions::VIEW);

        return $this->deadlineCounts();
    }

    /** @return array{approaching: int, overdue: int} */
    private function deadlineCounts(): array
    {
        $counts = ['approaching' => 0, 'overdue' => 0];

        if (!Schema::hasTable('afina_documents') || !DeadlineStore::installed($this->db())) {
            return $counts;
        }

        foreach (DeadlineWatcher::FILTERS as $filter) {
            $counts[$filter] = $this->deadlineWatcher()->scope($this->db()->table(DeadlineStore::TABLE), $filter)->distinct()->count('document_id');
        }

        return $counts;
    }

    private function deadlineWatcher(): DeadlineWatcher
    {
        return $this->app->bound(DeadlineWatcher::class) ? $this->app->make(DeadlineWatcher::class)
            : DeadlineWatcher::fromSettings((array) $this->app['config']->get('cms.settings.' . aFinaServiceProvider::NAME . '.documents', []));
    }

    /**
     * What external services hold for the orders of these payments (an ERP order id, for
     * example): live bindings, identity columns only, never the binding's metadata.
     *
     * @param list<object> $payments
     * @return array<string, list<array<string, string>>> by `type:id` of the order
     */
    private function orderReferences(array $payments): array
    {
        $orders = [];

        foreach ($payments as $p) {
            if ((string) $p->order_local_id !== '') {
                $orders[(string) $p->order_local_type][] = (string) $p->order_local_id;
            }
        }

        $out = [];

        foreach ($orders as $type => $ids) {
            foreach ($this->db()->table('afina_external_refs')->where('detached_key', '')->where('local_type', $type)->whereIn('local_id', array_values(array_unique($ids)))
                ->orderBy('provider')->orderBy('entity_type')->limit(200)
                ->get(['provider', 'connection_id', 'environment', 'entity_type', 'local_type', 'local_id', 'external_id', 'role']) as $r) {
                $out[$r->local_type . ':' . $r->local_id][] = [
                    'provider' => (string) $r->provider,
                    'connection_id' => (string) $r->connection_id,
                    'environment' => (string) $r->environment,
                    'entity_type' => (string) $r->entity_type,
                    'external_id' => (string) $r->external_id,
                    'role' => (string) $r->role,
                ];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $a */
    public function operations(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $handlers = $this->handlers();

        return ['operations' => array_map(fn (OperationDescriptor $d) => [
            'connector' => $d->connector,
            'operation' => $d->operation,
            'scope' => $d->scope,
            'class' => $d->class,
            'schema_version' => $d->schemaVersion,
            'permission' => self::permissionFor($d),
            'runnable' => self::permissionFor($d) !== null && $handlers->has($d->connector, $d->operation),
            'allowed_for_you' => self::permissionFor($d) !== null && $this->access->can((string) self::permissionFor($d)),
        ], $this->app->make(OperationRegistry::class)->all())];
    }

    /** @param array<string, mixed> $a */
    public function paymentMethods(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $this->requireSCommerce();

        $catalog = $this->app->make(PaymentMethodCatalog::class);

        return ['payment_methods' => $catalog->methods($this->app->make(CheckoutPayments::class)), 'offers' => $catalog->offers()];
    }

    /**
     * The current or last backfill of existing sCommerce orders, with the status codes of the
     * orders it can reach.
     *
     * @param array<string, mixed> $a
     */
    public function scommerceBackfillStatus(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $backfill = $this->backfill();

        return ['backfill' => $backfill->status(), 'statuses' => $backfill->statuses()];
    }

    // ---------------------------------------------------------------- writes

    /** @param array<string, mixed> $a */
    public function consumerPause(array $a): array
    {
        [$consumer, $reason] = $this->consumerWrite($a);

        if ($this->lane($a, DeliveryLane::HISTORY) === DeliveryLane::LIVE) {
            throw AdminFailure::refused('Live deliveries pause by themselves while the service is down and resume once a probe gets any other answer; an operator pause applies to the history lane only (lane=history).');
        }

        $this->deliveryAction(fn (DeliveryOperations $ops) => $ops->pauseHistory($consumer, $this->access->actorId(), $reason));

        return ['consumer' => $consumer, 'lane' => DeliveryLane::HISTORY, 'paused' => true];
    }

    /** @param array<string, mixed> $a */
    public function consumerResume(array $a): array
    {
        [$consumer, $reason] = $this->consumerWrite($a);
        $lane = $this->lane($a, DeliveryLane::LIVE);

        $this->deliveryAction(fn (DeliveryOperations $ops) => $lane === DeliveryLane::HISTORY
            ? $ops->resumeHistory($consumer, $this->access->actorId(), $reason)
            : $ops->resume($consumer, $this->access->actorId(), $reason));

        return ['consumer' => $consumer, 'lane' => $lane, 'paused' => false];
    }

    /** @param array<string, mixed> $a */
    public function redeliver(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $id = $this->uuid($a, 'delivery');
        $reason = $this->reason($a);

        $this->deliveryAction(fn (DeliveryOperations $ops) => $ops->redeliver($id, $this->access->actorId(), $reason));

        return ['delivery' => $id, 'status' => DeliveryStatus::QUEUED];
    }

    /** @param array<string, mixed> $a */
    public function ignore(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::MANAGE);
        $id = $this->uuid($a, 'delivery');
        $reason = $this->reason($a);
        $this->confirmed($a);

        $this->deliveryAction(fn (DeliveryOperations $ops) => $ops->ignore($id, $this->access->actorId(), $reason));

        return ['delivery' => $id, 'status' => DeliveryStatus::IGNORED];
    }

    /**
     * Sets a document deadline aside: it leaves the watch and the overdue count, with the reason and the
     * manager (`manager:<id>`) on the deadline. Idempotent; a fulfilled deadline is refused.
     *
     * @param array<string, mixed> $a document (id), kind, reason
     */
    public function documentDeadlineWaive(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $document = strtolower($this->required($a, 'document', 36));
        $kind = $this->required($a, 'kind', 32);
        $reason = $this->reason($a);

        if (preg_match(self::UUID, $document) !== 1) {
            throw AdminFailure::invalid('document', 'document is a document id (uuid) from afina.document.list.');
        }

        if (!Schema::hasTable('afina_documents') || !DeadlineStore::installed($this->db())) {
            throw AdminFailure::refused('aFina has no document deadlines table on this site; run the migrations.');
        }

        $known = array_filter($this->app->make(DocumentQueries::class)->deadlines($document), static fn (WatchedDeadline $w) => $w->deadline->kind === $kind);

        if ($known === []) {
            throw AdminFailure::notFound("No {$kind} deadline on document {$document}.");
        }

        try {
            $waived = $this->app->make(DocumentRegistry::class)->waive($document, $kind, $reason, $this->access->actorId());
        } catch (DocumentException $e) {
            throw AdminFailure::refused($e->getMessage()); // closed already
        }

        return ['document' => $document, 'deadline' => $waived->toArray(true)];
    }

    /**
     * Closes an open review as done (the cause was dealt with). The source records the manager and the reason.
     *
     * @param array<string, mixed> $a source, id, reason, confirm
     */
    public function reviewResolve(array $a): array
    {
        return $this->reviewClose($a, 'resolved');
    }

    /**
     * Closes an open review without acting on it (judged harmless). The source records the manager and the reason.
     *
     * @param array<string, mixed> $a source, id, reason, confirm
     */
    public function reviewDismiss(array $a): array
    {
        return $this->reviewClose($a, 'dismissed');
    }

    /** @param array<string, mixed> $a */
    private function reviewClose(array $a, string $status): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::MANAGE);
        $key = $this->required($a, 'source', 64);
        $this->required($a, 'id', ReviewItem::MAX_ID_BYTES);
        $id = (string) $a['id']; // as listed: a source id is never trimmed
        $reason = $this->reason($a);
        $this->confirmed($a);
        $source = $this->reviewSources()->get($key) ?? throw AdminFailure::notFound('No review source "' . SecretMask::redact($key, 64) . '".');

        try {
            // the source's own record decides, never the form: an actions_only review is refused before the source is called
            $item = $source instanceof ResolvesWithAction ? $this->openReview($source, $id) : null;

            if ($item?->closableBy === ReviewItem::CLOSABLE_ACTIONS_ONLY) {
                throw AdminFailure::refused('This review closes only through one of its actions: ' . implode(', ', array_map(static fn ($x) => $x->key, $item->actions)) . '.');
            }

            $status === 'resolved' ? $source->resolve($id, $this->access->actorId(), $reason) : $source->dismiss($id, $this->access->actorId(), $reason);
        } catch (ReviewException $e) {
            throw AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300));
        }

        $this->logger()->info('aFina review closed.', ['source' => $key, 'id' => $id, 'status' => $status, 'actor' => $this->access->actorId()]);

        return ['source' => $key, 'id' => $id, 'status' => $status];
    }

    /**
     * Closes an open review through one of its actions (Review\ResolvesWithAction), such as "duplicate" or
     * "both refunds are real". The action must be one the source lists for this review now.
     *
     * The manager asks for a reason and, per `reviews.confirm_all_actions`, a confirmation of every action or only of the
     * ones the source flagged. An agent ($agent) may omit the reason and always passes confirm=true, and never runs an
     * action that is for people only. An action with a preview runs only with the token reviewPreview() gave for the same
     * inputs, while the preview still reads the same.
     *
     * @param array<string, mixed> $a source, id, action, inputs (by key, for an action that declares fields), preview_token, reason, confirm
     * @return array{source: string, id: string, status: string, action: string, notice?: array{level: string, text: string, link?: array{label: string, url: string}}}
     */
    public function reviewAct(array $a, bool $agent = false): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::MANAGE);
        $key = $this->required($a, 'source', 64);
        $this->required($a, 'id', ReviewItem::MAX_ID_BYTES);
        $id = (string) $a['id'];
        $action = $this->required($a, 'action', ReviewAction::MAX_KEY_BYTES);
        $reason = $agent ? $this->text($a, 'reason', 500) : $this->reason($a);

        if ($agent) {
            $this->confirmed($a); // an agent always confirms explicitly
        }

        $source = $this->actingSource($key);

        try {
            [, $chosen] = $this->offeredAction($source, $id, $action);

            if ($chosen->peopleOnly && ($agent || $this->access->channel === Access::MCP)) {
                throw AdminFailure::refused('Only a person may take the decision "' . $action . '": the owner takes it in the Reviews tab of the manager.'
                    . ($chosen->preview ? ' You may preview it with preview=true.' : '') . ($source instanceof TakesProposals ? ' You may propose it with afina.review.propose.' : ''), 403);
            }

            if (!$agent && ($this->confirmAllReviewActions() || $chosen->needsConfirm)) {
                $this->confirmed($a);
            }

            $inputs = self::actionInputs($chosen, $a['inputs'] ?? []);

            $preview = $chosen->preview ? $this->previewOf($source, $id, $chosen, $inputs) : null;
            $notice = null;

            if ($preview !== null) {
                $token = $this->text($a, 'preview_token', 64);

                if ($token === '') {
                    throw AdminFailure::invalid('preview_token', 'The action "' . $action . '" runs only after its preview: preview it with the same inputs and pass the token.');
                }

                if (!hash_equals($preview->token($key, $id, $chosen, $inputs), $token)) {
                    throw AdminFailure::conflict('The preview was made for other values, or what it shows has changed: preview the action again.');
                }
            }

            if ($source instanceof ResolvesWithNotice) {
                $notice = $source->resolveWithNotice(new ReviewDecision($id, $action, $this->access->actorId(), $reason, $inputs, $preview))?->toArray();
            } elseif ($chosen->inputs === []) {
                $source->resolveWith($id, $action, $this->access->actorId(), $reason);
            } elseif ($source instanceof ResolvesWithActionInputs) {
                $source->resolveWithInputs($id, $action, $this->access->actorId(), $reason, $inputs);
            } else {
                throw AdminFailure::invalid('action', 'The review source "' . $key . '" cannot take the fields of this action.');
            }
        } catch (ReviewException $e) {
            throw AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300));
        }

        // only the field keys are logged, never their values
        $this->logger()->info('aFina review closed.', ['source' => $key, 'id' => $id, 'status' => 'action', 'action' => $action, 'inputs' => array_keys($inputs), 'actor' => $this->access->actorId()]);

        if ($notice !== null && $agent) {
            $notice['text'] = $this->translated($notice['text'], [], $notice['text']);
            isset($notice['link']) && $notice['link']['label'] = $this->translated($notice['link']['label'], [], $notice['link']['label']);
        }

        return ['source' => $key, 'id' => $id, 'status' => 'action', 'action' => $action] + ($notice === null ? [] : ['notice' => $notice]);
    }

    /**
     * Keeps a proposal of an action with its open review, for the person who decides ({@see TakesProposals}). Nothing is
     * decided, so it needs no confirmation; the reason is the proposer's own and required.
     *
     * @param array<string, mixed> $a source, id, action, reason
     * @return array{source: string, id: string, status: string, action: string}
     */
    public function reviewPropose(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $key = $this->required($a, 'source', 64);
        $this->required($a, 'id', ReviewItem::MAX_ID_BYTES);
        $id = (string) $a['id'];
        $action = $this->required($a, 'action', ReviewAction::MAX_KEY_BYTES);
        $reason = $this->required($a, 'reason', TakesProposals::MAX_REASON);
        $source = $this->actingSource($key);

        if (!$source instanceof TakesProposals) {
            throw AdminFailure::invalid('source', 'The review source "' . $key . '" takes no proposals.');
        }

        try {
            $this->offeredAction($source, $id, $action);
            $source->propose($id, $action, $this->access->actorId(), $reason);
        } catch (ReviewException $e) {
            throw AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300));
        }

        $this->logger()->info('aFina review proposal kept.', ['source' => $key, 'id' => $id, 'action' => $action, 'actor' => $this->access->actorId()]);

        return ['source' => $key, 'id' => $id, 'status' => 'proposed', 'action' => $action];
    }

    /**
     * What an action of an open review would do with these inputs (Review\PreviewsReviewAction), and the token that lets
     * reviewAct() run exactly this. Changes nothing, so it asks for no reason and no confirmation.
     *
     * @param array<string, mixed> $a source, id, action, inputs
     * @return array{source: string, id: string, status: string, action: string, preview: array<string, mixed>, preview_token: string, item: array<string, mixed>, inputs: array<string, string|bool>}
     */
    public function reviewPreview(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $key = $this->required($a, 'source', 64);
        $this->required($a, 'id', ReviewItem::MAX_ID_BYTES);
        $id = (string) $a['id'];
        $action = $this->required($a, 'action', ReviewAction::MAX_KEY_BYTES);
        $source = $this->actingSource($key);

        try {
            [$item, $chosen] = $this->offeredAction($source, $id, $action);

            if (!$chosen->preview) {
                throw AdminFailure::invalid('action', 'The action "' . $action . '" has no preview.');
            }

            $inputs = self::actionInputs($chosen, $a['inputs'] ?? []);
            $preview = $this->previewOf($source, $id, $chosen, $inputs);
        } catch (ReviewException $e) {
            throw AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300));
        }

        return ['source' => $key, 'id' => $id, 'status' => 'preview', 'action' => $action, 'preview' => $preview->toArray(),
            'preview_token' => $preview->token($key, $id, $chosen, $inputs), 'item' => $this->reviewRow($source, $item), 'inputs' => $inputs];
    }

    /** The preview for an agent: its labels as text, without the review, which it has already. */
    public function reviewPreviewForAgent(array $a): array
    {
        $shown = $this->reviewPreview($a);
        $action = array_column($shown['item']['actions'], null, 'key')[$shown['action']];
        $shown['preview']['text'] = $this->translated($shown['preview']['text'], [], $shown['preview']['text']);

        if (isset($shown['preview']['table'])) {
            $shown['preview']['table'] = $this->tableForAgent($shown['preview']['table']);
        }

        return array_diff_key($shown, ['item' => true, 'inputs' => true]) + (isset($action['people_only']) ? ['people_only' => true] : []);
    }

    private function actingSource(string $key): ResolvesWithAction
    {
        $source = $this->reviewSources()->get($key) ?? throw AdminFailure::notFound('No review source "' . SecretMask::redact($key, 64) . '".');

        return $source instanceof ResolvesWithAction ? $source
            : throw AdminFailure::invalid('action', 'The review source "' . $key . '" has no review actions; resolve or dismiss the review.');
    }

    /**
     * The action as the open review offers it now, once the manager has its permission.
     *
     * @return array{0: ReviewItem, 1: ReviewAction}
     */
    private function offeredAction(ResolvesWithAction $source, string $id, string $action): array
    {
        $item = $this->openReview($source, $id);
        $chosen = $item->action($action) ?? throw AdminFailure::invalid('action', 'Unknown action "' . SecretMask::redact($action, 64) . '" for this review; it offers: '
            . (implode(', ', array_map(static fn ($x) => $x->key, $item->actions)) ?: 'none') . '.');

        if ($chosen->permission !== null) {
            $this->access->require($chosen->permission);
        }

        return [$item, $chosen];
    }

    /** @param array<string, string|bool> $inputs */
    private function previewOf(ResolvesWithAction $source, string $id, ReviewAction $action, array $inputs): ReviewPreview
    {
        if (!$source instanceof PreviewsReviewAction || ($action->inputs !== [] && !self::takesInputs($source))) {
            throw AdminFailure::invalid('action', 'The review source "' . $source->key() . '" cannot preview this action.');
        }

        try {
            return $source->previewAction($id, $action->key, $this->access->actorId(), $inputs);
        } catch (ReviewException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger()->warning('aFina review source failed.', ['source' => $source->key(), 'error' => $e::class]);

            throw AdminFailure::refused('The preview could not be made; the package reports the cause in the log.');
        }
    }

    /**
     * Checks the submitted fields against the ones the action declares; only declared, non-empty values come back.
     *
     * @return array<string, string|bool>
     * @throws AdminFailure
     */
    private static function actionInputs(ReviewAction $action, mixed $given): array
    {
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw AdminFailure::invalid('inputs', 'inputs is an object of field values by key.');
        }

        foreach (array_keys($given) as $name) {
            if ($action->input((string) $name) === null) {
                throw AdminFailure::invalid('inputs.' . SecretMask::redact((string) $name, 64), 'The action "' . $action->key . '" has no field "' . SecretMask::redact((string) $name, 64) . '"; it takes: ' . (implode(', ', array_map(static fn ($i) => $i->key, $action->inputs)) ?: 'none') . '.');
            }
        }

        $out = [];

        foreach ($action->inputs as $input) {
            $value = $given[$input->key] ?? null;

            if ($value === null || (is_string($value) && trim($value) === '')) {
                if ($input->required) {
                    throw AdminFailure::invalid('inputs.' . $input->key, $input->key . ' is required.');
                }

                continue;
            }

            try {
                $out[$input->key] = $input->validate($value);
            } catch (\InvalidArgumentException $e) {
                throw AdminFailure::invalid('inputs.' . $input->key, $e->getMessage());
            }
        }

        return $out;
    }

    /** By value alone: the keys are fields of a package, and one such as `tax_authority` is no credential. */
    private static function redactLeaves(array $values, int $limit): array
    {
        array_walk_recursive($values, static function (mixed &$value) use ($limit): void {
            $value = is_string($value) ? SecretMask::redact($value, $limit) : $value;
        });

        return $values;
    }

    /** @throws AdminFailure when the source no longer has this review open */
    private function openReview(ResolvesWithAction $source, string $id): ReviewItem
    {
        return $source->find($id) ?? throw AdminFailure::conflict('Review ' . SecretMask::redact($id, 64) . ' is not open any more, or it changed since it was shown: open it again.');
    }

    /**
     * Runs one waiting (queued, retry, parked) delivery at the next claim; a dead one is queued again, and
     * with $reopenIgnored an ignored one too. Idempotent: `changed` is false when it was due already.
     *
     * @param array<string, mixed> $a
     */
    public function deliveryRetryNow(array $a, bool $reopenIgnored = false): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $id = $this->uuid($a, 'delivery');
        $reason = $this->reason($a);
        $changed = false;

        $this->deliveryAction(function (DeliveryOperations $ops) use ($id, $reason, $reopenIgnored, &$changed) {
            $changed = $ops->retryNow($id, $this->access->actorId(), $reason, $reopenIgnored);
        });

        return ['delivery' => $id, 'changed' => $changed, 'status' => (string) $this->db()->table('afina_deliveries')->where('id', $id)->value('status')];
    }

    /**
     * Retries every dead, retrying or parked delivery whose error or park code is `code`, optionally
     * of one consumer, the consumers of one environment registered here, and one subject.
     *
     * @param array<string, mixed> $a
     */
    public function deliveriesRetry(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $code = strtoupper($this->required($a, 'code', 64));

        if (preg_match('/^[A-Z][A-Z0-9_]{1,63}$/D', $code) !== 1) {
            throw AdminFailure::invalid('code', 'An error code is letters, digits and underscores, such as UNMAPPED_PRODUCT.');
        }

        $consumer = $this->text($a, 'consumer', 128);
        $environment = $this->text($a, 'environment', 32);
        $subject = $this->wakeSubject($a, false);
        $reason = $this->reason($a);
        $consumers = $environment === ''
            ? ($consumer === '' ? null : [$consumer])
            : DeliveryOperations::consumersIn($this->app->make(SubscriptionRegistry::class), $environment, $consumer === '' ? null : $consumer);
        $count = 0;

        $this->deliveryAction(function (DeliveryOperations $ops) use ($code, $reason, $consumers, $subject, &$count) {
            $count = $ops->retryCode($code, $this->access->actorId(), $reason, $consumers, $subject);
        });

        return ['code' => $code, 'consumers' => $consumers, 'subject' => $subject?->key(), 'retried' => $count];
    }

    /**
     * Makes the deliveries of a subject due now: parked ones waiting on it and waiting ones of its events.
     *
     * @param array<string, mixed> $a
     */
    public function deliveriesWake(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $subject = $this->wakeSubject($a, true);
        $consumer = $this->text($a, 'consumer', 128);
        $reason = $this->reason($a);
        $count = 0;

        $this->deliveryAction(function (DeliveryOperations $ops) use ($subject, $consumer, $reason, &$count) {
            $count = $ops->wake($subject, $this->access->actorId(), $reason, $consumer === '' ? null : $consumer);
        });

        return ['subject' => $subject->key(), 'consumer' => $consumer === '' ? null : $consumer, 'woken' => $count];
    }

    /**
     * Makes one consumer's parked deliveries due now (DeliveryOperations::wakeParked()), optionally
     * only those of events of one connection or of none; a batch per call, idempotent, audited.
     *
     * @param array<string, mixed> $a
     */
    public function deliveriesWakeParked(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $consumer = $this->required($a, 'consumer', 128);
        $connection = $this->text($a, 'connection', 64);
        $reason = $this->reason($a);

        if ($connection !== '') {
            $connection = $this->connection($connection)->id();
        }

        $count = 0;

        $this->deliveryAction(function (DeliveryOperations $ops) use ($consumer, $connection, $reason, &$count) {
            $count = $ops->wakeParked($consumer, $connection === '' ? null : $connection, $reason, $this->access->actorId());
        });

        return ['consumer' => $consumer, 'connection' => $connection === '' ? null : $connection, 'woken' => $count,
            'more' => $count === DeliveryOperations::WAKE_PARKED_BATCH];
    }

    /**
     * The agent tool's wake: by `subject` (deliveriesWake()), or every parked delivery of a `consumer`
     * (deliveriesWakeParked()). The answer has the fields of the one that ran.
     *
     * @param array<string, mixed> $a
     */
    public function deliveryWake(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);

        if ($this->wakeSubject($a, false) === null) {
            if ($this->text($a, 'consumer', 128) === '') {
                throw AdminFailure::invalid('subject', 'Pass subject (source:entity_type:entity_id, such as scommerce:order:42), or consumer to wake all its parked deliveries.');
            }

            return $this->deliveriesWakeParked($a);
        }

        if ($this->text($a, 'connection', 64) !== '') {
            throw AdminFailure::invalid('connection', 'connection narrows a wake by consumer only; leave it out when subject is given.');
        }

        return $this->deliveriesWake($a);
    }

    /** @param array<string, mixed> $a */
    public function mappingSave(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $connection = $this->connection($this->required($a, 'connection', 64));
        $domain = $this->required($a, 'domain', 64);
        $key = $this->required($a, 'key', 191);
        $source = $this->text($a, 'source', 64);
        $reason = $this->reason($a);
        $this->peopleDecide($connection, $domain);
        $this->requireKnownSource($source);

        if (!array_key_exists('value', $a) || $a['value'] === null || $a['value'] === '' || $a['value'] === []) {
            throw AdminFailure::invalid('value', 'A mapping value is required; to see what the key maps to now, use afina.mapping.list.');
        }

        $value = $a['value'];

        if ($this->flag($a, 'json') && is_string($value)) {
            try {
                $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw AdminFailure::invalid('value', 'With json=true the value is valid JSON text.');
            }
        }

        if (strlen((string) json_encode($value)) > 4096) {
            throw AdminFailure::invalid('value', 'A mapping value is at most 4 KiB of JSON.');
        }

        $repository = $this->app->make(MappingRepository::class);
        $current = $repository->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));
        $expected = Input::revision($a, 'expected_revision');

        if ($current !== null && !$current->tombstone && $expected === null) {
            throw AdminFailure::conflict("The mapping {$domain}:{$key} exists (revision {$current->revision}); call again with expected_revision to replace it.",
                ['current_revision' => $current->revision]);
        }

        $check = $this->checkMapping($connection, $domain, $key, $value);

        if ($check->normalized) {
            $value = $check->value;

            if (strlen((string) json_encode($value)) > 4096) {
                throw AdminFailure::invalid('value', 'A mapping value is at most 4 KiB of JSON.');
            }
        }

        $before = $this->deadOn($connection, $domain, $key);

        try {
            $saved = $repository->put(new MappingChange($domain, $key, $value, $connection->id(), $connection->environment(), $source,
                $current === null ? null : ($expected ?? $current->revision), metadata: ['saved_by' => $this->access->actorId(), 'reason' => SecretMask::redact($reason, 200)]));
        } catch (MappingException $e) {
            throw $e->reason === MappingException::REVISION
                ? AdminFailure::conflict($e->getMessage(), ['current_revision' => $current?->revision])
                : AdminFailure::refused($e->getMessage());
        } catch (\Throwable $e) {
            $now = $repository->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));

            // Listeners run after the commit: the mapping may be saved although one of them failed.
            if ($now !== null && $now->revision !== ($current?->revision ?? 0)) {
                throw new AdminFailure('afina.requeue_failed', "The mapping {$domain}:{$key} was saved (revision {$now->revision}), but requeueing its deliveries failed ("
                    . (new \ReflectionClass($e))->getShortName() . '); check afina.delivery.list and retry by hand (afina.delivery.retry).', 500);
            }

            throw $e;
        }

        $after = $this->deadOn($connection, $domain, $key);

        return [
            'mapping' => ['domain' => $saved->domain, 'key' => $saved->sourceKey, 'source' => $saved->source, 'revision' => $saved->revision]
                + ($check->normalized ? ['normalized' => true] : []),
            // Connectors requeue their dead deliveries on the saved key themselves (MappingRepository::onSaved).
            'requeued' => max(0, $before - $after),
            'still_dead' => $after,
        ];
    }

    /** Refuses an agent a mapping that is an accounting decision ({@see DecisionDomains}). */
    private function peopleDecide(Connection $connection, string $domain): void
    {
        if ($this->access->channel === Access::MCP && (new DecisionDomains($this->app))->has($connection->id(), $domain)) {
            throw AdminFailure::refused(DecisionDomains::refusal($domain), 403);
        }
    }

    /**
     * The connector's check of a mapping value ({@see MappingValueValidator}); valid when the
     * connection's connector has none. An invalid value or a failed check saves nothing.
     */
    private function checkMapping(Connection $connection, string $domain, string $key, mixed $value): MappingCheck
    {
        $registry = $this->app->make(ConnectorRegistry::class);
        $class = $registry->has($connection->provider()) ? $registry->get($connection->provider())->connectorClass : null;

        if ($class === null || !is_subclass_of($class, MappingValueValidator::class)) {
            return MappingCheck::valid();
        }

        try {
            $check = $this->app->make($class)->validateMapping($connection, $domain, $key, $value);
        } catch (AdminFailure $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Only the reason reaches the answer; the connector's text may carry service details.
            $reason = $e instanceof MappingCheckFailed ? $e->reason : MappingCheckFailed::UNAVAILABLE;
            $this->logger()->warning('aFina: a connector could not check a mapping value.', ['connector' => $connection->provider(), 'domain' => $domain,
                'reason' => $reason, 'error' => $e::class]);
            [$textKey, $text, $status] = match ($reason) {
                MappingCheckFailed::PERMISSION_DENIED => ['mapping_unchecked_permission_denied', 'The connected service refused to check this value: its API user lacks a right'
                    . ' or its key is rejected. Nothing was saved. Fix the access in the service, then save again.', 502],
                MappingCheckFailed::FAILED => ['mapping_unchecked_failed', 'The connected service could not check this value, so it was not saved.', 502],
                default => ['mapping_unchecked', 'The connected service could not check this value, so it was not saved. Try again when the service answers.', 503],
            };

            throw new AdminFailure('afina.mapping_unchecked', $this->translated('aFina::global.' . $textKey, [], $text), $status, ['reason' => $reason]);
        }

        if (!$check->ok) {
            $message = $this->translated($check->messageKey, $check->replace, $check->message);

            throw new AdminFailure('afina.mapping_invalid', $message, 422,
                ['errors' => ['value' => [$message]]] + ($check->suggestion === null ? [] : ['suggested_value' => $check->suggestion]));
        }

        return $check;
    }

    /** A translation key (any namespace) with placeholders, in the current locale, else English, else $fallback. */
    private function translated(string $key, array $replace, string $fallback): string
    {
        try {
            $translator = $key !== '' && $this->app->bound('translator') ? $this->app->make('translator') : null;

            foreach ($translator === null ? [] : array_unique([$translator->getLocale(), 'en']) as $locale) {
                if ($translator->has($key, $locale, false)) {
                    return SecretMask::redact((string) $translator->get($key, $replace, $locale, false), 500);
                }
            }
        } catch (\Throwable) {
            // The plain text below still explains the refusal.
        }

        $pairs = [];

        foreach ($replace as $name => $text) {
            $pairs[':' . $name] = (string) $text;
        }

        return SecretMask::redact(strtr($fallback, $pairs), 500);
    }

    /** @param array<string, mixed> $a */
    public function mappingDelete(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::MANAGE);
        $connection = $this->connection($this->required($a, 'connection', 64));
        $domain = $this->required($a, 'domain', 64);
        $key = $this->required($a, 'key', 191);
        $source = $this->text($a, 'source', 64);
        $reason = $this->reason($a);
        $this->peopleDecide($connection, $domain);

        $expected = Input::revision($a, 'expected_revision');

        if ($expected === null) {
            throw AdminFailure::invalid('expected_revision', 'expected_revision is required: the current revision from afina.mapping.list.');
        }

        $this->confirmed($a);
        $repository = $this->app->make(MappingRepository::class);

        try {
            $deleted = $repository->delete($connection->id(), $connection->environment(), $domain, $key, $expected,
                $this->access->actorId(), $reason, $source);
        } catch (MappingException $e) {
            $current = $repository->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));

            throw match (true) {
                $e->reason === MappingException::MISSING => AdminFailure::notFound("No mapping {$domain}:{$key} to delete; see afina.mapping.list."),
                $e->reason === MappingException::REVISION => AdminFailure::conflict($e->getMessage(), ['current_revision' => $current?->revision]),
                default => AdminFailure::refused($e->getMessage()),
            };
        } catch (\Throwable $e) {
            $now = $repository->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));

            // Listeners run after the commit: the mapping may be deleted although one of them failed.
            if ($now !== null && $now->tombstone && $now->revision === $expected + 1) {
                throw new AdminFailure('afina.listener_failed', "The mapping {$domain}:{$key} was deleted (revision {$now->revision}), but a listener failed ("
                    . (new \ReflectionClass($e))->getShortName() . '); check afina.delivery.list.', 500);
            }

            throw $e;
        }

        return ['mapping' => ['domain' => $deleted->domain, 'key' => $deleted->sourceKey, 'source' => $deleted->source, 'revision' => $deleted->revision, 'deleted' => true]];
    }

    /** @param array<string, mixed> $a */
    public function operationRun(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $connector = $this->text($a, 'connector', 64);
        $name = $this->required($a, 'operation', 128);
        $scope = $this->text($a, 'scope', 64);
        $reason = $this->reason($a);
        $arguments = $a['arguments'] ?? [];

        if (!is_array($arguments)) {
            throw AdminFailure::invalid('arguments', 'Operation arguments are a JSON object.');
        }

        $registry = $this->app->make(OperationRegistry::class);
        $found = array_values(array_filter($registry->find($connector, $name), static fn (OperationDescriptor $d) => $scope === '' || $d->scope === $scope));

        if ($found === []) {
            throw AdminFailure::notFound("No registered operation {$connector}:{$name}" . ($scope === '' ? '' : " ({$scope})") . '.', ['candidates' => array_map(
                static fn (OperationDescriptor $d) => ['id' => $d->connector . ':' . $d->operation . ':' . $d->scope, 'title' => $d->class],
                array_slice($registry->all(), 0, 10),
            )]);
        }

        if (count($found) > 1) {
            throw new AdminFailure('ambiguous', 'The operation has several scopes; call again with one of them as scope.', 409, ['candidates' => array_map(
                static fn (OperationDescriptor $d) => ['id' => $d->scope, 'title' => $d->class],
                $found,
            )]);
        }

        $descriptor = $found[0];
        $permission = self::permissionFor($descriptor);

        if ($permission === null) {
            throw AdminFailure::refused(match (true) {
                in_array($descriptor->scope, OperationRegistry::LOCAL_ONLY_SCOPES, true) => 'This operation runs only from the checkout.',
                $descriptor->operationClass() === OperationClass::FINANCIAL_WRITE => "The money operation {$connector}:{$name} does not declare whether it is a refund or a capture, so an agent cannot start it; its package must declare the kind, or a manager runs it on the site.",
                default => "Operations of class {$descriptor->class} cannot be started by an agent; a manager runs them on the site.",
            });
        }

        $this->access->require($permission);
        $handler = $this->handlers()->get($descriptor->connector, $descriptor->operation);

        if ($handler === null) {
            throw AdminFailure::refused("The operation {$connector}:{$name} has no runner on this site; it is listed but can only be run by its package.");
        }

        if ($descriptor->operationClass() === OperationClass::FINANCIAL_WRITE) {
            // Moving money is destructive for this one call, although the tool also runs normal writes.
            if ($this->gate instanceof DestructiveCallGate) {
                $this->gate->checkDestructiveCall();
            } else {
                $this->writeGate(true);
            }

            // The owner must see every argument the handler gets, so arguments that cannot be shown whole are refused.
            $raw = json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if ($raw === false || strlen($raw) > self::MONEY_ARGUMENTS_SHOWN) {
                throw AdminFailure::refused('The arguments of this money operation are too long to show the owner in full (over '
                    . self::MONEY_ARGUMENTS_SHOWN . ' bytes of JSON), so it cannot be confirmed here; shorten them, or a manager runs it on the site.');
            }

            // Values are shown verbatim so the owner can check the destination; only secret-named keys are masked.
            $shown = json_encode(SecretMask::secretKeys($arguments), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->confirmed($a, "This moves money ({$descriptor->money}): {$descriptor->connector}:{$descriptor->operation} in scope {$descriptor->scope} with arguments {$shown}.");
        }

        try {
            $result = $handler->handle($descriptor, $arguments, new LocalAuthorization($this->access->actorId(), $reason));
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('arguments', SecretMask::redact($e->getMessage(), 300));
        } catch (OperationConflictException $e) {
            throw AdminFailure::conflict(SecretMask::redact($e->getMessage(), 300));
        } catch (\Throwable $e) {
            throw new AdminFailure('afina.operation_failed', (new \ReflectionClass($e))->getShortName() . ': ' . SecretMask::redact($e->getMessage(), 300), 502);
        }

        return ['operation' => $descriptor->toArray() + ['connector' => $descriptor->connector], 'result' => SecretMask::tree($result, [], 500)];
    }

    /**
     * Cancels a pending payment at its provider (Finance, a provider with CancelsPayment), e.g. for a customer who pays
     * another way; the next checkout opens a new attempt. Once per payment: calling again replays or looks up the first
     * outcome. Refused while an approval capture is queued or in flight. Only a person with afina_capture; audited.
     *
     * @param array<string, mixed> $a payment, reason, confirm
     */
    public function paymentCancel(array $a): array
    {
        $id = $this->personsPayment($a);
        $reason = $this->reason($a);
        $this->confirmed($a);

        if (!$this->app->bound(PaymentCancellations::class)) {
            throw AdminFailure::refused('aFina Finance is not installed on this site.');
        }

        $outcome = 'error';

        try {
            $outcome = $this->app->make(PaymentCancellations::class)->cancel($id, $this->access->actorId(), $reason);
        } catch (PaymentCancelException $e) {
            $outcome = 'refused:' . $e->reason;

            throw $e->reason === PaymentCancelException::NOT_FOUND ? AdminFailure::notFound('No payment ' . $id . '.')
                : new AdminFailure('refused', $this->translated('aFina::global.payment_cancel_refused_' . $e->reason, [], $e->getMessage()), 409,
                    ['refusal' => $e->reason]);
        } finally {
            $this->logger()->info('aFina payment cancel', [
                'payment' => $id,
                'actor_id' => $this->access->actorId(),
                'reason' => SecretMask::redact($reason, 200),
                'outcome' => $outcome,
            ]);
        }

        return ['payment' => $id, 'outcome' => $outcome];
    }

    /**
     * Looks up a payment whose create has no known outcome (PaymentSettlements::settle()). It may end the payment, so it
     * asks for a reason and a confirmation; only a person with afina_capture. Audited.
     *
     * @param array<string, mixed> $a payment, reason, confirm
     */
    public function paymentLookUp(array $a): array
    {
        $id = $this->personsPayment($a);
        $reason = $this->reason($a);
        $this->confirmed($a);

        return $this->askAbout($id, 'aFina payment lookup', $reason, static fn (PaymentSettlements $s) => $s->settle($id));
    }

    /**
     * Asks the provider about a pending payment now (PaymentSettlements::check()): it only reads, and what the provider
     * proves is recorded as by the scheduled lookup. Only a person with afina_capture. Audited.
     *
     * @param array<string, mixed> $a payment
     */
    public function paymentCheck(array $a): array
    {
        $id = $this->personsPayment($a);

        return $this->askAbout($id, 'aFina payment check', '', static fn (PaymentSettlements $s) => $s->check($id));
    }

    /** @param \Closure(PaymentSettlements): string $ask */
    private function askAbout(string $id, string $message, string $reason, \Closure $ask): array
    {
        if (!$this->app->bound(PaymentSettlements::class)) {
            throw AdminFailure::refused('aFina Finance is not installed on this site.');
        }

        $outcome = 'error';

        try {
            $outcome = $ask($this->app->make(PaymentSettlements::class));
        } catch (PaymentSettlementException $e) {
            $outcome = 'refused:' . $e->reason;
            $after = self::time($e->retryAt);

            throw $e->reason === PaymentSettlementException::NOT_FOUND ? AdminFailure::notFound('No payment ' . $id . '.')
                : new AdminFailure('refused', $this->translated('aFina::global.payment_look_up_refused_' . $e->reason . ($after === null ? '' : '_until'),
                    ['time' => $after === null ? '' : Carbon::parse($after)->utc()->format('Y-m-d H:i:s') . ' UTC'], $e->getMessage()), 409,
                    ['refusal' => $e->reason] + ($after === null ? [] : ['retry_at' => $after]));
        } finally {
            $this->logger()->info($message, ['payment' => $id, 'actor_id' => $this->access->actorId(), 'outcome' => $outcome]
                + ($reason === '' ? [] : ['reason' => SecretMask::redact($reason, 200)]));
        }

        return ['payment' => $id, 'outcome' => $outcome];
    }

    /**
     * The payment a person with afina_capture acts on; an agent reads its state in afina.payment.list and never ends one.
     *
     * @param array<string, mixed> $a
     */
    private function personsPayment(array $a): string
    {
        // Before the channel's gate, so an agent learns who can do it whatever that gate allows.
        if ($this->access->channel === Access::MCP || Actor::isAgent($this->access->actorId())) {
            throw AdminFailure::refused($this->translated('aFina::global.payment_people_only', [],
                'Only a person ends or looks up a payment: a manager with afina_capture does it in the Payments tab of the aFina module.'), 403);
        }

        $this->writeGate(true);
        $this->access->require(Permissions::CAPTURE);
        $id = strtolower($this->required($a, 'payment', 36));

        if (preg_match(self::UUID, $id) !== 1) {
            throw AdminFailure::invalid('payment', 'payment is a payment id (uuid) from afina.payment.list.');
        }

        return $id;
    }

    /**
     * Reports a payment, credit or write-off a person saw in an accounting service no package reads, with evidence, for
     * one order (ExternalMoneyLedger::observe(), the evidence basis, aFina's source `manual_evidence`). The ledger's
     * rules decide: adopted when the order is bound on the connection and the money fits, otherwise its review. The same
     * id again changes nothing. Needs afina_capture and a confirmation; the reason may be skipped. Audited.
     *
     * @param array<string, mixed> $a connection or service, organization, kind, remote_id, amount, currency, occurred_on,
     *        evidence, reference, order, reason, confirm
     */
    public function externalMoneyReport(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::CAPTURE);

        $connectionId = $this->text($a, 'connection', 64);
        $service = trim((string) preg_replace('/\s+/u', ' ', $this->text($a, 'service', 255)));

        if (($connectionId === '') === ($service === '')) {
            throw AdminFailure::invalid('connection', 'Name either the aFina connection (connection) or, for a service aFina has no connection to, its name (service).');
        }

        if (strlen($service) > ExternalMoneyReports::SERVICE_MAX) {
            throw AdminFailure::invalid('service', 'service is at most ' . ExternalMoneyReports::SERVICE_MAX . ' bytes.');
        }

        $organization = $this->text($a, 'organization', 191);
        $kind = $this->required($a, 'kind', 16);

        if (!in_array($kind, ExternalMoneyReports::KINDS, true)) {
            throw AdminFailure::invalid('kind', 'kind is one of ' . implode(', ', ExternalMoneyReports::KINDS) . '.');
        }

        $remoteId = $this->required($a, 'remote_id', 191);
        $currency = strtoupper($this->required($a, 'currency', 3));
        $amount = $this->required($a, 'amount', 24);

        try {
            $money = Money::fromDecimalString($amount, $currency);
        } catch (MoneyException) {
            throw AdminFailure::invalid('amount', 'amount is a decimal string in the currency, such as 50.00, and currency a known ISO 4217 code.');
        }

        if ($money->amount_minor <= 0) {
            throw AdminFailure::invalid('amount', 'amount is more than zero.');
        }

        $day = $this->required($a, 'occurred_on', 10);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw AdminFailure::invalid('occurred_on', 'occurred_on is the day the service shows for it, YYYY-MM-DD.');
        }

        $evidence = $this->text($a, 'evidence', 191);

        if ($evidence === '') {
            throw AdminFailure::invalid('evidence', $this->translated('aFina::global.external_money_report_evidence_missing', [],
                'Say where the proof is, such as the bank statement and its line.'));
        }

        $reference = $this->text($a, 'reference', 191);
        $orderId = $this->required($a, 'order', 64);
        $reason = $this->text($a, 'reason', 500);

        if (!$this->app->bound(ExternalMoneyReports::class)) {
            throw AdminFailure::refused('aFina Finance is not installed on this site.');
        }

        if (!$this->app->bound(OrderProviderInterface::class)) {
            throw AdminFailure::refused('No shop is connected to aFina on this site, so an order cannot be looked up.');
        }

        try {
            $order = $this->app->make(OrderProviderInterface::class)->get($orderId);
        } catch (NotFoundException) {
            throw AdminFailure::notFound('The shop has no order with the id ' . SecretMask::redact($orderId, 64) . '.');
        }

        $environment = $order->environment;

        if ($connectionId !== '') {
            try {
                $connection = $this->app->make(ConnectionRepository::class)->get($connectionId);
            } catch (ConnectionException) {
                throw AdminFailure::notFound('No connection ' . $connectionId . '; see afina.connection.list.');
            }

            if ($connection->environment() !== $environment) {
                throw AdminFailure::invalid('order', "The order is a {$environment} order and the connection a {$connection->environment()} one.");
            }
        }

        $this->confirmed($a, $this->translated('aFina::global.external_money_report_confirm_' . $kind, [
            'amount' => $money->toDecimalString() . ' ' . $currency,
            'order' => $order->localId,
            'service' => $connectionId !== '' ? $connectionId : $service,
        ], 'Reports ' . $money->toDecimalString() . " {$currency} ({$kind}) for order {$order->localId}."));

        $outcome = 'error';

        try {
            $result = $this->app->make(ExternalMoneyReports::class)->report($connectionId, $service, $environment, $organization, $kind, $remoteId, $money,
                $day, $evidence, $reference === '' ? null : $reference, new OrderIdentity($environment, $order->source, $order->localId),
                $order->currency, $order->total->amount_minor, $this->access->actorId(), $reason === '' ? null : $reason);
            $outcome = $result['status'] . ($result['code'] === null ? '' : ':' . $result['code']);
        } catch (\DomainException $e) {
            $outcome = 'refused';

            throw AdminFailure::refused($this->translated('aFina::global.external_money_report_refused', ['detail' => $e->getMessage()], $e->getMessage()));
        } finally {
            $this->logger()->info('aFina external money report', [
                'connection' => $connectionId !== '' ? $connectionId : 'service',
                'order' => $order->localId,
                'kind' => $kind,
                'amount_minor' => $money->amount_minor,
                'currency' => $currency,
                'actor_id' => $this->access->actorId(),
                'reason' => $reason === '' ? null : SecretMask::redact($reason, 200),
                'outcome' => $outcome,
            ]);
        }

        return $result + ['basis' => 'evidence', 'environment' => $environment, 'order' => $order->localId, 'amount_minor' => $money->amount_minor,
            'currency' => $currency];
    }

    /**
     * Approves a waiting refund request and refunds it (Finance): `amount_minor` may lower the requested amount.
     * Approving it again repeats the same refund, never a second one. Needs afina_refund; audited.
     *
     * @param array<string, mixed> $a request, amount_minor, reason, confirm
     */
    public function refundRequestApprove(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::REFUND);
        $id = $this->requestId($a);
        $amount = ($a['amount_minor'] ?? null) === null || $a['amount_minor'] === '' ? null : $this->int($a, 'amount_minor', 0, 1, PHP_INT_MAX);
        $reason = $this->text($a, 'reason', 500);
        $this->confirmed($a);

        return $this->decide('approve', $id, $amount, $reason, fn (RefundRequestDecisions $d) => $d->approve($id, $this->access->actorId(), $amount, $reason));
    }

    /**
     * Rejects a waiting refund request with a reason the requester's package may pass on to the customer; nothing is
     * refunded. Needs afina_refund; audited.
     *
     * @param array<string, mixed> $a request, reason, confirm
     */
    public function refundRequestReject(array $a): array
    {
        $this->writeGate(true);
        $this->access->require(Permissions::REFUND);
        $id = $this->requestId($a);
        $reason = $this->reason($a);
        $this->confirmed($a);

        return $this->decide('reject', $id, null, $reason, fn (RefundRequestDecisions $d) => $d->reject($id, $this->access->actorId(), $reason));
    }

    /** @param callable(RefundRequestDecisions): RefundRequestRecord $call */
    private function decide(string $decision, string $id, ?int $amount, string $reason, callable $call): array
    {
        if (!$this->app->bound(RefundRequestDecisions::class)) {
            throw AdminFailure::refused('aFina Finance is not installed on this site.');
        }

        $outcome = 'refused';

        try {
            $record = $call($this->app->make(RefundRequestDecisions::class));
            $outcome = $record->status;
        } catch (RefundRequestException $e) {
            $outcome = $e->reason . ($e->refusal === null ? '' : ':' . $e->refusal);

            throw match ($e->reason) {
                RefundRequestException::NOT_FOUND => AdminFailure::notFound('No refund request ' . $id . '.'),
                RefundRequestException::PERMISSION_DENIED => AdminFailure::forbidden('The manager lacks the permission ' . Permissions::REFUND . '.'),
                RefundRequestException::INVALID => AdminFailure::invalid($e->field === 'amount' ? 'amount_minor' : (string) $e->field, $e->getMessage()),
                RefundRequestException::REFUSED => new AdminFailure('refused', $this->translated('aFina::global.refund_refused_' . $e->refusal, [], $e->getMessage()), 409,
                    ['refusal' => $e->refusal]),
                default => AdminFailure::conflict($e->getMessage()),
            };
        } finally {
            // Who, when, what and how much; the request row keeps the same.
            $this->logger()->info('aFina refund request decision', [
                'request' => $id,
                'decision' => $decision,
                'actor_id' => $this->access->actorId(),
                'amount_minor' => $amount,
                'reason' => $reason === '' ? null : SecretMask::redact($reason, 200),
                'outcome' => $outcome,
            ]);
        }

        return ['refund_request' => [
            'id' => $record->id,
            'payment_id' => $record->paymentId,
            'status' => $record->status,
            'amount_minor' => $record->amountMinor,
            'approved_minor' => $record->approvedMinor,
            'currency' => $record->currency,
            'refund_id' => $record->refundId,
            'decided_by' => $record->decidedBy,
            'decided_at' => $record->decidedAt,
            'decision_reason' => $record->decisionReason,
            'error' => $record->errorCode,
        ]];
    }

    /** @param array<string, mixed> $a */
    private function requestId(array $a): string
    {
        $value = strtolower($this->required($a, 'request', 36));

        if (preg_match(self::UUID, $value) !== 1) {
            throw AdminFailure::invalid('request', 'request is a refund request id (uuid) from afina.refund_request.list.');
        }

        return $value;
    }

    /** @param array<string, mixed> $a */
    public function paymentMethodAdd(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->requireSCommerce();
        $connection = $this->connection($this->required($a, 'connection', 64));
        $method = $this->required($a, 'method', 32);
        $this->reason($a);

        try {
            $added = $this->app->make(PaymentMethodCatalog::class)->add($connection->id(), $method, array_key_exists('active', $a) ? ['active' => $this->flag($a, 'active')] : []);
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::refused($e->getMessage(), 422);
        }

        return ['payment_method' => ['id' => $added['id'], 'created' => $added['created'], 'active' => $added['active'], 'method' => $method, 'connection_id' => $connection->id()]];
    }

    /** sCommerce's own permission for receipts, as its "Record payment" asks. */
    private function mayRecordReceipts(): bool
    {
        return $this->access->can('exec_module') && $this->access->can('scommerce_payment_record');
    }

    /** Whether a receipt would reach the connectors; with shop payments off it would stay in the ledger only. */
    private function takesReceipts(): bool
    {
        return $this->app->bound(ManualReceipts::class) && (bool) $this->app->make('config')->get('cms.settings.aFina.scommerce.shop_payments', true);
    }

    /**
     * The receipt form of an order page: amount left, currency, methods to choose from. Null when this manager may not
     * record payments, nothing is left to pay, or shop payments are off, so the choice would reach no connector.
     *
     * @return array{order: int, amount: string, currency: string, methods: array<string, string>, nonce: string, today: string}|null
     */
    public function orderReceiptForm(object $order, string $locale): ?array
    {
        return $this->mayRecordReceipts() && $this->takesReceipts()
            ? $this->app->make(ManualReceipts::class)->form($order, $locale) : null;
    }

    /**
     * Money a manager received for a sCommerce order, by the method they chose. Allowed by sCommerce's own permission, as
     * its "Record payment" is: the manager of the order page need not have access to aFina.
     *
     * @param array<string, mixed> $a order, amount (decimal), method (code), note, nonce, paid_on (YYYY-MM-DD), reference
     * @return array{payment: int, created: bool}
     */
    public function orderReceipt(array $a): array
    {
        $this->writeGate(true);

        if (!$this->mayRecordReceipts()) {
            throw AdminFailure::forbidden($this->translated('aFina::global.receipt_error_permission', [], 'You may not record payments of orders.'));
        }

        if (!$this->takesReceipts()) {
            throw AdminFailure::refused($this->translated('aFina::global.receipt_error_off', [], 'The payment was not recorded: payments of the shop are switched off in aFina.'));
        }

        $text = static fn (string $key): string => is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';
        $outcome = 'error';

        try {
            $recorded = $this->app->make(ManualReceipts::class)->record((int) $text('order'), $text('amount'), $text('method'), $text('note'), $text('nonce'), $this->access->userId,
                $text('paid_on'), $text('reference'));
            $outcome = $recorded['created'] ? 'recorded' : 'repeated';

            return $recorded;
        } catch (ManualReceiptException $e) {
            $outcome = 'refused:' . $e->reason;

            throw AdminFailure::refused($this->translated('aFina::global.receipt_error_' . $e->reason, [], $e->getMessage()), 422);
        } finally {
            $this->logger()->info('aFina order receipt', ['order' => (int) $text('order'), 'method' => SecretMask::redact($text('method'), 64), 'actor_id' => $this->access->actorId(), 'outcome' => $outcome]);
        }
    }

    /**
     * Sends existing sCommerce orders aFina has not sent yet, as `OrderCreated` with `backfill: true`,
     * to every consumer of OrderCreated. Irreversible (the consumers get the events), so it needs
     * the destructive gate and confirm; `dry_run` only counts and lists the consumers.
     *
     * @param array<string, mixed> $a from, to (YYYY-MM-DD), status, ids, dry_run, reason, confirm
     */
    public function scommerceBackfill(array $a): array
    {
        $dryRun = $this->flag($a, 'dry_run');

        if (!$dryRun) {
            $this->writeGate(true);
        }

        $this->access->require(Permissions::MANAGE);
        $backfill = $this->backfill();

        try {
            $filter = OrderBackfillFilter::fromInput($a);
        } catch (InvalidOrderBackfillFilter $e) {
            throw AdminFailure::invalid($e->field, $e->getMessage());
        }

        if ($dryRun) {
            return ['dry_run' => true, 'filter' => $filter->toArray()] + $backfill->preview($filter);
        }

        $reason = $this->reason($a);
        $this->confirmed($a);

        try {
            return ['backfill' => $backfill->start($filter, $this->access->actorId(), SecretMask::redact($reason, 500))];
        } catch (OrderBackfillException $e) {
            throw $e->reason === OrderBackfillException::RUNNING ? AdminFailure::conflict($e->getMessage()) : AdminFailure::refused($e->getMessage(), 422);
        }
    }

    /**
     * Sends again only the orders the last backfill could not send. Same gate as a start: the
     * consumers get the events, so it needs the destructive gate, a reason and confirm.
     *
     * @param array<string, mixed> $a reason, confirm; dry_run only previews the ids
     */
    public function scommerceBackfillRetryFailed(array $a): array
    {
        $dryRun = $this->flag($a, 'dry_run');

        if (!$dryRun) {
            $this->writeGate(true);
        }

        $this->access->require(Permissions::MANAGE);
        $backfill = $this->backfill();

        if ($dryRun) {
            try {
                return ['dry_run' => true, 'retry_failed' => true] + $backfill->previewRetry();
            } catch (OrderBackfillException $e) {
                throw AdminFailure::refused($e->getMessage(), 422);
            }
        }

        $reason = $this->reason($a);
        $this->confirmed($a);

        try {
            return ['backfill' => $backfill->retryFailed($this->access->actorId(), SecretMask::redact($reason, 500))];
        } catch (OrderBackfillException $e) {
            throw $e->reason === OrderBackfillException::RUNNING ? AdminFailure::conflict($e->getMessage()) : AdminFailure::refused($e->getMessage(), 422);
        }
    }

    /** @param array<string, mixed> $a reason */
    public function scommerceBackfillCancel(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $backfill = $this->backfill();
        $reason = $this->reason($a);

        try {
            return ['backfill' => $backfill->cancel($this->access->actorId(), SecretMask::redact($reason, 500))];
        } catch (OrderBackfillException $e) {
            throw AdminFailure::conflict($e->getMessage());
        }
    }

    // ---------------------------------------------------------------- personal data (opt-in)

    /** @param array<string, mixed> $a */
    public function subjectFind(array $a): array
    {
        return $this->subject('afina.subject.find', $a, function (SubjectSelector $s) {
            $found = $this->subjects()->find($s);

            return ['locations' => array_map('count', $found['rows']), 'needs_review' => $found['needs_review']];
        });
    }

    /** @param array<string, mixed> $a */
    public function subjectExport(array $a): array
    {
        return $this->subject('afina.subject.export', $a, fn (SubjectSelector $s) => ['export' => SecretMask::tree($this->subjects()->export($s), [], 20000)], true);
    }

    /** @param array<string, mixed> $a */
    public function subjectErase(array $a): array
    {
        return $this->subject('afina.subject.erase', $a, function (SubjectSelector $s, string $reason) use ($a) {
            $this->writeGate(true);
            $this->confirmed($a);

            return ['erasure' => $this->subjects()->erase($s, $this->access->actorId(), $reason)];
        }, true);
    }

    /**
     * One page of the rows to review of one location for the subject (id and reason only).
     *
     * Given `erasure` instead of a subject, the rows that erasure left.
     *
     * @param array<string, mixed> $a local, external, provider or erasure, location, after, limit, reason
     */
    public function subjectReview(array $a): array
    {
        return $this->subject('afina.subject.review.list', $a, function (SubjectSelector|string $s) use ($a) {
            $location = $this->required($a, 'location', 32);
            $after = $this->text($a, 'after', 64);

            return ['location' => $location] + $this->subjects()->review($s, $location, $after === '' ? null : $after,
                $this->int($a, 'limit', SubjectData::REVIEW_LIMIT, 1, SubjectData::REVIEW_PAGE_MAX));
        }, false, ['location' => is_scalar($a['location'] ?? null) ? mb_substr((string) $a['location'], 0, 32) : ''], true);
    }

    /**
     * The stored content of one row on the subject's review list, so an assistant can decide it. Personal data: same
     * rule as export (reason required); the audit line names the location and row id, never the content.
     *
     * @param array<string, mixed> $a local, external, provider or erasure, location, id, reason
     */
    public function subjectReviewRow(array $a): array
    {
        $context = ['location' => is_scalar($a['location'] ?? null) ? mb_substr((string) $a['location'], 0, 32) : '',
            'id' => is_scalar($a['id'] ?? null) ? mb_substr((string) $a['id'], 0, 64) : ''];

        return $this->subject('afina.subject.review.get', $a, function (SubjectSelector|string $s) use ($a) {
            $row = $this->subjects()->reviewRow($s, $this->required($a, 'location', 32), $this->required($a, 'id', 64));

            if ($row === null) {
                throw AdminFailure::refused('That row is not on the review list of this subject: only listed rows can be read.', 403);
            }

            // The version is a hash, not a secret: kept out of the mask, which would hide it.
            $version = $row['version'];
            unset($row['version']);

            if (self::cut($row['content'])) {
                // No version for content the assistant cannot see whole: it cannot approve erasing it.
                return ['row' => SecretMask::tree($row, [], self::REVIEW_LEAF) + ['truncated' => true, 'masked' => self::masked($row['content'])],
                    'hint' => 'The content is cut here; review and decide this row in the console: afina:subject:review --show.'];
            }

            if (self::masked($row['content'])) {
                // Masked values (secret-like keys, opaque tokens) are as unseen as cut ones: no version either.
                return ['row' => SecretMask::tree($row, [], self::REVIEW_LEAF) + ['truncated' => false, 'masked' => true],
                    'hint' => 'Parts of the content are masked here; review and decide this row in the console: afina:subject:review --show.'];
            }

            return ['row' => SecretMask::tree($row, [], self::REVIEW_LEAF) + ['truncated' => false, 'masked' => false, 'version' => $version]];
        }, true, $context, true);
    }

    /** Whether the review surface cuts a string of the content (SecretMask::tree at REVIEW_LEAF bytes). */
    private static function cut(array $content): bool
    {
        foreach ($content as $value) {
            if (is_array($value) ? self::cut($value) : (is_string($value) && strlen($value) > self::REVIEW_LEAF)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the review surface masks any part of the content (a non-empty value under a secret-like key, or a
     * string redact() changes beyond collapsing whitespace). Call after cut(): length cuts are reported there.
     */
    private static function masked(array $content): bool
    {
        foreach ($content as $key => $value) {
            if (is_string($key) && SecretMask::isSecretName($key) && $value !== null && $value !== '' && $value !== []) {
                return true;
            }

            if (is_array($value) ? self::masked($value)
                : (is_string($value) && SecretMask::redact($value, self::REVIEW_LEAF) !== trim((string) preg_replace('~\s+~u', ' ', mb_scrub($value, 'UTF-8'))))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records the decision on one row an erasure left for review. `erase` is destructive: behind the destructive gate
     * and confirm, as the erasure. `keep` needs its reason too. The audit line names the erasure, row and decision.
     *
     * @param array<string, mixed> $a erasure, location, id, decision (erase or keep), version (the row's, as read; erase needs it), reason, confirm
     */
    public function subjectReviewDecide(array $a): array
    {
        $decision = is_scalar($a['decision'] ?? null) ? (string) $a['decision'] : '';
        $context = ['location' => is_scalar($a['location'] ?? null) ? mb_substr((string) $a['location'], 0, 32) : '',
            'id' => is_scalar($a['id'] ?? null) ? mb_substr((string) $a['id'], 0, 64) : '', 'decision' => mb_substr($decision, 0, 8)];

        return $this->subject('afina.subject.review.' . ($decision === 'erase' ? 'erase' : 'keep'), $a, function (SubjectSelector|string $s, string $reason) use ($a, $decision) {
            if (!is_string($s)) {
                throw AdminFailure::invalid('erasure', 'Decisions are recorded on the rows an erasure left: pass its erasure id.');
            }

            $this->writeGate($decision === 'erase');
            if ($decision === 'erase') {
                $this->confirmed($a);
            }

            $version = $decision === 'erase' ? $this->required($a, 'version', 64) : (is_scalar($a['version'] ?? null) ? mb_substr((string) $a['version'], 0, 64) : null);
            $location = $this->required($a, 'location', 32);
            $id = $this->required($a, 'id', 64);
            $read = $decision === 'erase' ? $this->subjects()->reviewRow($s, $location, $id) : null;

            if ($read !== null && self::cut($read['content'])) {
                throw AdminFailure::refused('This row is too long to be shown here whole: review and decide it in the console (afina:subject:review --show).');
            }

            if ($read !== null && self::masked($read['content'])) {
                throw AdminFailure::refused('Parts of this row are masked here: review and decide it in the console (afina:subject:review --show).');
            }

            return ['decision' => $this->subjects()->decide($s, $location, $id, $decision, $this->access->actorId(), $reason, $version)];
        }, true, $context, true);
    }

    public static function subjectToolsEnabled(): bool
    {
        $app = Container::getInstance();

        return $app->bound('config') && (bool) $app['config']->get(self::SUBJECT_SETTING, false);
    }

    /**
     * Gate, run and audit one subject tool. The audit line names the actor, the tool, a hash of
     * the subject reference, the reason and the outcome, never the data.
     *
     * @param array<string, mixed> $a
     * @param callable(SubjectSelector, string): array<string, mixed> $run
     * @param array<string, string> $context logged with the outcome, such as the location and row id
     * @param bool $byErasure an `erasure` id may name the scope instead of a subject; it is passed to $run as a string
     */
    private function subject(string $tool, array $a, callable $run, bool $reasonRequired = false, array $context = [], bool $byErasure = false): array
    {
        $outcome = 'refused';
        $hash = null;
        $reason = '';

        try {
            if (!self::subjectToolsEnabled()) {
                throw AdminFailure::refused('Personal data tools are off on this site; the owner enables them with the setting ' . self::SUBJECT_SETTING . '.');
            }

            $this->access->require(Permissions::MANAGE);
            $erasure = $byErasure ? $this->text($a, 'erasure', 36) : '';

            if ($erasure !== '') {
                $context['erasure'] = $erasure;
                $subject = $erasure;
            } else {
                $subject = $this->selector($a);
                $hash = $this->subjectHash($subject);
            }
            $reason = $reasonRequired ? $this->reason($a) : $this->text($a, 'reason', 500);

            $result = $run($subject, $reason);
            $outcome = 'ok';

            return $result + ['subject' => $hash] + ($erasure === '' ? [] : ['erasure' => $erasure]);
        } catch (AdminFailure $e) {
            $outcome = $e->error;

            throw $e;
        } catch (ErasurePepperException $e) {
            $outcome = 'refused';

            throw AdminFailure::refused($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            $outcome = 'invalid';

            throw AdminFailure::invalid('subject', $e->getMessage());
        } finally {
            $this->logger()->info('aFina MCP subject tool', [
                'tool' => $tool,
                'actor_id' => $this->access->actorId(),
                'subject' => $hash,
                'reason' => $reason === '' ? null : SecretMask::redact($reason, 200),
                'outcome' => $outcome,
            ] + $context);
        }
    }

    /** @param array<string, mixed> $a */
    private function selector(array $a): SubjectSelector
    {
        $list = static fn (mixed $v): array => array_values(array_filter(array_map(
            static fn ($i) => is_scalar($i) ? trim((string) $i) : '',
            is_array($v) ? $v : (is_scalar($v) && trim((string) $v) !== '' ? [$v] : []),
        ), static fn (string $i) => $i !== ''));

        return SubjectSelector::parse(array_slice($list($a['local'] ?? []), 0, 20), array_slice($list($a['external'] ?? []), 0, 20), $this->text($a, 'provider', 64));
    }

    /**
     * Keyed with the aFina secret: a bare hash of `customer:42` would be found by hashing small ids.
     * Without a secret the call is refused rather than audited with a guessable hash.
     */
    private function subjectHash(SubjectSelector $s): string
    {
        $locals = array_map(static fn (array $l) => $l['type'] . ':' . $l['id'], $s->locals);
        $externals = $s->externals;
        sort($locals);
        sort($externals);

        try {
            return 'hmac-sha256:' . $this->app->make(Crypt::class)->keyedHash((string) json_encode([$locals, $externals, $s->provider]), 'mcp-subject');
        } catch (CryptException) {
            throw AdminFailure::refused('No aFina secret is configured (AFINA_SECRET or core/custom/afina.secret); personal data tools need it for their audit trail.');
        }
    }

    // ---------------------------------------------------------------- shared

    /** The aFina payment methods are wired: sCommerce with payment methods and Finance (PaymentBridge). */
    public static function scommerceActive(): bool
    {
        return Container::getInstance()->bound(CheckoutPayments::class);
    }

    /** Whether the sCommerce order adapter is wired (the backfill of existing orders needs it, not the payment bridge). */
    public static function scommerceOrdersActive(): bool
    {
        return Container::getInstance()->bound(SCommerceAdapter::class);
    }

    /** Changes with the package version, so connected clients re-read the tool definitions after an update. */
    public static function revision(): string
    {
        return 'afina-' . self::version();
    }

    public static function version(): string
    {
        static $version = null;

        if ($version === null) {
            try {
                $version = class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('elcreator/afina')
                    ? (string) \Composer\InstalledVersions::getPrettyVersion('elcreator/afina') : 'dev';
            } catch (\Throwable) {
                $version = 'dev';
            }
        }

        return $version;
    }

    /**
     * The manager permission that lets an agent start an operation of this descriptor, null when
     * no agent may: irreversible operations, local checkout scopes, and money moves that do not
     * declare their kind (refund or capture).
     */
    public static function permissionFor(OperationDescriptor $d): ?string
    {
        if (in_array($d->scope, OperationRegistry::LOCAL_ONLY_SCOPES, true)) {
            return null;
        }

        return match ($d->operationClass()) {
            OperationClass::READ, OperationClass::NORMAL_WRITE => Permissions::MANAGE,
            OperationClass::FINANCIAL_WRITE => match ($d->money) {
                'refund' => Permissions::REFUND,
                'capture' => Permissions::CAPTURE,
                default => null,
            },
            OperationClass::IRREVERSIBLE => null,
        };
    }

    private static function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return ($value instanceof \DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value))->utc()->format('Y-m-d\TH:i:s.v\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    /** A column that holds UTC; time() reads one in the website's local time. */
    private static function utc(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : self::time(Carbon::parse((string) $value, 'UTC'));
    }

    /** The channel's own gate for changes (the MCP layer refuses writes its eMCP cannot gate). */
    private function writeGate(bool $destructive = false): void
    {
        $this->gate?->check($destructive);
    }

    /** @return array{0: string, 1: string} consumer id and reason */
    private function consumerWrite(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);

        return [$this->required($a, 'consumer', 128), $this->reason($a)];
    }

    /** @param callable(DeliveryOperations): void $action */
    private function deliveryAction(callable $action): void
    {
        try {
            $action($this->app->make(DeliveryOperations::class));
        } catch (DeliveryException $e) {
            throw $e->reason === DeliveryException::MISSING ? AdminFailure::notFound($e->getMessage()) : AdminFailure::conflict($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('reason', $e->getMessage());
        }
    }

    /** @param array<string, mixed> $a */
    private function lane(array $a, string $default): string
    {
        $lane = $this->text($a, 'lane', 8);

        if ($lane !== '' && !in_array($lane, [DeliveryLane::LIVE, DeliveryLane::HISTORY], true)) {
            throw AdminFailure::invalid('lane', 'The lane is live or history.');
        }

        return $lane === '' ? $default : $lane;
    }

    /**
     * @param array<string, mixed> $a
     * @param string $what what will happen, for a refusal that has to name it
     */
    private function confirmed(array $a, string $what = ''): void
    {
        if (!$this->flag($a, 'confirm')) {
            throw AdminFailure::invalid('confirm', $what === ''
                ? 'This cannot be undone: tell the owner exactly what will happen and call again with confirm=true only after they agreed.'
                : $what . ' Tell the owner exactly this and call again with confirm=true only after they agreed.');
        }
    }

    private function requireSCommerce(): void
    {
        if (!self::scommerceActive()) {
            throw AdminFailure::refused('sCommerce payment methods are not active on this site (sCommerce with payment methods and aFina Finance are needed).');
        }
    }

    private function backfill(): OrderBackfill
    {
        if (!$this->app->bound(OrderBackfill::class)) {
            throw AdminFailure::refused('The sCommerce order adapter is not active on this site (sCommerce is needed).');
        }

        return $this->app->make(OrderBackfill::class);
    }

    private function connection(string $reference): Connection
    {
        $repository = $this->connectionRepository();

        try {
            return $repository->get($reference);
        } catch (ConnectionException) {
            try {
                return $repository->getByPublicId($reference);
            } catch (ConnectionException) {
                throw AdminFailure::notFound('No aFina connection has this id.', ['candidates' => array_map(
                    static fn (Connection $c) => ['id' => $c->id(), 'title' => $c->provider() . ' ' . $c->environment() . ' ' . $c->accountKey()],
                    array_slice($repository->list(), 0, 10),
                )]);
            }
        }
    }

    private function deadOn(Connection $connection, string $domain, string $key): int
    {
        $consumers = $this->missingMappings()->consumersOf($connection);

        return $consumers === [] ? 0 : $this->db()->table('afina_deliveries')->whereIn('consumer_id', $consumers)
            ->where('status', DeliveryStatus::DEAD)->whereRaw("last_error like ? escape '!'", ['%[' . preg_replace('/[!%_]/', '!$0', $domain . ':' . $key) . ']%'])->count();
    }

    private function missingMappings(): MissingMappings
    {
        return $this->app->make(MissingMappings::class);
    }

    private function historyDecision(): ?array
    {
        try {
            return $this->app->bound(RemoteBackfill::class) ? $this->app->make(RemoteBackfill::class)->history() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function remoteEnabled(): bool
    {
        try {
            return $this->app->bound(RemoteTransportInterface::class) && $this->app->make(RemoteTransportInterface::class)->capabilities()->enabled;
        } catch (\Throwable) {
            return false;
        }
    }

    private function pauses(): ConsumerPauses
    {
        return $this->app->bound(ConsumerPauses::class) ? $this->app->make(ConsumerPauses::class) : new ConsumerPauses();
    }

    private function handlers(): OperationHandlers
    {
        return $this->app->bound(OperationHandlers::class) ? $this->app->make(OperationHandlers::class) : new OperationHandlers();
    }

    private function connectionRepository(): ConnectionRepository
    {
        return $this->app->make(ConnectionRepository::class);
    }

    private function subjects(): SubjectData
    {
        return $this->app->bound(SubjectData::class) ? $this->app->make(SubjectData::class) : new SubjectData();
    }

    private function logger(): LoggerInterface
    {
        try {
            $logger = $this->app->bound(LoggerInterface::class) ? $this->app->make(LoggerInterface::class) : null;
        } catch (\Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }

    // ---------------------------------------------------------------- arguments

    /** @return array{0: int, 1: int} page and limit */
    private function paging(array $a): array
    {
        return [$this->int($a, 'page', 1, 1, 100000), $this->int($a, 'limit', 20, 1, self::PAGE_LIMIT)];
    }

    private function int(array $a, string $key, int $default, int $min, int $max): int
    {
        $value = $a[$key] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_numeric($value)) {
            throw AdminFailure::invalid($key, "{$key} is a number.");
        }

        return max($min, min($max, (int) $value));
    }

    /** A mapping for a source no adapter reported would be saved and never applied; skipped while none reported. */
    private function requireKnownSource(string $source): void
    {
        if ($source === '' || !$this->app->bound(OrderSources::class)) {
            return;
        }

        $sources = $this->app->make(OrderSources::class);

        if ($sources->isUnknown($source)) {
            throw AdminFailure::invalid('source', 'Unknown order source "' . $source . '"; known: ' . implode(', ', $sources->names()) . '.');
        }
    }

    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }

    private function required(array $a, string $key, int $max): string
    {
        $value = $this->text($a, $key, $max);

        if ($value === '') {
            throw AdminFailure::invalid($key, "{$key} is required.");
        }

        return $value;
    }

    private function uuid(array $a, string $key): string
    {
        $value = strtolower($this->required($a, $key, 36));

        if (preg_match(self::UUID, $value) !== 1) {
            throw AdminFailure::invalid($key, "{$key} is a delivery id (uuid) from afina.delivery.list.");
        }

        return $value;
    }

    /** `subject` as `source:entity_type:entity_id`, or an array with those keys. */
    private function wakeSubject(array $a, bool $required): ?Subject
    {
        $value = $a['subject'] ?? null;

        if ($value === null || $value === '') {
            if ($required) {
                throw AdminFailure::invalid('subject', 'subject is required: source:entity_type:entity_id, such as scommerce:order:42.');
            }

            return null;
        }

        try {
            return is_array($value) ? Subject::of($value) : Subject::parse(is_scalar($value) ? (string) $value : '');
        } catch (\InvalidArgumentException) {
            throw AdminFailure::invalid('subject', 'A subject is source:entity_type:entity_id as in an event, such as scommerce:order:42.');
        }
    }

    private function reason(array $a): string
    {
        $reason = $this->text($a, 'reason', 500);

        if ($reason === '') {
            throw AdminFailure::invalid('reason', 'A reason is required: say why, in the owner\'s words; it is kept in the audit trail.');
        }

        return $reason;
    }

    private function flag(array $a, string $key): bool
    {
        return filter_var($a[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
