<?php

namespace Elcreator\aFina\Privacy;

use Carbon\Carbon;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\PackageMail;
use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\Documents\BuyerLink;
use Elcreator\aFina\Documents\DeadlineStore;
use Elcreator\aFina\Documents\DocumentContract;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\ObservationStore;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\UnlinkedEntities;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\Payments\ManualMoney;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds, exports and erases the personal data of one subject.
 *
 * Locations: external refs, webhook receipts, deliveries, facts, events, source state and
 * journal. The subject is expanded through refs (local id <-> external id) and then matched
 * through typed columns and against whole JSON string values, never substrings. A local id is a
 * short key any other entity may share, so in JSON it only matches under its typed key
 * (`"customer_id":"42"`), checked on the decoded value; external ids (emails, provider ids) match
 * as whole values.
 *
 * Erasure keeps afina_events append-only in effect: the row stays, its payload is replaced by
 * a tombstone (only `erase_keep` keys survive, the rest is listed in `redactions`), and the
 * canonical bytes and hashes are rebuilt for it. The original bytes are gone, so a replay or
 * redelivery can only read the tombstone, and republishing the original content fails as a
 * different-content conflict. Crypto-shredding was not chosen: payloads are stored in clear
 * (nothing encrypts per subject yet), and it would leave undecryptable rows that still hash
 * personal data. Erased identifiers are remembered as hashes; ExternalReferenceRepository refuses them.
 *
 * A reconciliation record of the subject itself, such as its customer in an accounting service, is deleted with its
 * history; the one of a document or order stays, since it holds personal texts as keyed fingerprints only.
 *
 * An e-mail to the buyer stays in the ledger, so it is not sent again; its masked address and the hash of it are removed.
 * So they are from the records of e-mails other packages sent. What a person wrote when they decided on money of an order is blanked.
 *
 * Legal documents are kept for the period the law sets (GDPR Art. 6(1)(c), 17(3)(b)): an erasure never
 * touches an original, a receipt or other evidence, and keeps the document row. It restricts the
 * document (only afina_manage then downloads its files), blanks the copies of personal data aFina made
 * (recipient, the buyer's link, recipient checks, reasons and actors of statuses and later observations, deadline waiver reasons, notes on correction decisions) and removes
 * the bytes of visual renderings.
 */
final class SubjectData
{
    /** Shortest external id matched as a whole JSON value anywhere in stored bytes. */
    private const NEEDLE_MIN = 6;

    /** JSON keys naming a local identity besides `<type>_id`: an order snapshot names the Evolution user `customer_id`. */
    private const ID_KEYS = ['evo_user' => ['customer_id']];

    /**
     * Event and document contracts: a member `<x>_local_id` names a local identity of type x, or of the type in
     * a sibling `<x>_local_type` (a payment allocation and a document name their order `order_local_id`), within
     * the shop in a sibling `commerce_source`.
     */
    public const CONTRACTS = [PaymentContract::class, SubscriptionContract::class, DocumentContract::class];

    /** Rows listed for review per location; the rest is only counted. */
    public const REVIEW_LIMIT = 200;

    /** Largest page of {@see review()}. */
    public const REVIEW_PAGE_MAX = 500;

    /** Reviewed locations keyed by an integer, so their cursor is a number. */
    private const INT_KEYS = ['source_state', 'source_journal', 'documents'];

    /** Locations scanned for review: primary key and the JSON columns. */
    private const REVIEWED = [
        'events' => ['event_id', ['canonical_bytes']],
        'webhook_receipts' => ['id', ['body']],
        'facts' => ['fact_id', ['context']],
        'source_state' => ['id', ['last_snapshot']],
        'source_journal' => ['id', ['before', 'after']],
        'documents' => ['id', ['recipient']],
    ];

    public const LOCATIONS = ['external_refs', 'webhook_receipts', 'deliveries', 'facts', 'events', 'source_state', 'source_journal', 'documents', 'reconciliations', 'buyer_mails', 'package_mails'];

    /** @param list<string> $keep payload keys an erased event keeps */
    public function __construct(
        private array $keep = ['amount_minor', 'currency', 'status'],
        private ?Erasures $erasures = null,
        private ?string $connection = null,
        private ?DocumentFiles $files = null,
    ) {
        $this->erasures ??= new Erasures();
    }

    /**
     * `needs_review` lists, per location, rows that hold an id of the subject without a typed match: never erased,
     * only named by primary key and reason (bare_local_id, short_external_id, not_json) for an operator to check.
     * The first page is listed in key order; `next` pages on through {@see review()}, null when nothing is left.
     *
     * @return array{identifiers: list<string>, rows: array<string, list<array<string, mixed>>>, needs_review: array<string, array{rows: list<array{id: string, reason: string}>, overflow: int, next: ?string}>}
     */
    public function find(SubjectSelector $subject): array
    {
        $db = $this->db();
        [$identifiers, $rows, $locals, $externals] = $this->locate($db, $subject);
        $match = self::probes($locals, $externals);
        $review = [];

        foreach (array_keys(self::REVIEWED) as $location) {
            $review[$location] = $this->scan($db, $location, $rows[$location], $match, null, self::REVIEW_LIMIT, true);
        }

        // Opens the document without a login, so it goes into no output; that there is one is told.
        $rows['documents'] = array_map(static fn (array $r) => isset($r[BuyerLink::COLUMN]) ? [BuyerLink::COLUMN => SecretMask::MASK] + $r : $r, $rows['documents']);

        return ['identifiers' => $identifiers, 'rows' => $rows, 'needs_review' => $review];
    }

    /**
     * One page of the rows of $location to review for the subject, in primary key order after the cursor $after,
     * matched as `needs_review` is; `next` is the cursor of the following page, null at the end. Never row content.
     * Given an erasure id instead, the rows that erasure left, as kept at erase time (its refs are gone by then).
     *
     * @return array{rows: list<array{id: string, reason: string}>, next: ?string}
     */
    public function review(SubjectSelector|string $subject, string $location, ?string $after = null, int $limit = self::REVIEW_LIMIT): array
    {
        self::checkPage($location, $after);
        $db = $this->db();
        $limit = max(1, min($limit, self::REVIEW_PAGE_MAX));

        if (is_string($subject)) {
            // Entries were written in key order, so their own id keeps a numeric key's order; a cursor decided meanwhile still counts.
            $from = $after === null ? 0 : $db->table('afina_erasure_review')->where('erasure_id', $subject)->where('location', $location)->where('row_id', $after)->value('id');

            if ($from === null) {
                throw new \InvalidArgumentException('The cursor is not a review row of this erasure.');
            }

            $rows = $this->left($db, $subject, $location)->where('id', '>', $from)->orderBy('id')->limit($limit + 1)->get(['row_id', 'reason'])
                ->map(static fn ($r) => ['id' => (string) $r->row_id, 'reason' => (string) $r->reason])->all();
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);

            return ['rows' => $rows, 'next' => $more ? $rows[$limit - 1]['id'] : null];
        }

        [, $rows, $locals, $externals] = $this->locate($db, $subject);
        $page = $this->scan($db, $location, $rows[$location], self::probes($locals, $externals), $after, $limit);

        return ['rows' => $page['rows'], 'next' => $page['next']];
    }

    /**
     * The stored content of one row on the subject's review list, for an operator or assistant to decide: the reviewed
     * columns, decoded when they are JSON (an event's payload only), else as text. Null when the row is not listed.
     * Personal data by design. `version` is a hash of all an erase of the row changes: an erase decision must pass it back.
     *
     * @return ?array{id: string, reason: string, content: array<string, mixed>, version: string}
     */
    public function reviewRow(SubjectSelector|string $subject, string $location, string $id): ?array
    {
        self::checkPage($location, $id);
        $db = $this->db();

        if (is_string($subject)) {
            $reason = $this->left($db, $subject, $location)->where('row_id', $id)->value('reason');

            return $reason === null ? null : ['id' => $id, 'reason' => (string) $reason] + $this->read($db, $location, $id);
        }

        [, $rows, $locals, $externals] = $this->locate($db, $subject);
        $listed = $this->scan($db, $location, $rows[$location], self::probes($locals, $externals), null, 1, false, $id)['rows'][0] ?? null;

        return $listed === null ? null : $listed + $this->read($db, $location, $id);
    }

    /** @return array{content: array<string, mixed>, version: string} */
    private function read(DbConnection $db, string $location, string $id): array
    {
        $row = $this->stored($db, $location, $id);

        return ['content' => $this->content($location, $row), 'version' => $this->version($db, $location, $row)];
    }

    /** @return array<string, mixed> the stored row, every column, empty when it is gone */
    private function stored(DbConnection $db, string $location, string $id, bool $lock = false): array
    {
        [$key] = self::REVIEWED[$location];
        $query = $db->table('afina_' . $location)->where($key, in_array($location, self::INT_KEYS, true) ? (int) $id : $id);

        return (array) ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * Hash of everything an erase decision on the row changes: the whole stored row and the dependent rows eraseRow
     * clears (an event's deliveries; a document's statuses, deadlines, visual files and later observations). Values as strings, so drivers
     * that return numbers differently agree; dependents are locked when the row is.
     *
     * @param array<string, mixed> $row as stored()
     * @param array<string, list<mixed>>|null $scope set to the ids of the hashed dependent rows, by table
     */
    private function version(DbConnection $db, string $location, array $row, bool $lock = false, ?array &$scope = null): string
    {
        $rows = static function (Builder $q) use ($lock): array {
            return array_map(static fn ($r) => (array) $r, ($lock ? $q->lockForUpdate() : $q)->orderBy('id')->get()->all());
        };
        $dependents = [];

        if ($row !== [] && $location === 'events') {
            $dependents[] = $rows($db->table('afina_deliveries')->where('event_id', $row['event_id']));
        } elseif ($row !== [] && $location === 'documents') {
            $dependents[] = $rows($db->table('afina_document_statuses')->where('document_id', $row['id']));
            $dependents[] = DeadlineStore::installed($db) ? $rows($db->table(DeadlineStore::TABLE)->where('document_id', $row['id'])) : [];
            $dependents[] = $rows($db->table('afina_document_files')->where('document_id', $row['id'])->where('role', DocumentFile::VISUAL)->whereNull('erased_at'));
            $tables = ['statuses', 'deadlines', 'files'];
            $later = [
                'observations' => ObservationStore::installed($db) ? $rows($db->table(ObservationStore::TABLE)->where('document_id', $row['id'])) : [],
                'decisions' => $db->getSchemaBuilder()->hasTable('afina_document_correction_decisions') ? $rows(self::decisions($db, (int) $row['id'])) : [],
            ];

            // Only when there are any, so the version of every other document stays what it was.
            foreach (array_filter($later) as $table => $set) {
                $dependents[] = $set;
                $tables[] = $table;
            }
        }

        $scope = $dependents === [] ? [] : array_combine($location === 'events' ? ['deliveries'] : $tables, array_map(static fn (array $set) => array_column($set, 'id'), $dependents));

        $normal = static function (array $r): array {
            ksort($r);

            return array_map(static fn ($v) => $v === null ? null : (is_resource($v) ? (string) stream_get_contents($v, -1, 0) : (string) $v), $r);
        };

        return hash('sha256', serialize([$normal($row), array_map(static fn (array $set) => array_map($normal, $set), $dependents)]));
    }

    /** What people decided about the corrections of a document (CorrectionDecisions). */
    private static function decisions(DbConnection $db, int $documentId): Builder
    {
        return $db->table('afina_document_correction_decisions')
            ->whereIn('correction_id', static fn ($q) => $q->select('id')->from('afina_document_corrections')->where('original_id', $documentId));
    }

    /** The outstanding review rows of an erasure in one location. */
    private function left(DbConnection $db, string $erasureId, string $location): Builder
    {
        if (!$db->table('afina_erasures')->where('id', $erasureId)->exists()) {
            throw new \InvalidArgumentException('No erasure has that id.');
        }

        return $db->table('afina_erasure_review')->where('erasure_id', $erasureId)->where('location', $location)->whereNull('decision');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function content(string $location, array $row): array
    {
        $content = [];

        foreach (self::REVIEWED[$location][1] as $column) {
            $value = $row[$column] ?? null;
            $decoded = is_string($value) ? self::decode($value) : null;
            $content[$column] = $decoded === null ? (is_string($value) ? mb_scrub($value, 'UTF-8') : $value)
                : ($location === 'events' ? ($decoded['payload'] ?? null) : $decoded);
        }

        return $content;
    }

    private static function checkPage(string $location, ?string $after): void
    {
        if (!isset(self::REVIEWED[$location])) {
            throw new \InvalidArgumentException('Rows to review are in one of: ' . implode(', ', array_keys(self::REVIEWED)) . '.');
        }

        if ($after !== null && in_array($location, self::INT_KEYS, true) && preg_match('/^[0-9]{1,19}$/D', $after) !== 1) {
            throw new \InvalidArgumentException("The cursor of {$location} is a row id (a number).");
        }
    }

    /**
     * @return array{0: list<string>, 1: array<string, list<array<string, mixed>>>, 2: list<array{0: string, 1: string, 2: string}>, 3: list<array{0: ?string, 1: string}>}
     *         identifiers, the rows found per location, the local identities and the external ids
     */
    private function locate(DbConnection $db, SubjectSelector $subject): array
    {
        [$identifiers, $typed, $locals, $externals] = $this->expand($db, $subject);
        $needles = $this->needles($externals);
        $named = fn (string $table, string $key, string ...$columns) => $this->naming($db, $table, $key, $columns, $locals);
        // Receipt keys and fact references hold external ids, never a local id.
        $externalIds = array_values(array_unique(array_map(static fn (array $e) => $e[1], $externals)));

        $events = $db->table('afina_events')->where(fn (Builder $q) => $this->orLike($q, 'canonical_bytes', $needles)
            ->orWhereIn('event_id', $named('afina_events', 'event_id', 'canonical_bytes'))
            ->orWhere(function (Builder $q) use ($typed) {
                // An external id named without an entity type is no entity id of any type.
                foreach ($typed as [$type, $id]) {
                    if ($type !== null) {
                        $q->orWhere(fn (Builder $q) => $q->where('source_entity_id', $id)->where('source_entity_type', $type));
                    }
                }
            }))->get();
        $eventIds = $events->pluck('event_id')->all();

        $rows = [
            'external_refs' => collect($this->refs($db, $subject, $locals, $externals)),
            'webhook_receipts' => $db->table('afina_webhook_receipts')->where(fn (Builder $q) => $this->orLike($q, 'body', $needles)
                ->orWhereIn('id', $named('afina_webhook_receipts', 'id', 'body'))
                ->orWhereIn('dedup_key', $externalIds))->get(),
            'deliveries' => $eventIds === [] ? collect() : $db->table('afina_deliveries')->whereIn('event_id', $eventIds)->get(),
            'facts' => $db->table('afina_facts')->where(fn (Builder $q) => $this->orLike($q, 'context', $needles)
                ->orWhereIn('fact_id', $named('afina_facts', 'fact_id', 'context'))
                ->orWhereIn('receipt_id', $externalIds)->orWhereIn('evidence_ref', $externalIds)->orWhereIn('canonical_event_id', $eventIds))->get(),
            'events' => $events,
            'source_state' => $db->table('afina_source_state')->where(fn (Builder $q) => $this->orLike($q, 'last_snapshot', $needles)
                ->orWhereIn('id', $named('afina_source_state', 'id', 'last_snapshot'))
                ->orWhere(fn (Builder $q) => $this->orLocal($q, $locals)))->get(),
            'source_journal' => $db->table('afina_source_journal')->where(function (Builder $q) use ($needles, $eventIds, $locals, $named) {
                $this->orLike($q, 'before', $needles);
                $this->orLike($q, 'after', $needles);
                $q->orWhereIn('id', $named('afina_source_journal', 'id', 'before', 'after'));
                $q->orWhereIn('event_id', $eventIds);

                // Adapters key the journal `<local type>:<local id>`.
                foreach ($locals as [$type, $id, $source]) {
                    $q->orWhere(fn (Builder $q) => $q->where('aggregate_key', $type . ':' . $id)->when($source !== '', fn (Builder $q) => $q->where('source', $source)));
                }
            })->get(),
            'documents' => $this->documents($db, $locals, $needles, $named),
            'reconciliations' => collect($this->reconciliations($db, $subject, $locals, $externals)),
        ];

        $rows['buyer_mails'] = $this->buyerMails($db, $locals, $externals, $rows['documents'], $rows['source_state']);
        $rows['package_mails'] = $this->packageMails($db, $locals, $externals, $rows['source_state']);

        $rows = array_map(static fn ($set) => $set->map(static fn ($row) => (array) $row)->values()->all(), $rows);

        return [$identifiers, $rows, $locals, $externals];
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $locals
     * @param list<array{0: ?string, 1: string}> $externals
     * @return array{0: list<string>, 1: list<string>, 2: list<string>} local ids, short external ids, every probe
     */
    private static function probes(array $locals, array $externals): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $l) => $l[1], $locals), static fn (string $id) => $id !== '')));
        $short = array_values(array_unique(array_filter(array_map(static fn (array $e) => $e[1], $externals),
            static fn (string $id) => $id !== '' && mb_strlen($id) < self::NEEDLE_MIN && !str_contains($id, '@'))));
        // Text that is not valid JSON is matched on every external id, a JSON value only on the short ones.
        $all = array_filter(array_map(static fn (array $e) => $e[1], $externals), static fn (string $id) => $id !== '');

        return [$ids, $short, array_values(array_unique([...$ids, ...$all]))];
    }

    /**
     * Rows of $location not found that still hold a local id of the subject as a JSON value (string or number) under
     * any key, a short external id as a whole string value, or any id in text that is not valid JSON. An event is read
     * by its payload only: its envelope holds a schema version and other entities' ids. Scanned in key order after
     * $after: $limit rows are listed; with $count the rest is counted, else the scan stops at the first one past them.
     *
     * @param list<array<string, mixed>> $found
     * @param array{0: list<string>, 1: list<string>, 2: list<string>} $match
     * @return array{rows: list<array{id: string, reason: string}>, overflow: int, next: ?string}
     */
    private function scan(DbConnection $db, string $location, array $found, array $match, ?string $after, int $limit, bool $count = false, ?string $only = null): array
    {
        [$key, $columns] = self::REVIEWED[$location];
        [$ids, $short, $probes] = $match;
        $result = ['rows' => [], 'overflow' => 0, 'next' => null];
        $table = 'afina_' . $location;

        if ($probes === [] || ($location === 'documents' && !$db->getSchemaBuilder()->hasTable($table))) {
            return $result;
        }

        // An event decided erase stays done: its tombstone may still hold a kept amount equal to the id. Other rows are
        // blanked, so one that holds the id again is new data and is listed again.
        $known = array_flip([...array_map('strval', array_column($found, $key)), ...($location !== 'events' ? []
            : $db->table('afina_erasure_review')->where('location', $location)->where('decision', 'erase')->pluck('row_id')->map('strval')->all())]);
        $needles = [...$probes, ...array_map(static fn (string $p) => trim(json_encode($p, JSON_THROW_ON_ERROR), '"'), $probes)];
        $int = in_array($location, self::INT_KEYS, true);
        $more = false;

        $db->table($table)->select([$key, ...$columns])
            ->where(function (Builder $q) use ($table, $columns, $needles) {
                foreach ($columns as $column) {
                    $this->orContains($q, $column, $needles);
                    // Foreign JSON may spell an id with \u escapes; JCS event bytes never do.
                    if ($table . '.' . $column !== 'afina_events.canonical_bytes') {
                        $this->orContains($q, $column, ['\\u']);
                    }
                }
            })
            ->when($after !== null, fn (Builder $q) => $q->where($key, '>', $int ? (int) $after : $after))
            ->when($only !== null, fn (Builder $q) => $q->where($key, $int ? (int) $only : $only))
            ->chunkById(500, function ($chunk) use (&$result, &$more, $location, $key, $columns, $known, $ids, $short, $probes, $limit, $count) {
                foreach ($chunk as $row) {
                    $id = (string) $row->{$key};
                    if (isset($known[$id])) {
                        continue;
                    }

                    foreach ($columns as $column) {
                        $reason = is_string($row->{$column}) ? self::uncertain($row->{$column}, $location === 'events', $ids, $short, $probes) : null;
                        if ($reason !== null) {
                            if (count($result['rows']) < $limit) {
                                $result['rows'][] = ['id' => $id, 'reason' => $reason];
                            } elseif ($count) {
                                $result['overflow']++;
                            } else {
                                $more = true;

                                return false;
                            }
                            break;
                        }
                    }
                }
            }, $key);

        if ($more || $result['overflow'] > 0) {
            $result['next'] = $result['rows'][count($result['rows']) - 1]['id'];
        }

        return $result;
    }

    /**
     * @param list<string> $ids local ids
     * @param list<string> $short short external ids
     * @param list<string> $probes both
     */
    private static function uncertain(string $text, bool $payloadOnly, array $ids, array $short, array $probes): ?string
    {
        try {
            $node = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            foreach ($probes as $probe) {
                if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($probe, '/') . '(?![A-Za-z0-9_])/', $text) === 1) {
                    return 'not_json';
                }
            }

            return null;
        }

        $node = $payloadOnly ? ($node['payload'] ?? null) : $node;
        $reason = null;
        $walk = static function (mixed $value) use (&$walk, &$reason, $ids, $short): void {
            if (is_array($value)) {
                foreach ($value as $v) {
                    $walk($v);
                }
            } elseif ($reason === null && (is_string($value) || is_int($value)) && in_array((string) $value, $ids, true)) {
                $reason = 'bare_local_id';
            } elseif ($reason === null && is_float($value) && is_finite($value) && floor($value) === $value) {
                // A whole-number decimal (42.0) names the id; past 2^53 it may also match a neighbouring id, which only adds a row to review.
                foreach ($ids as $id) {
                    if (ctype_digit($id) && (float) $id === $value) {
                        $reason = 'bare_local_id';
                        break;
                    }
                }
            } elseif ($reason === null && is_string($value) && in_array($value, $short, true)) {
                $reason = 'short_external_id';
            }
        };
        $walk($node);

        return $reason;
    }

    /** @return array<string, int> rows per location */
    public function counts(SubjectSelector $subject): array
    {
        return array_map('count', $this->find($subject)['rows']);
    }

    /**
     * Everything held about the subject, one list per location. Personal data by design:
     * hand it only to the subject.
     *
     * @return array<string, mixed>
     */
    public function export(SubjectSelector $subject): array
    {
        $found = $this->find($subject);

        return ['exported_at' => Carbon::now()->toIso8601String(), 'identifiers' => $found['identifiers'], 'locations' => $found['rows'], 'needs_review' => $found['needs_review']];
    }

    /** @return array{erasure_id: string, summary: array<string, int>, needs_review: array<string, array{rows: list<array{id: string, reason: string}>, overflow: int, next: ?string}>} */
    public function erase(SubjectSelector $subject, string $actorId, string $reason): array
    {
        $actorId = trim($actorId);
        $reason = trim($reason);

        if ($actorId === '' || $reason === '') {
            throw new \InvalidArgumentException('Erasure needs an actor and a reason.');
        }

        $removed = [];
        $lateMails = static fn () => null;
        $erasedAt = PHP_INT_MAX;
        $result = $this->db()->transaction(function (DbConnection $db) use ($subject, $actorId, $reason, &$removed, &$lateMails, &$erasedAt) {
            [$identifiers, $rows, $locals, $externals] = $this->locate($db, $subject);
            // Not one about an order placed after the marks: the buyer ordered again.
            $lateMails = function () use ($db, $locals, $externals, $rows, &$erasedAt): void {
                BuyerMails::forget($db, $this->buyerMails($db, $locals, $externals, collect($rows['documents']), collect($rows['source_state']))
                    ->reject(static fn (object $row) => (int) ($row->ordered_ts ?? 0) > $erasedAt)->pluck('id')->all());
                PackageMails::clear($db, $this->packageMails($db, $locals, $externals, collect($rows['source_state']))->pluck('id')->all());
            };
            $match = self::probes($locals, $externals);
            $left = [];
            $review = [];

            foreach (array_keys(self::REVIEWED) as $location) {
                $left[$location] = $this->scan($db, $location, $rows[$location], $match, null, PHP_INT_MAX)['rows'];
                $first = array_slice($left[$location], 0, self::REVIEW_LIMIT);
                $overflow = count($left[$location]) - count($first);
                $review[$location] = ['rows' => $first, 'overflow' => $overflow, 'next' => $overflow > 0 ? $first[self::REVIEW_LIMIT - 1]['id'] : null];
            }

            $now = Carbon::now();
            $summary = array_fill_keys(self::LOCATIONS, 0);

            $erasureId = (string) Str::uuid();

            foreach (array_keys(self::REVIEWED) as $location) {
                foreach ($rows[$location] as $row) {
                    $summary[$location] += $this->eraseRow($db, $location, $row, $now, $removed);
                }
            }
            $summary['deliveries'] = $this->eraseDeliveries($db, array_column($rows['events'], 'event_id'), $now);

            foreach ($rows['external_refs'] as $ref) {
                $summary['external_refs'] += $db->table('afina_external_refs')->where('id', $ref['id'])->delete();
            }

            foreach (array_column($rows['reconciliations'], 'id') as $id) {
                foreach ([ReconciliationQueries::OBSERVATIONS, ReconciliationQueries::BASELINES, ReconciliationQueries::LOG, ReconciliationQueries::REVIEWS] as $table) {
                    $db->table($table)->where('reconciliation_id', $id)->delete();
                }

                $summary['reconciliations'] += $db->table(ReconciliationQueries::RECORDS)->where('id', $id)->delete();
            }

            BuyerMails::forget($db, array_column($rows['buyer_mails'], 'id'));
            $summary['buyer_mails'] = count($rows['buyer_mails']);
            PackageMails::clear($db, array_column($rows['package_mails'], 'id'));
            $summary['package_mails'] = count($rows['package_mails']);

            $rows['unlinked'] = $this->unlinked($db, $subject, $rows);

            if ($rows['unlinked'] !== []) {
                $db->table(UnlinkedEntities::TABLE)->whereIn('id', array_column($rows['unlinked'], 'id'))->delete();
            }

            $db->table('afina_erasures')->insert([
                'id' => $erasureId, 'actor_id' => mb_substr($actorId, 0, 64), 'reason' => mb_substr($reason, 0, 255),
                'summary' => json_encode($summary, JSON_THROW_ON_ERROR), 'needs_review' => json_encode($review, JSON_THROW_ON_ERROR), 'created_at' => $now,
            ]);
            $entries = [];
            foreach ($left as $location => $list) {
                foreach ($list as $row) {
                    $entries[] = ['erasure_id' => $erasureId, 'location' => $location, 'row_id' => $row['id'], 'reason' => $row['reason']];
                }
            }
            foreach (array_chunk($entries, 200) as $chunk) {
                $db->table('afina_erasure_review')->insert($chunk);
            }
            // Its orders, so that no e-mail about one is decided later. Not those of package_mails: a gift may be about somebody else's order.
            $typed = [...$locals, ...array_map(static fn (array $r) => [(string) $r['local_type'], (string) $r['local_id'], (string) $r['source']], [...$rows['source_state'], ...$rows['buyer_mails']])];
            ManualMoney::forget($db, array_column(array_filter($typed, static fn (array $l) => $l[0] === 'order' && in_array($l[2], ['', OrderMapper::SOURCE], true)), 1));
            $this->erasures->remember($erasureId, [...$identifiers, ...array_map(static fn (array $l) => Erasures::local(...$l), $typed), ...$this->entities($subject, $rows)], ...$this->scopedExternals($subject, $rows));
            $erasedAt = Carbon::now()->getTimestamp();

            return ['erasure_id' => $erasureId, 'summary' => $summary, 'needs_review' => $review];
        });

        // An e-mail decided before the marks were committed was not among the rows; BuyerMails looks for marks after it writes.
        $this->db()->transactionLevel() > 0 ? $this->db()->afterCommit($lateMails) : $lateMails();
        $this->deleteFiles($removed);

        return $result;
    }

    /**
     * Records the decision on one row an erasure left for review: `erase` erases that row as the erasure erased its
     * typed matches (the erasure already marked the subject's identifiers), `keep` leaves it. Both need an actor and a
     * reason; a decided row is listed no more and cannot be decided again. `erase` needs the `version` reviewRow gave
     * and is refused when the row changed since; `keep` checks a version only when one is given.
     *
     * @return array{erasure_id: string, location: string, id: string, decision: string, decided_at: string}
     */
    public function decide(string $erasureId, string $location, string $id, string $decision, string $actorId, string $reason, ?string $version = null): array
    {
        $actorId = trim($actorId);
        $version = trim((string) $version);
        $reason = trim($reason);

        if (!in_array($decision, ['erase', 'keep'], true)) {
            throw new \InvalidArgumentException('A decision is erase or keep.');
        }

        if ($actorId === '' || $reason === '') {
            throw new \InvalidArgumentException('A decision needs an actor and a reason.');
        }

        if ($decision === 'erase' && $version === '') {
            throw new \InvalidArgumentException('An erase decision needs the version of the row as read: read the row first.');
        }

        self::checkPage($location, $id);
        $removed = [];
        $now = Carbon::now();

        $this->db()->transaction(function (DbConnection $db) use ($erasureId, $location, $id, $decision, $actorId, $reason, $version, $now, &$removed) {
            // The conditional update claims the row, so two decisions cannot both apply.
            $claimed = $this->left($db, $erasureId, $location)->where('row_id', $id)->update([
                'decision' => $decision, 'decision_reason' => mb_substr($reason, 0, 255), 'decided_by' => mb_substr($actorId, 0, 64), 'decided_at' => $now,
            ]);

            if ($claimed !== 1) {
                throw new \InvalidArgumentException('That row is not an outstanding review row of this erasure.');
            }

            // Checked under the row lock, so what is erased is what the reviewer read.
            // Only the dependent rows hashed here are erased: one inserted after this check was never reviewed.
            $scope = null;
            if ($version !== '' && !hash_equals($this->version($db, $location, $this->stored($db, $location, $id, true), true, $scope), $version)) {
                throw new \InvalidArgumentException('That row changed since it was read; read it again.');
            }

            if ($decision === 'erase') {
                [$key] = self::REVIEWED[$location];
                $row = $db->table('afina_' . $location)->where($key, in_array($location, self::INT_KEYS, true) ? (int) $id : $id)->first();

                if ($row !== null) {
                    $this->eraseRow($db, $location, (array) $row, $now, $removed, $scope);
                    $location === 'events' && $this->eraseDeliveries($db, [$id], $now, $scope['deliveries'] ?? null);
                }
            }
        });

        $this->deleteFiles($removed);

        return ['erasure_id' => $erasureId, 'location' => $location, 'id' => $id, 'decision' => $decision, 'decided_at' => $now->toIso8601String()];
    }

    /**
     * Erases the personal data of one row of a reviewed location; documents are restricted and their renderings
     * queued in $removed.
     *
     * @param array<string, mixed> $row
     * @param list<DocumentFile> $removed
     * @param array<string, list<mixed>>|null $scope the dependent rows to erase, by table, as version() set it; null for all
     * @return int rows changed
     */
    private function eraseRow(DbConnection $db, string $location, array $row, Carbon $now, array &$removed, ?array $scope = null): int
    {
        switch ($location) {
            case 'events':
                if ($row['erased_at'] !== null) {
                    return 0;
                }
                $this->tombstone($db, $row, $now);

                return 1;
            case 'webhook_receipts':
                return $db->table('afina_webhook_receipts')->where('id', $row['id'])->update([
                    'body' => null, 'body_hash' => WebhookReceipts::erasedHash((string) $row['id']), 'stored_body_hash' => null, 'reason' => null, 'updated_at' => $now,
                ]);
            case 'facts':
                return $db->table('afina_facts')->where('fact_id', $row['fact_id'])
                    ->update(['context' => null, 'conflict' => null, 'evidence_ref' => '', 'updated_at' => $now]);
            case 'source_state':
                return $db->table('afina_source_state')->where('id', $row['id'])->update(['last_snapshot' => null, 'updated_at' => $now]);
            case 'source_journal':
                return $db->table('afina_source_journal')->where('id', $row['id'])->update(['before' => null, 'after' => null]);
            case 'documents':
                $removed = [...$removed, ...$this->restrict($db, $row, $now, $scope)];

                return 1;
        }

        throw new \LogicException("No erasure for {$location}.");
    }

    /**
     * @param list<string> $eventIds
     * @param list<mixed>|null $ids only these delivery rows; null for all of the events
     */
    private function eraseDeliveries(DbConnection $db, array $eventIds, Carbon $now, ?array $ids = null): int
    {
        return $eventIds === [] || $ids === [] ? 0 : $db->table('afina_deliveries')->whereIn('event_id', $eventIds)->when($ids !== null, fn (Builder $q) => $q->whereIn('id', $ids))
            ->update(['remote_receipt' => null, 'last_error' => null, 'remedy' => null, 'error_code' => null, 'park_reason' => null, 'updated_at' => $now]);
    }

    /** @param list<DocumentFile> $removed */
    private function deleteFiles(array $removed): void
    {
        // After the outermost commit: a rollback must not leave rows pointing at removed bytes.
        $delete = function () use ($removed): void {
            foreach ($removed as $file) {
                ($this->files ?? Container::getInstance()->make(DocumentFiles::class))->deleteUnreferenced($this->db(), $file);
            }
        };
        $this->db()->transactionLevel() > 0 ? $this->db()->afterCommit($delete) : $delete();
    }

    /**
     * Legal documents of the subject: linked to an order that is one of its local identities (type, id and,
     * when known, the shop; an external id equal to an order id is not that order), or naming it as the recipient.
     *
     * @param list<array{0: string, 1: string, 2: string}> $locals
     * @param list<string> $needles
     */
    private function documents(DbConnection $db, array $locals, array $needles, \Closure $named): \Illuminate\Support\Collection
    {
        if (!$db->getSchemaBuilder()->hasTable('afina_documents')) {
            return collect();
        }

        $linked = $db->table('afina_document_links')->where('type', 'order')->where(fn (Builder $q) => $this->orLocal($q, $locals, 'target_id'))->select('document_id');

        return $db->table('afina_documents')->where(fn (Builder $q) => $this->orLike($q, 'recipient', $needles)->orWhereIn('id', $named('afina_documents', 'id', 'recipient'))
            ->when($locals !== [], fn (Builder $q) => $q->orWhereIn('id', $linked)))->orderBy('id')->get();
    }

    /**
     * The e-mails to the subject: about one of its orders or documents, or to an address it is named by.
     *
     * @param list<array{0: string, 1: string, 2: string}> $locals
     * @param list<array{0: ?string, 1: string}> $externals
     * @param \Illuminate\Support\Collection<int, object|array<string, mixed>> $documents
     * @param \Illuminate\Support\Collection<int, object|array<string, mixed>> $states copies of its orders, also those found by the customer they name
     */
    private function buyerMails(DbConnection $db, array $locals, array $externals, \Illuminate\Support\Collection $documents, \Illuminate\Support\Collection $states): \Illuminate\Support\Collection
    {
        if (!$db->getSchemaBuilder()->hasTable(BuyerMails::TABLE)) {
            return collect();
        }

        $locals = self::withOrders($locals, $states);
        $hashes = $this->addressHashes($externals);
        $rows = $db->table(BuyerMails::TABLE)->where(fn (Builder $q) => $this->orLocal($q->whereIn('occasion', $documents->pluck('uuid')->all())->orWhereIn('address_hash', $hashes), $locals))
            ->orderBy('id')->get()->keyBy('id');

        // One sent again has no address until it is claimed, but what a person wrote.
        for ($new = $rows; $new->isNotEmpty() && $db->getSchemaBuilder()->hasColumn(BuyerMails::TABLE, 'resend_of'); $rows = $rows->union($new)) {
            $new = $new->pluck('uuid')->chunk(500)->flatMap(static fn ($ids) => $db->table(BuyerMails::TABLE)->whereIn('resend_of', $ids->all())->get())->keyBy('id')->diffKeys($rows);
        }

        return $rows->sortKeys()->values()->map(static function (object $row) {
                unset($row->token, $row->address_hash);

                return $row;
            });
    }

    /**
     * The e-mails of other packages to the subject or about one of its orders. What names somebody else is left out: the
     * address of another person an e-mail about its order went to, and the order of the buyer who named it as a recipient.
     *
     * @param list<array{0: string, 1: string, 2: string}> $locals
     * @param list<array{0: ?string, 1: string}> $externals
     * @param \Illuminate\Support\Collection<int, object|array<string, mixed>> $states copies of its orders
     */
    private function packageMails(DbConnection $db, array $locals, array $externals, \Illuminate\Support\Collection $states): \Illuminate\Support\Collection
    {
        if (!$db->getSchemaBuilder()->hasTable(PackageMails::TABLE)) {
            return collect();
        }

        $locals = self::withOrders($locals, $states);
        $hashes = $this->addressHashes($externals);

        return $db->table(PackageMails::TABLE)->where(fn (Builder $q) => $this->orLocal($q->whereIn('address_hash', $hashes), $locals))->orderBy('id')->get()
            ->map(static function (object $row) use ($locals, $hashes) {
                $own = $row->address_hash !== null && in_array($row->address_hash, $hashes, true);
                $about = array_filter($locals, static fn (array $l) => $l[0] === $row->local_type && $l[1] === $row->local_id && in_array($l[2], ['', $row->source], true)) !== [];

                // The audience does not tell whose address it is: a member may be somebody else than who placed the order.
                if (!$own) {
                    $row->address_masked = null;
                }

                if (!$about && ($row->audience === PackageMail::RECIPIENT || ($row->local_id !== null && $row->audience !== PackageMail::BUYER))) {
                    $row->source = $row->local_type = $row->local_id = $row->reference = null;
                }

                unset($row->address_hash, $row->order_hash, $row->any_order_hash);

                return $row;
            });
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $locals
     * @param \Illuminate\Support\Collection<int, object|array<string, mixed>> $states
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function withOrders(array $locals, \Illuminate\Support\Collection $states): array
    {
        foreach ($states as $state) {
            $state = (array) $state;
            $locals[] = [(string) $state['local_type'], (string) $state['local_id'], (string) $state['source']];
        }

        return $locals;
    }

    /**
     * @param list<array{0: ?string, 1: string}> $externals
     * @return list<string> what the ledgers of e-mails keep of the e-mail addresses among them
     */
    private function addressHashes(array $externals): array
    {
        $emails = array_filter(array_map(static fn (array $e) => Erasures::normalize($e[1]), $externals), Erasures::isEmail(...));

        try {
            return array_map($this->erasures->hash(...), array_values(array_unique($emails)));
        } catch (ErasurePepperException) {
            return []; // no address was kept without a pepper
        }
    }

    /**
     * Restricts one document and blanks aFina's copies of personal data; the files are evidence and stay,
     * except visual renderings.
     *
     * @param array<string, mixed> $document
     * @param array<string, list<mixed>>|null $scope only these dependent rows, by table (statuses, deadlines, files, observations, decisions); null for all
     * @return list<DocumentFile> renderings whose bytes no other file row still needs
     */
    private function restrict(DbConnection $db, array $document, Carbon $now, ?array $scope = null): array
    {
        $only = static fn (Builder $q, string $table) => $scope === null ? $q : $q->whereIn('id', $scope[$table] ?? []);
        $db->table('afina_documents')->where('id', $document['id'])
            ->update(['recipient' => null, 'checks' => null, 'restricted_at' => $document['restricted_at'] ?? $now, 'updated_at' => $now]
                + (array_key_exists(BuyerLink::COLUMN, $document) ? [BuyerLink::COLUMN => null] : []));
        $only($db->table('afina_document_statuses')->where('document_id', $document['id']), 'statuses')->update(['reason' => null, 'actor' => null]);
        $scope === null ? DeadlineStore::forget($db, (int) $document['id'])
            : (DeadlineStore::installed($db) && $only($db->table(DeadlineStore::TABLE)->where('document_id', $document['id']), 'deadlines')->update(['waive_reason' => null]));
        // What a person wrote about its duties (ref = document id, kind and end) is personal data like a waiver's reason.
        ($scope === null || ($scope['deadlines'] ?? []) !== []) && $db->getSchemaBuilder()->hasTable('afina_obligation_marks')
            && $db->table('afina_obligation_marks')->where('source', 'deadlines')->where('ref', 'like', $document['uuid'] . ':%')->update(['reason' => null, 'evidence' => null, 'reopen_reason' => null]);
        ObservationStore::installed($db) && $only($db->table(ObservationStore::TABLE)->where('document_id', $document['id']), 'observations')->update(['reason' => null, 'actor' => null]);
        $db->getSchemaBuilder()->hasTable('afina_document_correction_decisions') && $only(self::decisions($db, (int) $document['id']), 'decisions')->update(['note' => null]);
        $visuals = $only($db->table('afina_document_files')->where('document_id', $document['id'])->where('role', DocumentFile::VISUAL)->whereNull('erased_at'), 'files')->get();
        $removed = [];

        foreach ($visuals as $file) {
            $db->table('afina_document_files')->where('id', $file->id)->update(['erased_at' => $now]);

            // Content-addressed: the same bytes may be another document's file.
            if (!$db->table('afina_document_files')->where('path', $file->path)->where('disk', $file->disk)->whereNull('erased_at')->exists()) {
                $removed[] = new DocumentFile($file->role, $file->mime, $file->sha256, (int) $file->size, $file->disk, $file->path);
            }
        }

        return $removed;
    }

    /** @param array<string, mixed> $row */
    private function tombstone(DbConnection $db, array $row, Carbon $now): void
    {
        $event = IntegrationEvent::fromJson($row['canonical_bytes']);
        $kept = array_intersect_key($event->payload, array_flip($this->keep));
        $redactions = array_map(static fn ($key) => ['path' => '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key), 'method' => 'drop'],
            array_keys(array_diff_key($event->payload, $kept)));
        $tombstone = $event->withPayload($kept);
        $bytes = $tombstone->toJson();

        $db->table('afina_events')->where('event_id', $row['event_id'])->update([
            'payload' => Jcs::encode($tombstone->toArray()['payload']),
            'payload_hash' => EventValidator::payloadHash($kept),
            'redactions' => json_encode($redactions, JSON_THROW_ON_ERROR),
            'canonical_bytes' => $bytes,
            'canonical_hash' => 'sha256:' . hash('sha256', $bytes),
            'erased_at' => $now,
        ]);
    }

    /**
     * @return array{0: list<string>, 1: list<array{0: ?string, 1: string}>, 2: list<array{0: string, 1: string, 2: string}>, 3: list<array{0: ?string, 1: string}>}
     *         identifiers, those with an entity type, the local identities (named by the subject or bound to it by a reference) with
     *         their source, '' when unknown, and the external ids with their entity type (null when the subject named them)
     */
    private function expand(DbConnection $db, SubjectSelector $subject): array
    {
        $locals = array_map(static fn (array $l) => [(string) $l['type'], (string) $l['id'], (string) ($l['source'] ?? '')], $subject->locals);
        $externals = array_map(static fn (string $e) => [null, $e], $subject->externals);
        $typed = [...array_map(static fn (array $l) => [$l[0], $l[1]], $locals), ...$externals];

        foreach ($this->refs($db, $subject) as $ref) {
            $locals[] = [(string) $ref['local_type'], (string) $ref['local_id'], (string) $ref['source']];
            $externals[] = [(string) $ref['entity_type'], (string) $ref['external_id']];
            $typed[] = [$ref['local_type'], (string) $ref['local_id']];
            $typed[] = [$ref['entity_type'], (string) $ref['external_id']];
        }

        $identifiers = array_values(array_unique(array_map(static fn (array $t) => $t[1], $typed)));

        return [$identifiers, $typed, $locals, $externals];
    }

    /**
     * The external ids, with their connection, that name the subject itself: refs bound to one of its local identities
     * or external ids (not a ref of another entity type that shares a local id), and receipts keyed by those ids.
     *
     * @param array<string, list<array<string, mixed>>> $rows
     * @return array{0: list<array{0: string, 1: string}>, 1: list<array{0: string, 1: string}>} those nobody knows the
     *         entity of, and those entities() has
     */
    private function scopedExternals(SubjectSelector $subject, array $rows): array
    {
        $own = $this->ownRefs($subject, $rows);
        $externals = [...$subject->externals, ...array_map(static fn (array $r) => (string) $r['external_id'], $own)];

        $known = [
            ...array_map(static fn (array $r) => [(string) $r['connection_id'], (string) $r['external_id']], $own),
            ...array_map(static fn (array $r) => [(string) $r['connection_id'], (string) $r['stable_id']], [...$rows['reconciliations'], ...$rows['unlinked']]),
        ];
        $receipts = array_map(static fn (array $r) => [(string) $r['connection_id'], (string) $r['dedup_key']],
            array_filter($rows['webhook_receipts'], static fn (array $r) => in_array((string) $r['dedup_key'], $externals, true)));

        return [array_values(array_filter($receipts, static fn (array $one) => !in_array($one, $known, true))), $known];
    }

    /**
     * The external entities that are the subject itself, so that no reconciliation records them again. A reference does
     * not know the organization, and not always the environment: it keeps the id out of every one it may mean.
     *
     * @param array<string, list<array<string, mixed>>> $rows
     * @return list<string>
     */
    private function entities(SubjectSelector $subject, array $rows): array
    {
        return [
            ...array_map(static fn (array $r) => Erasures::entity((string) $r['provider'], (string) $r['connection_id'], (string) $r['entity_type'], (string) $r['external_id'],
                in_array($r['environment'], ['live', 'test'], true) ? $r['environment'] : null), $this->ownRefs($subject, $rows)),
            ...array_map(static fn (array $r) => Erasures::entity((string) $r['provider'], (string) $r['connection_id'], (string) $r['entity_type'], (string) $r['stable_id'],
                (string) $r['environment'], (string) $r['organization']), [...$rows['reconciliations'], ...$rows['unlinked']]),
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $rows
     * @return list<array<string, mixed>>
     */
    private function ownRefs(SubjectSelector $subject, array $rows): array
    {
        return array_values(array_filter($rows['external_refs'], static fn (array $r) => in_array((string) $r['external_id'], $subject->externals, true)
            || array_filter($subject->locals, static fn (array $l) => $l['type'] === (string) $r['local_type'] && $l['id'] === (string) $r['local_id']) !== []));
    }

    /**
     * Refs of the subject; with the expanded identities also the refs bound to one of them, matched with its type
     * (an order sharing a customer's id is another entity).
     *
     * @param list<array{0: string, 1: string, 2?: string}> $locals
     * @param list<array{0: ?string, 1: string}> $externals entity type null: any
     * @return list<array<string, mixed>>
     */
    private function refs(DbConnection $db, SubjectSelector $subject, array $locals = [], array $externals = []): array
    {
        $query = $db->table('afina_external_refs')->where(function (Builder $q) use ($subject, $locals, $externals) {
            foreach ($subject->locals as $l) {
                $q->orWhere(fn (Builder $q) => $q->where('local_type', $l['type'])->where('local_id', $l['id']));
            }

            if ($subject->externals !== []) {
                $q->orWhereIn('external_id', $subject->externals);
            }

            foreach ($locals as $l) {
                $q->orWhere(fn (Builder $q) => $q->where('local_type', $l[0])->where('local_id', $l[1]));
            }

            foreach ($externals as [$type, $id]) {
                $q->orWhere(fn (Builder $q) => $q->where('external_id', $id)->when($type !== null, fn (Builder $q) => $q->where('entity_type', $type)));
            }
        });

        if ($subject->provider !== '') {
            $query->where('provider', $subject->provider);
        }

        return $query->get()->map(static fn ($r) => (array) $r)->all();
    }

    /**
     * Reconciliation records of the subject itself, matched with its type like refs().
     *
     * @param list<array{0: string, 1: string, 2?: string}> $locals
     * @param list<array{0: ?string, 1: string}> $externals entity type null: any
     * @return list<array<string, mixed>>
     */
    private function reconciliations(DbConnection $db, SubjectSelector $subject, array $locals, array $externals): array
    {
        if (($locals === [] && $externals === []) || !$db->getSchemaBuilder()->hasTable(ReconciliationQueries::RECORDS)) {
            return [];
        }

        return $db->table(ReconciliationQueries::RECORDS)->where(function (Builder $q) use ($locals, $externals) {
            foreach ($locals as $l) {
                $q->orWhere(fn (Builder $q) => $q->where('local_type', $l[0])->where('local_id', $l[1])->when(($l[2] ?? '') !== '', fn (Builder $q) => $q->where('local_source', $l[2])));
            }

            foreach ($externals as [$type, $id]) {
                $q->orWhere(fn (Builder $q) => $q->where('stable_id', $id)->when($type !== null, fn (Builder $q) => $q->where('entity_type', $type)));
            }
        })->when($subject->provider !== '', fn (Builder $q) => $q->where('provider', $subject->provider))->get()->map(static fn ($r) => (array) $r)->all();
    }

    /**
     * Entities of the subject itself that wait for their local link: those it names, and those of its references.
     *
     * @param array<string, list<array<string, mixed>>> $rows
     * @return list<array<string, mixed>>
     */
    private function unlinked(DbConnection $db, SubjectSelector $subject, array $rows): array
    {
        $own = $this->ownRefs($subject, $rows);
        $records = array_column($rows['reconciliations'], 'identity_hash');

        if (($own === [] && $records === [] && $subject->externals === []) || !$db->getSchemaBuilder()->hasTable(UnlinkedEntities::TABLE)) {
            return [];
        }

        return $db->table(UnlinkedEntities::TABLE)->where(function (Builder $q) use ($subject, $own, $records) {
            $q->whereIn('identity_hash', $records)->orWhere(fn (Builder $q) => $q->whereIn('stable_id', $subject->externals)
                ->when($subject->provider !== '', fn (Builder $q) => $q->where('provider', $subject->provider)));

            foreach ($own as $r) {
                $q->orWhere(fn (Builder $q) => $q->where(['provider' => $r['provider'], 'connection_id' => $r['connection_id'], 'entity_type' => $r['entity_type'], 'stable_id' => $r['external_id']])
                    ->when(in_array($r['environment'], ['live', 'test'], true), fn (Builder $q) => $q->where('environment', $r['environment'])));
            }
        })->get()->map(static fn ($r) => (array) $r)->all();
    }

    /**
     * External ids as JSON-encoded string values: a whole value matches, a longer one containing it does not.
     * Ids shorter than NEEDLE_MIN match nothing here (a "1" is any quantity). Local ids are matched by naming().
     *
     * @param list<array{0: ?string, 1: string}> $externals
     * @return list<string>
     */
    private function needles(array $externals): array
    {
        $needles = [];

        foreach ($externals as [, $id]) {
            if (mb_strlen($id) >= self::NEEDLE_MIN || str_contains($id, '@')) {
                $needles[] = Jcs::encode($id);
                $needles[] = json_encode($id, JSON_THROW_ON_ERROR);
            }
        }

        return array_values(array_unique($needles));
    }

    /**
     * Primary keys of the rows whose JSON in one of the columns names a local identity under one of its id keys.
     * LIKE on the quoted id and key only narrows the candidates; each is decoded and compared exactly, so
     * `"customer_id":"4 2"` is not customer 42. A candidate that is not valid JSON names no local identity.
     *
     * @param list<string> $columns
     * @param list<array{0: string, 1: string, 2: string}> $locals
     * @return list<int|string>
     */
    private function naming(DbConnection $db, string $table, string $key, array $columns, array $locals): array
    {
        if ($locals === [] || ($table === 'afina_documents' && !$db->getSchemaBuilder()->hasTable($table))) {
            return [];
        }

        $candidates = $db->table($table)->select([$key, ...$columns])->where(function (Builder $q) use ($table, $columns, $locals) {
            foreach ($columns as $column) {
                // Foreign JSON may spell a key or id with \u escapes that no needle matches; only JCS columns never do.
                if ($table . '.' . $column !== 'afina_events.canonical_bytes') {
                    $this->orContains($q, $column, ['\\u']);
                }
                foreach ($locals as [$type, $id]) {
                    $q->orWhere(fn (Builder $q) => $q
                        ->where(fn (Builder $q) => $this->orContains($q, $column, [Jcs::encode($id), json_encode($id, JSON_THROW_ON_ERROR)]))
                        ->where(fn (Builder $q) => $this->orContains($q, $column, array_map(static fn (string $k) => Jcs::encode($k), self::idKeys($type)))));
                }
            }
        })->get();

        $keys = [];
        foreach ($candidates as $row) {
            foreach ($columns as $column) {
                if (is_string($row->{$column}) && self::namesLocal(self::decode($row->{$column}), $locals)) {
                    $keys[] = $row->{$key};
                    break;
                }
            }
        }

        return $keys;
    }

    /** @return list<string> JSON keys that may hold the id of a local identity of the type, some only with a matching `<x>_local_type` */
    private static function idKeys(string $type): array
    {
        return array_values(array_unique([$type . '_id', ...(self::ID_KEYS[$type] ?? []), ...array_map(static fn (string $x) => $x . '_local_id', self::localPrefixes())]));
    }

    /** @param array<array-key, mixed> $object the JSON object holding the key */
    private static function isIdKey(string $key, string $type, string $source, array $object): bool
    {
        // Order 77 of another shop is another order.
        $shop = $object['commerce_source'] ?? '';
        if ($source !== '' && is_string($shop) && $shop !== '' && $shop !== $source) {
            return false;
        }

        if ($key === $type . '_id' || in_array($key, self::ID_KEYS[$type] ?? [], true)) {
            return true;
        }

        $prefix = str_ends_with($key, '_local_id') ? substr($key, 0, -strlen('_local_id')) : '';
        if (!in_array($prefix, self::localPrefixes(), true)) {
            return false;
        }

        $named = $object[$prefix . '_local_type'] ?? '';

        return is_string($named) && $named !== '' ? $named === $type : $prefix === $type;
    }

    /** @return list<string> the x of every `<x>_local_id` member of the CONTRACTS */
    public static function localPrefixes(): array
    {
        static $prefixes = null;

        if ($prefixes === null) {
            $members = [];
            foreach (self::CONTRACTS as $class) {
                $constants = (new \ReflectionClass($class))->getConstants();
                array_walk_recursive($constants, static function ($v) use (&$members) {
                    $members[] = $v;
                });
            }
            $prefixes = [];
            foreach ($members as $member) {
                if (is_string($member) && preg_match('/^([a-z][a-z0-9_]*)_local_id$/D', $member, $m)) {
                    $prefixes[] = $m[1];
                }
            }
            $prefixes = array_values(array_unique($prefixes));
        }

        return $prefixes;
    }

    /**
     * Whether a decoded JSON value, at any depth, holds one of the local ids as a string under an id key of its type.
     *
     * @internal
     * @param list<array{0: string, 1: string, 2?: string}> $locals type, id and, when known, the source
     */
    public static function namesLocal(mixed $node, array $locals): bool
    {
        if (!is_array($node)) {
            return false;
        }

        foreach ($node as $key => $value) {
            if (!is_string($value)) {
                if (self::namesLocal($value, $locals)) {
                    return true;
                }
                continue;
            }

            foreach ($locals as $local) {
                if (is_string($key) && $value === $local[1] && self::isIdKey($key, $local[0], $local[2] ?? '', $node)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function decode(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Rows of one of the local identities: type, id and, when known, the source.
     *
     * @param list<array{0: string, 1: string, 2: string}> $locals
     */
    private function orLocal(Builder $q, array $locals, string $idColumn = 'local_id'): Builder
    {
        foreach ($locals as [$type, $id, $source]) {
            $q->orWhere(fn (Builder $q) => $q->where($idColumn, $id)->where('local_type', $type)->when($source !== '', fn (Builder $q) => $q->where('source', $source)));
        }

        return $q;
    }

    /** @param list<string> $needles */
    private function orLike(Builder $q, string $column, array $needles): Builder
    {
        // Without a needle the group must still hold a condition, or an otherwise empty one matches every row.
        if ($needles === []) {
            $q->orWhereRaw('1 = 0');
        }

        return $this->orContains($q, $column, $needles);
    }

    /** @param list<string> $needles */
    private function orContains(Builder $q, string $column, array $needles): Builder
    {
        $wrapped = $q->getGrammar()->wrap($column);
        // PostgreSQL has no LIKE for json columns; their text keeps the stored bytes.
        $pg = $q->getConnection()->getDriverName() === 'pgsql';
        $text = $pg ? "cast({$wrapped} as text)" : $wrapped;

        foreach (array_unique($needles) as $needle) {
            // PostgreSQL LIKE is case-sensitive: identifiers stay exact there, emails match in any case as erasure marks do.
            $decoded = json_decode($needle);
            $like = $pg && is_string($decoded) && Erasures::isEmail($decoded) ? 'ILIKE' : 'LIKE';
            $q->orWhereRaw($text . " {$like} ? ESCAPE '!'", ['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle) . '%']);
        }

        return $q;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
